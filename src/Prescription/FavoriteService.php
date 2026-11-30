<?php

/**
 * A prescriber's favorite medications and pharmacies.
 *
 * LogiCoy keeps them, against the clinician registration, so they follow the
 * prescriber and this module stores no copy: every list is read from the
 * backend and every change is made there. The clinician is always the one
 * the credential names, never a value from a request.
 *
 * This class only assembles request payloads and flattens responses for the
 * prescribing screen. Nothing here names a patient.
 *
 * @package   OpenEMR Module: LogiCoy eRx
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace LogiCoy\ERx\Prescription;

use LogiCoy\ERx\Client\BackendClient;
use LogiCoy\ERx\Client\BackendException;

class FavoriteService
{
    // rxDrugTypeRefId of a compound: several ingredients, no single NDC.
    private const DRUG_TYPE_COMPOUND = 2;

    private BackendClient $backend;

    public function __construct(BackendClient $backend)
    {
        $this->backend = $backend;
    }

    /**
     * The prescriber's favorite medications, in the shape the drug search
     * returns plus the saved directions. Compound favorites cannot be
     * prescribed from this module's screen, so they are counted, not listed.
     *
     * @param array<string, mixed> $credential
     * @return array{favorites: array<int, array<string, mixed>>, compoundsNotShown: int}
     */
    public function listDrugs(array $credential): array
    {
        $response = $this->call(BackendClient::ENDPOINT_FAVORITE_DRUG_LIST, [], $credential);
        $list = $response['favouriteMedicationsList']
            ?? $response['data']['favouriteMedicationsList']
            ?? [];

        $favorites = [];
        $compounds = 0;
        foreach (is_array($list) ? $list : [] as $m) {
            if (!is_array($m)) {
                continue;
            }
            if (
                ($m['isCompoundIntg'] ?? false) === true
                || (int)($m['rxDrugTypeRefId'] ?? 0) === self::DRUG_TYPE_COMPOUND
            ) {
                $compounds++;
                continue;
            }
            $ndc = trim((string)($m['ndcNumber'] ?? ''));
            if ($ndc === '') {
                // Nothing to prescribe from.
                continue;
            }

            // The list names the warning flag isScheduleClassTypeWarning; the
            // drug search names it scheduleClassTypeWarning. Either is read.
            $m['scheduleClassTypeWarning'] ??= $m['isScheduleClassTypeWarning'] ?? null;

            $display = (string)($m['displayDrugName'] ?? $m['searchDrugDesc'] ?? $m['productName'] ?? '');
            $favorites[] = [
                'favoriteId' => self::favoriteId($m),
                'ndcNumber' => $ndc,
                // What the backend wants echoed back on the prescription.
                'drugName' => (string)($m['searchDrugDescToSend'] ?? $m['searchDrugDesc'] ?? '') ?: $display,
                'displayName' => $display,
                'strength' => (string)($m['drugStrength'] ?? ''),
                'form' => (string)($m['drugForm'] ?? ''),
                'manufacturer' => (string)($m['mfgName'] ?? ''),
                'scheduleClass' => trim((string)($m['scheduleClassType'] ?? '')),
                'isControlled' => PrescribingService::isControlled($m),
                'controlledWarning' => (string)($m['scheduleClassTypeWarningMessage'] ?? ''),
                'isActive' => ($m['isActiveDrug'] ?? $m['activeDrug'] ?? true) !== false,
                'sig' => (string)($m['sig'] ?? ''),
                'quantity' => (string)($m['noOfUnits'] ?? ''),
                'daysSupply' => self::count($m['daysSupply'] ?? null),
                'refills' => self::count($m['refillCount'] ?? null),
            ];
        }

        return ['favorites' => $favorites, 'compoundsNotShown' => $compounds];
    }

    /**
     * Save a medication as a favorite.
     *
     * @param array<string, mixed> $credential
     * @param array<string, mixed> $medication FavoriteInput::medication()'s
     * @return string the new favorite's id, '' when the backend named none
     */
    public function addDrug(array $credential, array $medication): string
    {
        $response = $this->call(
            BackendClient::ENDPOINT_FAVORITE_DRUG_ADD,
            ['favouriteDrugModel' => $medication],
            $credential
        );

        return (string)BackendClient::findValue($response, 'favouriteDrugPKUuid');
    }

    /**
     * @param array<string, mixed> $credential
     */
    public function removeDrug(array $credential, string $favoriteId): void
    {
        $this->call(
            BackendClient::ENDPOINT_FAVORITE_DRUG_REMOVE,
            ['favouriteDrugPKUuid' => $favoriteId],
            $credential
        );
    }

    /**
     * The prescriber's favorite pharmacies, in the shape the pharmacy search
     * returns, so the screen picks one exactly as it picks a search result.
     *
     * @param array<string, mixed> $credential
     * @return array<int, array<string, mixed>>
     */
    public function listPharmacies(array $credential): array
    {
        $response = $this->call(BackendClient::ENDPOINT_FAVORITE_PHARMACY_LIST, [], $credential);
        $list = $response['favouritePharmacyList']
            ?? $response['data']['favouritePharmacyList']
            ?? [];

        $favorites = [];
        foreach (is_array($list) ? $list : [] as $p) {
            if (!is_array($p) || ($p['isEnabled'] ?? true) === false) {
                continue;
            }
            $orgId = trim((string)($p['pharmacyOrgId'] ?? ''));
            if ($orgId === '') {
                // Nothing to route to; selecting it would only fail on save.
                continue;
            }
            $favorites[] = [
                'favoriteId' => self::favoriteId($p),
                'organizationId' => $orgId,
                'name' => (string)($p['organizationName'] ?? '') ?: (string)($p['pharmacyDisplayName'] ?? ''),
                'address' => (string)($p['standardizedAddressLine1'] ?? ''),
                'city' => (string)($p['standardizedCity'] ?? ''),
                'state' => (string)($p['standardizedStateProvince'] ?? ''),
                'postalCode' => (string)($p['postalCode'] ?? ''),
                'phone' => (string)($p['primaryTelephone'] ?? ''),
                'isMailOrder' => preg_match('/mail\s*order/i', (string)($p['directorySpecialtyName'] ?? '')) === 1,
            ];
        }

        return $favorites;
    }

    /**
     * Save a pharmacy, named by its directory id, as a favorite.
     *
     * @param array<string, mixed> $credential
     * @return string the new favorite's id, '' when the backend named none
     */
    public function addPharmacy(array $credential, string $pharmacyOrgId): string
    {
        $response = $this->call(
            BackendClient::ENDPOINT_FAVORITE_PHARMACY_ADD,
            ['pharmacyOrgId' => $pharmacyOrgId],
            $credential
        );

        return (string)BackendClient::findValue($response, 'favPharmacyPkUuid');
    }

    /**
     * @param array<string, mixed> $credential
     */
    public function removePharmacy(array $credential, string $favoriteId): void
    {
        $this->call(
            BackendClient::ENDPOINT_FAVORITE_PHARMACY_REMOVE,
            ['favPharmacyPkUuid' => $favoriteId],
            $credential
        );
    }

    /**
     * One favorites call. The backend can refuse inside an HTTP 200 (a
     * pharmacy that is already a favorite, say); that is raised here, so a
     * refusal never reads as "saved" or as an empty list.
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed> $credential
     * @return array<string, mixed>
     */
    private function call(string $endpoint, array $body, array $credential): array
    {
        $response = $this->backend->post(
            $endpoint,
            PrescribingService::requestContext($credential) + $body,
            $credential
        );

        $failure = BackendClient::reportedFailure($response);
        if ($failure !== null) {
            throw new BackendException($failure, 422, ['endpoint' => $endpoint]);
        }

        return $response;
    }

    /**
     * The id a favorite is removed by. The API document names it
     * favPharmacyPkUuid on a pharmacy and favouriteDrugPKUuid or
     * prescriberFavoriteDrugPKUuid on a medication, so it is read by what
     * the names share: a favorite's uuid. '' when the item carries none, and
     * the screen then offers no Remove for it.
     *
     * That is the case for every medication today: checked against the
     * staging backend on 2026-11-30, the medication list returns no id of
     * any kind for its items (the pharmacy list does return
     * favPharmacyPkUuid). Medication favorites can therefore be listed,
     * used and saved from here, but not removed, until the backend's list
     * carries the id. Nothing here needs to change when it does.
     *
     * @param array<string, mixed> $item
     */
    private static function favoriteId(array $item): string
    {
        foreach ($item as $key => $value) {
            if (is_string($key) && preg_match('/fav\w*uuid$/i', $key) === 1) {
                $id = FavoriteInput::id($value);
                if ($id !== null) {
                    return $id;
                }
            }
        }

        return '';
    }

    /**
     * A whole number the backend sent as a number or as text; '' when it sent
     * neither.
     */
    private static function count(mixed $value): string
    {
        return is_int($value) || (is_string($value) && preg_match('/^\d+$/', $value) === 1) ? (string)$value : '';
    }
}
