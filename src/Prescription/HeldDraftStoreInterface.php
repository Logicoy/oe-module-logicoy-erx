<?php

/**
 * Storage for drafts saved without a pharmacy.
 *
 * Every read and write is scoped to the patient, the facility and the
 * prescriber who saved the draft, so an id alone never reaches another
 * prescriber's or another patient's draft.
 *
 * Rows are arrays keyed by column: draft_uuid, pid, facility_id,
 * provider_user_id, status, ndc_number, drug_name, sig, quantity, days_supply,
 * refills, effective_date, notes, substitution_allowed, rx_drug_type,
 * erx_medication_uuid.
 *
 * @package   OpenEMR Module: LogiCoy eRx
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace LogiCoy\ERx\Prescription;

interface HeldDraftStoreInterface
{
    public const STATUS_HELD = 'held';
    public const STATUS_PROMOTING = 'promoting';
    public const STATUS_PROMOTED = 'promoted';

    /**
     * @param array<string, mixed> $fields the content columns
     */
    public function insert(string $draftUuid, int $pid, int $facilityId, int $userId, array $fields): void;

    /**
     * The draft in any status, or null when it is not this prescriber's draft
     * for this patient at this facility.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $draftUuid, int $pid, int $facilityId, int $userId): ?array;

    /**
     * Drafts not yet created at LogiCoy, newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listWaiting(int $pid, int $facilityId, int $userId): array;

    /**
     * Change the content of a draft that is still held.
     *
     * @param array<string, mixed> $fields the content columns
     * @return bool false when there is no such held draft
     */
    public function updateFields(string $draftUuid, int $pid, int $facilityId, int $userId, array $fields): bool;

    /**
     * Delete a draft that is still held.
     *
     * @return bool false when there is no such held draft
     */
    public function delete(string $draftUuid, int $pid, int $facilityId, int $userId): bool;

    /**
     * Take the draft for creation at LogiCoy. Only one caller wins; a claim
     * older than $staleAfterSeconds belongs to a request that died and may be
     * taken again.
     */
    public function claim(string $draftUuid, int $pid, int $facilityId, int $userId, int $staleAfterSeconds): bool;

    /**
     * Give a claimed draft back after the backend refused it.
     */
    public function release(string $draftUuid): void;

    /**
     * Record the LogiCoy medication the draft became.
     */
    public function markPromoted(string $draftUuid, string $erxMedicationUuid): void;
}
