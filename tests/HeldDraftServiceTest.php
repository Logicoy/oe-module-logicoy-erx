<?php

/**
 * Drafts saved without a pharmacy: held locally, created at LogiCoy once a
 * pharmacy is chosen, and never created twice. All fixtures are synthetic.
 *
 * @package   OpenEMR Module: LogiCoy eRx
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace LogiCoy\ERx\Tests;

use LogiCoy\ERx\Client\BackendClient;
use LogiCoy\ERx\Client\BackendException;
use LogiCoy\ERx\Prescription\HeldDraftException;
use LogiCoy\ERx\Prescription\HeldDraftService;
use LogiCoy\ERx\Prescription\HeldDraftStoreInterface;
use PHPUnit\Framework\TestCase;

class HeldDraftServiceTest extends TestCase
{
    private const PID = 101;
    private const FACILITY = 3;
    private const USER = 7;

    private const REQUEST = [
        'erxPracticePKUuid' => 'practice-test-0001',
        'erxPracticeServiceLocPKUuid' => 'location-test-0001',
        'erxClinicianUserUuid' => 'clinician-test-0001',
        'erxPatientPKUuid' => 'patient-test-0001',
    ];

    private InMemoryHeldDraftStore $store;

    /** @var array<int, array{endpoint: string, payload: array<string, mixed>}> */
    private array $calls = [];

    protected function setUp(): void
    {
        $this->store = new InMemoryHeldDraftStore();
        $this->calls = [];
    }

    /** @return array<string, mixed> */
    private function form(array $overrides = []): array
    {
        return $overrides + [
            'ndcNumber' => '00093-7146-56',
            'drugName' => 'Synthetic Drug 10 MG Tablet',
            'sig' => 'Take 1 tablet by mouth daily',
            'quantity' => '30',
            'daysSupply' => '30',
            'refills' => '2',
            'effectiveDate' => '2026-11-25',
            'notesToPharmacist' => 'Synthetic note',
            'substitutionAllowed' => 'true',
        ];
    }

    /**
     * A backend that answers every draft/add with the given response, or
     * throws it when it is an exception.
     *
     * @param array<string, mixed>|BackendException $answer
     */
    private function service(array|BackendException $answer = []): HeldDraftService
    {
        $backend = $this->createMock(BackendClient::class);
        $backend->method('post')->willReturnCallback(
            function (string $endpoint, array $payload) use ($answer): array {
                $this->calls[] = ['endpoint' => $endpoint, 'payload' => $payload];
                if ($answer instanceof BackendException) {
                    throw $answer;
                }

                return $answer;
            }
        );

        return new HeldDraftService($this->store, $backend);
    }

    /** @return array<string, mixed> */
    private function accepted(string $uuid = 'med-uuid-0001'): array
    {
        return ['eprescriptionMedicationList' => [['erxEprescriptionMedicationPKUuid' => $uuid]]];
    }

    private function promote(HeldDraftService $service, string $id, ?array $form = null, int $user = self::USER): string
    {
        return $service->promote($id, self::PID, self::FACILITY, $user, '445566', self::REQUEST, ['id' => 1], $form);
    }

    public function testAHeldDraftGetsItsOwnKindOfIdAndCallsNoBackend(): void
    {
        $service = $this->service();

        $id = $service->hold($this->form(), self::PID, self::FACILITY, self::USER);

        $this->assertTrue(HeldDraftService::isHeldId($id));
        $this->assertSame([], $this->calls);
    }

    public function testOnlyThisModulesIdsAreTreatedAsHeld(): void
    {
        $this->assertTrue(HeldDraftService::isHeldId('held-0123456789abcdef0123456789abcdef'));
        // A LogiCoy medication uuid, and near misses.
        foreach (
            [
                '7b0e3c1a-52f4-4a57-9a53-0d5f3a5a7c11',
                'held-',
                'held-0123456789ABCDEF0123456789ABCDEF',
                'held-0123456789abcdef0123456789abcdef0',
                "held-0123456789abcdef0123456789abcdef' OR 1=1",
                '',
            ] as $id
        ) {
            $this->assertFalse(HeldDraftService::isHeldId($id), $id);
        }
    }

    public function testAHeldDraftIsListedInTheDraftsShapeMarkedHeld(): void
    {
        $service = $this->service();
        $id = $service->hold($this->form(), self::PID, self::FACILITY, self::USER);

        $this->assertSame(
            [[
                'medicationUuid' => $id,
                'drugName' => 'Synthetic Drug 10 MG Tablet',
                'ndcNumber' => '00093-7146-56',
                'sig' => 'Take 1 tablet by mouth daily',
                'quantity' => '30',
                'daysSupply' => '30',
                'refills' => '2',
                'effectiveDate' => '2026-11-25',
                'notes' => 'Synthetic note',
                'substitutionAllowed' => true,
                'status' => 'draft',
                'held' => true,
                'pharmacyName' => '',
            ]],
            $service->listFor(self::PID, self::FACILITY, self::USER)
        );
    }

    public function testADraftIsReachableOnlyByItsPrescriberPatientAndFacility(): void
    {
        $service = $this->service($this->accepted());
        $id = $service->hold($this->form(), self::PID, self::FACILITY, self::USER);

        foreach (
            [
                [self::PID, self::FACILITY, 8],
                [self::PID, 4, self::USER],
                [102, self::FACILITY, self::USER],
            ] as [$pid, $facility, $user]
        ) {
            $this->assertNull($service->find($id, $pid, $facility, $user));
            $this->assertSame([], $service->listFor($pid, $facility, $user));
            $this->assertFalse($service->change($id, $pid, $facility, $user, $this->form(['sig' => 'Changed'])));
            $this->assertFalse($service->remove($id, $pid, $facility, $user));
            try {
                $service->promote($id, $pid, $facility, $user, '445566', self::REQUEST, ['id' => 1]);
                $this->fail('Another scope promoted the draft');
            } catch (HeldDraftException $e) {
                $this->assertSame(HeldDraftException::NOT_FOUND, $e->getReason());
            }
        }

        $this->assertSame([], $this->calls);
        $this->assertSame('Take 1 tablet by mouth daily', $this->store->rows[$id]['sig']);
    }

    public function testAnEditWithoutAPharmacyChangesTheHeldCopyOnly(): void
    {
        $service = $this->service();
        $id = $service->hold($this->form(), self::PID, self::FACILITY, self::USER);

        $this->assertTrue($service->change($id, self::PID, self::FACILITY, self::USER, $this->form([
            'sig' => 'Take 2 tablets by mouth daily',
            'quantity' => '60',
        ])));

        $draft = $service->find($id, self::PID, self::FACILITY, self::USER);
        $this->assertSame('Take 2 tablets by mouth daily', $draft['sig']);
        $this->assertSame('60', $draft['quantity']);
        $this->assertSame('', $draft['erxMedicationUuid']);
        $this->assertSame([], $this->calls);
    }

    public function testRemovingAHeldDraftDeletesItWithoutABackendCall(): void
    {
        $service = $this->service();
        $id = $service->hold($this->form(), self::PID, self::FACILITY, self::USER);

        $this->assertTrue($service->remove($id, self::PID, self::FACILITY, self::USER));
        $this->assertSame([], $service->listFor(self::PID, self::FACILITY, self::USER));
        $this->assertFalse($service->remove($id, self::PID, self::FACILITY, self::USER));
        $this->assertSame([], $this->calls);
    }

    public function testPromotionCreatesTheDraftAtLogiCoyWithThePharmacyChosen(): void
    {
        $service = $this->service($this->accepted('med-uuid-0001'));
        $id = $service->hold($this->form(), self::PID, self::FACILITY, self::USER);

        $this->assertSame('med-uuid-0001', $this->promote($service, $id));

        $this->assertCount(1, $this->calls);
        $this->assertSame(BackendClient::ENDPOINT_DRAFT_ADD, $this->calls[0]['endpoint']);
        $payload = $this->calls[0]['payload'];
        $this->assertSame('445566', $payload['selectedPharmacyOrgId']);
        $this->assertSame('patient-test-0001', $payload['erxPatientPKUuid']);
        $this->assertSame('clinician-test-0001', $payload['erxClinicianUserUuid']);
        $this->assertNotEmpty($payload['transactionUuid']);
        $this->assertNotEmpty($payload['timeZone']);

        $medication = $payload['eprescriptionMedicationList'][0];
        $this->assertSame('00093-7146-56', $medication['ndcNumber']);
        $this->assertSame('30', $medication['noOfUnits']);
        $this->assertSame(30, $medication['daysSupply']);
        $this->assertSame(2, $medication['refillCount']);
        $this->assertSame('2026-11-25', $medication['effectiveDate']);
        $this->assertTrue($medication['isSubstitutionAllowed']);
        $this->assertSame('Synthetic note', $medication['notesToPharmacist']);
        // The held id is this module's own and never goes to the backend.
        $this->assertArrayNotHasKey('erxEprescriptionMedicationPKUuid', $medication);

        // No longer a held draft, and it remembers what it became.
        $this->assertSame([], $service->listFor(self::PID, self::FACILITY, self::USER));
        $this->assertSame(
            'med-uuid-0001',
            $service->find($id, self::PID, self::FACILITY, self::USER)['erxMedicationUuid']
        );
    }

    public function testAReplayedPromotionReturnsTheSameMedicationWithoutASecondDraft(): void
    {
        $service = $this->service($this->accepted('med-uuid-0001'));
        $id = $service->hold($this->form(), self::PID, self::FACILITY, self::USER);

        $first = $this->promote($service, $id);
        $second = $this->promote($service, $id);
        $third = $this->promote($service, $id, $this->form(['sig' => 'A late edit']));

        $this->assertSame('med-uuid-0001', $first);
        $this->assertSame($first, $second);
        $this->assertSame($first, $third);
        $this->assertCount(1, $this->calls);
    }

    public function testAPromotionAlreadyUnderWayIsRefusedRatherThanRepeated(): void
    {
        $service = $this->service($this->accepted());
        $id = $service->hold($this->form(), self::PID, self::FACILITY, self::USER);
        // Another request has claimed it and is talking to the backend.
        $this->store->rows[$id]['status'] = HeldDraftStoreInterface::STATUS_PROMOTING;

        try {
            $this->promote($service, $id);
            $this->fail('A second promotion ran alongside the first');
        } catch (HeldDraftException $e) {
            $this->assertSame(HeldDraftException::BUSY, $e->getReason());
        }

        $this->assertSame([], $this->calls);
    }

    public function testAnEditSavedWithAPharmacyIsWhatTheBackendReceives(): void
    {
        $service = $this->service($this->accepted());
        $id = $service->hold($this->form(), self::PID, self::FACILITY, self::USER);

        $this->promote($service, $id, $this->form(['sig' => 'Take 2 tablets at bedtime', 'refills' => '0']));

        $medication = $this->calls[0]['payload']['eprescriptionMedicationList'][0];
        $this->assertSame('Take 2 tablets at bedtime', $medication['sig']);
        $this->assertSame(0, $medication['refillCount']);
    }

    public function testADraftTheBackendRefusesStaysHeldAndCanBeTriedAgain(): void
    {
        $refusing = $this->service([
            'eprescriptionMedicationList' => [[
                'isValidationError' => true,
                'validationErrorInfo' => [['variableName' => 'ndcNumber', 'errorMessage' => 'NDC is not recognised']],
            ]],
        ]);
        $id = $refusing->hold($this->form(), self::PID, self::FACILITY, self::USER);

        try {
            $this->promote($refusing, $id);
            $this->fail('A refused draft was reported as created');
        } catch (BackendException $e) {
            $this->assertSame(422, $e->getHttpStatus());
        }

        $this->assertSame(HeldDraftStoreInterface::STATUS_HELD, $this->store->rows[$id]['status']);
        $this->assertCount(1, $refusing->listFor(self::PID, self::FACILITY, self::USER));

        // Corrected and sent again: created once.
        $accepting = $this->service($this->accepted('med-uuid-0002'));
        $this->assertSame('med-uuid-0002', $this->promote($accepting, $id));
    }

    public function testABackendFailureOrAnAnswerWithNoMedicationIdLeavesTheDraftHeld(): void
    {
        $failing = $this->service(new BackendException('LogiCoy backend could not complete the request', 503));
        $id = $failing->hold($this->form(), self::PID, self::FACILITY, self::USER);

        foreach ([$failing, $this->service(['eprescriptionMedicationList' => [[]]])] as $service) {
            try {
                $this->promote($service, $id);
                $this->fail('A draft with no medication id was reported as created');
            } catch (BackendException $e) {
                $this->assertSame(HeldDraftStoreInterface::STATUS_HELD, $this->store->rows[$id]['status']);
                $this->assertNull($this->store->rows[$id]['erx_medication_uuid']);
            }
        }
    }

    public function testWhatIsStoredIsCutToTheTableAndABadDateIsDropped(): void
    {
        $service = $this->service();
        $id = $service->hold($this->form([
            'drugName' => str_repeat('D', 400),
            'sig' => str_repeat('S', 1500),
            'quantity' => str_repeat('9', 60),
            'effectiveDate' => '2026-02-31',
            'refills' => '-4',
            'substitutionAllowed' => 'maybe',
            'rxDrugType' => '',
        ]), self::PID, self::FACILITY, self::USER);

        $row = $this->store->rows[$id];
        $this->assertSame(255, mb_strlen($row['drug_name']));
        $this->assertSame(1000, mb_strlen($row['sig']));
        $this->assertSame(32, mb_strlen($row['quantity']));
        $this->assertNull($row['effective_date']);
        $this->assertSame(0, $row['refills']);
        $this->assertSame(0, $row['substitution_allowed']);
        $this->assertSame('1', $row['rx_drug_type']);
    }

    public function testAPharmacyIdNotShapedLikeADirectoryIdIsRejected(): void
    {
        $this->assertSame('445566', HeldDraftService::cleanPharmacyOrgId(' 445566 '));
        $this->assertSame('7b0e3c1a-52f4', HeldDraftService::cleanPharmacyOrgId('7b0e3c1a-52f4'));
        foreach (['', '../../etc/cron.d', "1' OR '1'='1", '<script>', '12 34', str_repeat('1', 65)] as $bad) {
            $this->assertSame('', HeldDraftService::cleanPharmacyOrgId($bad), $bad);
        }
    }
}
