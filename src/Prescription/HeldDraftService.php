<?php

/**
 * Drafts saved before the pharmacy is known.
 *
 * The LogiCoy backend refuses a draft with no pharmacy, so one saved without
 * it is held in this module's own table and created at LogiCoy ("promoted")
 * the moment a pharmacy is chosen: when the draft is sent, or when it is
 * edited and a pharmacy picked. Until then it is checked only structurally
 * (DraftMapper::validate); the backend's own checks run at promotion.
 *
 * Promotion is replay safe. A draft is claimed before the backend is asked,
 * so two requests cannot both create it, and once created the row keeps the
 * LogiCoy medication uuid, which a repeated promotion returns without another
 * backend call.
 *
 * No clinical logic here: this only stores what the prescriber typed and
 * forwards it.
 *
 * @package   OpenEMR Module: LogiCoy eRx
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace LogiCoy\ERx\Prescription;

use DateTimeImmutable;
use LogiCoy\ERx\Client\BackendClient;
use LogiCoy\ERx\Client\BackendException;
use Throwable;

class HeldDraftService
{
    public const ID_PREFIX = 'held-';

    /** A claim this old belongs to a request that died mid-promotion. */
    public const CLAIM_STALE_SECONDS = 120;

    private HeldDraftStoreInterface $store;
    private BackendClient $backend;

    public function __construct(HeldDraftStoreInterface $store, BackendClient $backend)
    {
        $this->store = $store;
        $this->backend = $backend;
    }

    /**
     * Whether an id from the screen names a held draft rather than a LogiCoy
     * medication.
     */
    public static function isHeldId(string $id): bool
    {
        return preg_match('/^held-[0-9a-f]{32}$/', $id) === 1;
    }

    /**
     * A pharmacy organization id as the directory search returns it, or ''
     * when the value is empty or not shaped like one.
     */
    public static function cleanPharmacyOrgId(string $value): string
    {
        $value = trim($value);

        return preg_match('/^[A-Za-z0-9-]{1,64}$/', $value) === 1 ? $value : '';
    }

    /**
     * Keep a validated prescribing form without a pharmacy.
     *
     * @param array<string, mixed> $form the prescribing form (DraftMapper's shape)
     * @return string the held draft's id
     */
    public function hold(array $form, int $pid, int $facilityId, int $userId): string
    {
        $id = self::ID_PREFIX . bin2hex(random_bytes(16));
        $this->store->insert($id, $pid, $facilityId, $userId, self::columns($form));

        return $id;
    }

    /**
     * The prescriber's held drafts for a patient, as the drafts list shows
     * them (DraftMapper::extract's shape, marked held).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listFor(int $pid, int $facilityId, int $userId): array
    {
        return array_map(
            static fn(array $row): array => self::toDraft($row),
            $this->store->listWaiting($pid, $facilityId, $userId)
        );
    }

    /**
     * One draft: its screen shape, plus the LogiCoy medication it became
     * ('' while it is still held). Null when it is not this prescriber's.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $id, int $pid, int $facilityId, int $userId): ?array
    {
        if (!self::isHeldId($id)) {
            return null;
        }
        $row = $this->store->find($id, $pid, $facilityId, $userId);

        return $row === null
            ? null
            : self::toDraft($row) + ['erxMedicationUuid' => (string)($row['erx_medication_uuid'] ?? '')];
    }

    /**
     * Save an edit to a draft that still has no pharmacy.
     *
     * @param array<string, mixed> $form
     * @return bool false when there is no such held draft
     */
    public function change(string $id, int $pid, int $facilityId, int $userId, array $form): bool
    {
        return self::isHeldId($id)
            && $this->store->updateFields($id, $pid, $facilityId, $userId, self::columns($form));
    }

    /**
     * @return bool false when there is no such held draft
     */
    public function remove(string $id, int $pid, int $facilityId, int $userId): bool
    {
        return self::isHeldId($id) && $this->store->delete($id, $pid, $facilityId, $userId);
    }

    /**
     * Create the draft at LogiCoy with the chosen pharmacy and return its
     * medication uuid. A draft already created returns the uuid it has.
     *
     * @param array<string, string> $request the draft/add identifiers:
     *     erxPracticePKUuid, erxPracticeServiceLocPKUuid, erxClinicianUserUuid,
     *     erxPatientPKUuid
     * @param array<string, mixed> $credential
     * @param array<string, mixed>|null $form an edit to save with the promotion
     * @throws HeldDraftException when the draft is gone or being created now
     * @throws BackendException when the backend does not accept the draft; it
     *     stays held, with the edit saved
     */
    public function promote(
        string $id,
        int $pid,
        int $facilityId,
        int $userId,
        string $pharmacyOrgId,
        array $request,
        array $credential,
        ?array $form = null
    ): string {
        $row = self::isHeldId($id) ? $this->store->find($id, $pid, $facilityId, $userId) : null;
        if ($row === null) {
            throw new HeldDraftException(HeldDraftException::NOT_FOUND);
        }

        $known = (string)($row['erx_medication_uuid'] ?? '');
        if ($known !== '') {
            return $known;
        }

        if ($form !== null) {
            $columns = self::columns($form);
            $this->store->updateFields($id, $pid, $facilityId, $userId, $columns);
            $row = array_merge($row, $columns);
        }

        if (!$this->store->claim($id, $pid, $facilityId, $userId, self::CLAIM_STALE_SECONDS)) {
            throw new HeldDraftException(HeldDraftException::BUSY);
        }

        try {
            $response = $this->backend->post(
                BackendClient::ENDPOINT_DRAFT_ADD,
                ['transactionUuid' => PrescribingService::newTransactionId()] + $request + [
                    'selectedPharmacyOrgId' => $pharmacyOrgId,
                    'eprescriptionMedicationList' => [DraftMapper::toMedication(self::toForm($row))],
                    'timeZone' => date_default_timezone_get(),
                ],
                $credential
            );

            $failure = DraftMapper::addFailure($response);
            if ($failure !== null) {
                throw new BackendException($failure, 422, ['endpoint' => BackendClient::ENDPOINT_DRAFT_ADD]);
            }

            $uuid = (string)BackendClient::findValue($response, 'erxEprescriptionMedicationPKUuid');
            if ($uuid === '') {
                throw new BackendException(
                    'The LogiCoy backend returned no medication id for the draft',
                    502,
                    ['endpoint' => BackendClient::ENDPOINT_DRAFT_ADD]
                );
            }
        } catch (Throwable $e) {
            $this->store->release($id);
            throw $e;
        }

        $this->store->markPromoted($id, $uuid);

        return $uuid;
    }

    /**
     * The form, cut to what the table holds.
     *
     * @param array<string, mixed> $form
     * @return array<string, mixed>
     */
    private static function columns(array $form): array
    {
        $date = substr(trim((string)($form['effectiveDate'] ?? '')), 0, 10);
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return [
            'ndc_number' => mb_substr(trim((string)($form['ndcNumber'] ?? '')), 0, 20),
            'drug_name' => mb_substr(trim((string)($form['drugName'] ?? '')), 0, 255),
            'sig' => mb_substr(trim((string)($form['sig'] ?? '')), 0, 1000),
            'quantity' => mb_substr(trim((string)($form['quantity'] ?? '')), 0, 32),
            'days_supply' => (int)($form['daysSupply'] ?? 0),
            'refills' => max(0, (int)($form['refills'] ?? 0)),
            'effective_date' => $parsed !== false && $parsed->format('Y-m-d') === $date ? $date : null,
            'notes' => mb_substr(trim((string)($form['notesToPharmacist'] ?? '')), 0, 255),
            'substitution_allowed' => DraftMapper::substitutionAllowed($form) ? 1 : 0,
            'rx_drug_type' => mb_substr(trim((string)($form['rxDrugType'] ?? '')), 0, 8) ?: '1',
        ];
    }

    /**
     * A stored row back in the prescribing form's shape, for
     * DraftMapper::toMedication. Carries no medicationUuid: the held id is
     * never sent to the backend.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function toForm(array $row): array
    {
        return [
            'ndcNumber' => (string)($row['ndc_number'] ?? ''),
            'drugName' => (string)($row['drug_name'] ?? ''),
            'sig' => (string)($row['sig'] ?? ''),
            'quantity' => (string)($row['quantity'] ?? ''),
            'daysSupply' => (int)($row['days_supply'] ?? 0),
            'refills' => (int)($row['refills'] ?? 0),
            'effectiveDate' => (string)($row['effective_date'] ?? ''),
            'notesToPharmacist' => (string)($row['notes'] ?? ''),
            'substitutionAllowed' => (int)($row['substitution_allowed'] ?? 0) === 1,
            'rxDrugType' => (string)($row['rx_drug_type'] ?? '') ?: '1',
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function toDraft(array $row): array
    {
        return [
            'medicationUuid' => (string)($row['draft_uuid'] ?? ''),
            'drugName' => (string)($row['drug_name'] ?? ''),
            'ndcNumber' => (string)($row['ndc_number'] ?? ''),
            'sig' => (string)($row['sig'] ?? ''),
            'quantity' => (string)($row['quantity'] ?? ''),
            'daysSupply' => (string)($row['days_supply'] ?? ''),
            'refills' => (string)($row['refills'] ?? ''),
            'effectiveDate' => (string)($row['effective_date'] ?? ''),
            'notes' => (string)($row['notes'] ?? ''),
            'substitutionAllowed' => (int)($row['substitution_allowed'] ?? 0) === 1,
            'status' => 'draft',
            'held' => true,
            'pharmacyName' => '',
        ];
    }
}
