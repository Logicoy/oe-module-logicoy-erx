<?php

/**
 * Favorites: what is sent to the LogiCoy backend and how its answers are
 * flattened for the prescribing screen. The backend is mocked and every
 * fixture is synthetic.
 *
 * @package   OpenEMR Module: LogiCoy eRx
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace LogiCoy\ERx\Tests;

use LogiCoy\ERx\Client\BackendClient;
use LogiCoy\ERx\Client\BackendException;
use LogiCoy\ERx\Prescription\FavoriteService;
use PHPUnit\Framework\TestCase;

class FavoriteServiceTest extends TestCase
{
    /** @return array<string, mixed> */
    private function credential(): array
    {
        return [
            'id' => 1,
            'erx_practice_uuid' => 'practice-uuid',
            'erx_location_uuid' => 'location-uuid',
            'erx_clinician_user_pk_uuid' => 'clinician-pk-uuid',
        ];
    }

    /**
     * @param array<string, mixed> $response
     * @param array<int, array{endpoint: string, payload: array<string, mixed>}> $calls
     */
    private function service(array $response, array &$calls = []): FavoriteService
    {
        $backend = $this->createMock(BackendClient::class);
        $backend->method('post')->willReturnCallback(
            function (string $endpoint, array $payload) use ($response, &$calls): array {
                $calls[] = ['endpoint' => $endpoint, 'payload' => $payload];

                return $response;
            }
        );

        return new FavoriteService($backend);
    }

    /** @param array<string, mixed> $payload */
    private function assertCarriesTheCredentialsClinician(array $payload): void
    {
        $this->assertSame('practice-uuid', $payload['erxPracticePKUuid']);
        $this->assertSame('location-uuid', $payload['erxPracticeServiceLocPKUuid']);
        $this->assertSame('clinician-pk-uuid', $payload['erxClinicianUserPKUuid']);
        $this->assertNotEmpty($payload['transactionUuid']);
    }

    public function testListingMedicationsAsksForTheCredentialsClinician(): void
    {
        $calls = [];
        $this->service([], $calls)->listDrugs($this->credential());

        $this->assertCount(1, $calls);
        $this->assertSame(BackendClient::ENDPOINT_FAVORITE_DRUG_LIST, $calls[0]['endpoint']);
        $this->assertCarriesTheCredentialsClinician($calls[0]['payload']);
    }

    public function testAFavoriteMedicationIsFlattenedForTheScreen(): void
    {
        $listed = $this->service(['favouriteMedicationsList' => [[
            'favouriteDrugPKUuid' => 'fav-drug-1',
            'ndcNumber' => '00000000001',
            'displayDrugName' => 'SYNTHETIC DRUG 10 MG Tablet',
            'searchDrugDescToSend' => 'SYNTHETIC DRUG 10 MG TAB',
            'drugStrength' => '10 MG',
            'drugForm' => 'Tablet',
            'mfgName' => 'Synthetic Labs',
            'scheduleClassType' => 'R',
            'isScheduleClassTypeWarning' => false,
            'sig' => 'Take 1 tablet by mouth daily',
            'noOfUnits' => '30',
            'daysSupply' => 30,
            'refillCount' => 0,
            'isCompoundIntg' => false,
        ]]])->listDrugs($this->credential());

        $this->assertSame(0, $listed['compoundsNotShown']);
        $this->assertSame([[
            'favoriteId' => 'fav-drug-1',
            'ndcNumber' => '00000000001',
            'drugName' => 'SYNTHETIC DRUG 10 MG TAB',
            'displayName' => 'SYNTHETIC DRUG 10 MG Tablet',
            'strength' => '10 MG',
            'form' => 'Tablet',
            'manufacturer' => 'Synthetic Labs',
            'scheduleClass' => 'R',
            'isControlled' => false,
            'controlledWarning' => '',
            'isActive' => true,
            'sig' => 'Take 1 tablet by mouth daily',
            'quantity' => '30',
            'daysSupply' => '30',
            'refills' => '0',
        ]], $listed['favorites']);
    }

    public function testAScheduledFavoriteIsMarkedControlledUnderEitherFlagName(): void
    {
        $listed = $this->service(['favouriteMedicationsList' => [
            ['ndcNumber' => '00000000002', 'isScheduleClassTypeWarning' => true, 'scheduleClassType' => '2'],
            ['ndcNumber' => '00000000003', 'scheduleClassTypeWarning' => true, 'scheduleClassType' => '4'],
            // No flag: an unrecognised schedule code counts as controlled.
            ['ndcNumber' => '00000000004', 'scheduleClassType' => '3'],
        ]])->listDrugs($this->credential());

        $this->assertSame([true, true, true], array_column($listed['favorites'], 'isControlled'));
    }

    public function testTheFavoriteIdIsReadUnderTheNamesTheApiUses(): void
    {
        $listed = $this->service(['favouriteMedicationsList' => [
            ['ndcNumber' => '00000000001', 'favouriteDrugPKUuid' => 'a-1'],
            ['ndcNumber' => '00000000002', 'prescriberFavoriteDrugPKUuid' => 'b-2'],
            // The document's sample: a record number only, which the remove
            // call does not take, so there is no id to remove it by.
            ['ndcNumber' => '00000000003', 'favMedicationRecordId' => 123],
            // An id that is not shaped like one is not passed back.
            ['ndcNumber' => '00000000004', 'favouriteDrugPKUuid' => '../../etc/passwd'],
        ]])->listDrugs($this->credential());

        $this->assertSame(['a-1', 'b-2', '', ''], array_column($listed['favorites'], 'favoriteId'));
    }

    public function testCompoundFavoritesAreCountedNotListed(): void
    {
        $listed = $this->service(['favouriteMedicationsList' => [
            ['ndcNumber' => '00000000001'],
            ['ndcNumber' => '00000000002', 'isCompoundIntg' => true],
            ['ndcNumber' => '', 'rxDrugTypeRefId' => 2],
            // No NDC, so nothing to prescribe from.
            ['displayDrugName' => 'SYNTHETIC SUPPLY'],
            'not a favorite',
        ]])->listDrugs($this->credential());

        $this->assertSame(2, $listed['compoundsNotShown']);
        $this->assertSame(['00000000001'], array_column($listed['favorites'], 'ndcNumber'));
    }

    public function testAnInactiveDrugIsMarked(): void
    {
        $listed = $this->service(['favouriteMedicationsList' => [
            ['ndcNumber' => '00000000001', 'isActiveDrug' => false],
            ['ndcNumber' => '00000000002', 'activeDrug' => false],
            ['ndcNumber' => '00000000003'],
        ]])->listDrugs($this->credential());

        $this->assertSame([false, false, true], array_column($listed['favorites'], 'isActive'));
    }

    public function testSavingAMedicationSendsItAndReturnsItsId(): void
    {
        $calls = [];
        $medication = ['rxDrugType' => '1', 'ndcNumber' => '00000000001', 'sig' => 'Take 1 tablet by mouth daily'];
        $id = $this->service(['favouriteDrugPKUuid' => 'fav-drug-9'], $calls)
            ->addDrug($this->credential(), $medication);

        $this->assertSame('fav-drug-9', $id);
        $this->assertSame(BackendClient::ENDPOINT_FAVORITE_DRUG_ADD, $calls[0]['endpoint']);
        $this->assertSame($medication, $calls[0]['payload']['favouriteDrugModel']);
        $this->assertCarriesTheCredentialsClinician($calls[0]['payload']);
    }

    public function testRemovingAMedicationNamesTheFavorite(): void
    {
        $calls = [];
        $this->service([], $calls)->removeDrug($this->credential(), 'fav-drug-9');

        $this->assertSame(BackendClient::ENDPOINT_FAVORITE_DRUG_REMOVE, $calls[0]['endpoint']);
        $this->assertSame('fav-drug-9', $calls[0]['payload']['favouriteDrugPKUuid']);
        $this->assertCarriesTheCredentialsClinician($calls[0]['payload']);
    }

    public function testAFavoritePharmacyHasTheShapeOfASearchResult(): void
    {
        $calls = [];
        $listed = $this->service(['favouritePharmacyList' => [
            [
                'favPharmacyPkUuid' => 'fav-ph-1',
                'pharmacyOrgId' => '811873',
                'pharmacyDisplayName' => 'Synthetic Pharmacy 1 Test Street Testville CA 90000',
                'organizationName' => 'Synthetic Pharmacy',
                'standardizedAddressLine1' => '1 Test Street',
                'standardizedCity' => 'Testville',
                'standardizedStateProvince' => 'CA',
                'postalCode' => '90000',
                'primaryTelephone' => '5555550100',
                'directorySpecialtyName' => 'Retail~DispensesForHumans',
                'isEnabled' => true,
            ],
            [
                'favPharmacyPkUuid' => 'fav-ph-2',
                'pharmacyOrgId' => '811874',
                'directorySpecialtyName' => 'MailOrder~Retail',
            ],
            // Switched off, or with nothing to route to: not offered.
            ['favPharmacyPkUuid' => 'fav-ph-3', 'pharmacyOrgId' => '811875', 'isEnabled' => false],
            ['favPharmacyPkUuid' => 'fav-ph-4', 'pharmacyOrgId' => ''],
        ]], $calls)->listPharmacies($this->credential());

        $this->assertSame(BackendClient::ENDPOINT_FAVORITE_PHARMACY_LIST, $calls[0]['endpoint']);
        $this->assertCarriesTheCredentialsClinician($calls[0]['payload']);
        $this->assertCount(2, $listed);
        $this->assertSame([
            'favoriteId' => 'fav-ph-1',
            'organizationId' => '811873',
            'name' => 'Synthetic Pharmacy',
            'address' => '1 Test Street',
            'city' => 'Testville',
            'state' => 'CA',
            'postalCode' => '90000',
            'phone' => '5555550100',
            'isMailOrder' => false,
        ], $listed[0]);
        $this->assertTrue($listed[1]['isMailOrder']);
    }

    public function testSavingAndRemovingAPharmacy(): void
    {
        $calls = [];
        $service = $this->service(['favPharmacyPkUuid' => 'fav-ph-9'], $calls);

        $this->assertSame('fav-ph-9', $service->addPharmacy($this->credential(), '811873'));
        $service->removePharmacy($this->credential(), 'fav-ph-9');

        $this->assertSame(BackendClient::ENDPOINT_FAVORITE_PHARMACY_ADD, $calls[0]['endpoint']);
        $this->assertSame('811873', $calls[0]['payload']['pharmacyOrgId']);
        $this->assertSame(BackendClient::ENDPOINT_FAVORITE_PHARMACY_REMOVE, $calls[1]['endpoint']);
        $this->assertSame('fav-ph-9', $calls[1]['payload']['favPharmacyPkUuid']);
        $this->assertCarriesTheCredentialsClinician($calls[1]['payload']);
    }

    public function testARefusalInsideA200IsRaisedNotReadAsSuccess(): void
    {
        // What the backend answers when the pharmacy is already a favorite.
        $refusal = [
            'isValidationError' => true,
            'transactionStatus' => ['statusMessage' => 'Pharmacy is already a favourite'],
        ];

        $this->expectException(BackendException::class);
        $this->service($refusal)->addPharmacy($this->credential(), '811873');
    }

    public function testARefusedListIsNotAnEmptyList(): void
    {
        $this->expectException(BackendException::class);
        $this->service(['transactionStatus' => ['serverError' => true]])->listDrugs($this->credential());
    }
}
