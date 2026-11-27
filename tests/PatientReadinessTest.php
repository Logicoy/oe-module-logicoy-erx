<?php

/**
 * What OpenEMR must hold before a patient is sent to the eRx side: the
 * demographics the backend requires, the pediatric height and weight, and the
 * one-foot floor on height. Synthetic patients only.
 *
 * @package   OpenEMR Module: LogiCoy eRx
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace LogiCoy\ERx\Tests;

use DateTimeImmutable;
use LogiCoy\ERx\Prescription\PatientNotReadyException;
use LogiCoy\ERx\Prescription\PatientReadiness;
use LogiCoy\ERx\Prescription\PediatricObservation;
use LogiCoy\ERx\Prescription\PrescriptionWriteException;
use PHPUnit\Framework\TestCase;

class PatientReadinessTest extends TestCase
{
    private const TODAY = '2026-11-25';

    private function asOf(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::TODAY);
    }

    /**
     * @param array<string, mixed> $over
     * @return array<string, mixed>
     */
    private function patient(array $over = []): array
    {
        return $over + [
            'DOB' => '1990-01-01',
            'phone_cell' => '(555) 010-0199',
            'phone_home' => '',
            'street' => '1 Test Street',
            'city' => 'Testville',
            'state' => 'CA',
            'postal_code' => '94954',
        ];
    }

    public function testACompleteAdultIsReady(): void
    {
        $this->assertSame([], PatientReadiness::problems($this->patient(), [], $this->asOf()));
    }

    public function testEachMissingDemographicIsNamed(): void
    {
        $this->assertSame(
            [
                PatientReadiness::DOB,
                PatientReadiness::PHONE,
                PatientReadiness::ADDRESS_STREET,
                PatientReadiness::ADDRESS_CITY,
                PatientReadiness::ADDRESS_STATE,
                PatientReadiness::ADDRESS_POSTAL_CODE,
            ],
            PatientReadiness::problems([], [], $this->asOf())
        );

        $this->assertSame(
            [PatientReadiness::ADDRESS_CITY],
            PatientReadiness::problems($this->patient(['city' => '  ']), [], $this->asOf())
        );
        $this->assertSame(
            [PatientReadiness::DOB],
            PatientReadiness::problems($this->patient(['DOB' => '0000-00-00']), [], $this->asOf())
        );
    }

    public function testThePhoneIsTheFirstFullTenDigitNumber(): void
    {
        $this->assertSame('5550100199', PatientReadiness::phone($this->patient()));
        // A leading US country code is dropped.
        $this->assertSame('5550100199', PatientReadiness::phone(['phone_cell' => '+1 555-010-0199']));
        // A partial mobile number does not hide a usable home number.
        $this->assertSame('5550100142', PatientReadiness::phone([
            'phone_cell' => '010-0199',
            'phone_home' => '555.010.0142',
        ]));

        foreach (['', '010-0199', '555 010 0199 ext 12345', 'none'] as $unusable) {
            $this->assertSame('', PatientReadiness::phone(['phone_cell' => $unusable]), $unusable);
            $this->assertSame(
                [PatientReadiness::PHONE],
                PatientReadiness::problems($this->patient(['phone_cell' => $unusable]), [], $this->asOf()),
                $unusable
            );
        }
    }

    public function testTheCountryIsSentAsTwoUppercaseLetters(): void
    {
        // OpenEMR's stock country list holds "USA"; the backend answers
        // "Country Code must be exactly 2 uppercase letters. Eg: US".
        $spellings = [
            '', '  ', 'USA', 'usa', 'US', 'us', 'U.S.', 'U.S.A.', 'U S A', 'United States', 'UNITED STATES',
            'United States Of America', 'United States of America', 'The United States of America', 'America',
        ];
        foreach ($spellings as $us) {
            $this->assertSame('US', PatientReadiness::countryCode(['country_code' => $us]), $us);
        }
        $this->assertSame('US', PatientReadiness::countryCode([]));
        $this->assertSame('CA', PatientReadiness::countryCode(['country_code' => 'ca']));

        // No guess is made for a country the module cannot give a code for.
        foreach (['CAN', 'Canada', 'U5', '123'] as $unknown) {
            $this->assertSame('', PatientReadiness::countryCode(['country_code' => $unknown]), $unknown);
            $this->assertSame(
                [PatientReadiness::ADDRESS_COUNTRY],
                PatientReadiness::problems($this->patient(['country_code' => $unknown]), [], $this->asOf()),
                $unknown
            );
        }
        $this->assertSame(
            [],
            PatientReadiness::problems($this->patient(['country_code' => 'USA']), [], $this->asOf())
        );

        $GLOBALS['temp_skip_translations'] = true;
        $lines = PatientReadiness::lines([PatientReadiness::ADDRESS_COUNTRY]);
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('two-letter country code, such as US', $lines[0]);
        $this->assertStringContainsString('Demographics', $lines[0]);
    }

    public function testAChildWithNothingOnFileIsToldAboutDemographicsAndVitalsTogether(): void
    {
        // The patient that prompted this: an infant with no phone, no address
        // and no vitals form.
        $this->assertSame(
            [
                PatientReadiness::PHONE,
                PatientReadiness::ADDRESS_STREET,
                PatientReadiness::ADDRESS_CITY,
                PatientReadiness::ADDRESS_STATE,
                PatientReadiness::ADDRESS_POSTAL_CODE,
                PediatricObservation::MISSING_HEIGHT,
                PediatricObservation::MISSING_HEIGHT_DATE,
                PediatricObservation::MISSING_WEIGHT,
                PediatricObservation::MISSING_WEIGHT_DATE,
            ],
            PatientReadiness::problems(['DOB' => '2026-07-08'], [], $this->asOf())
        );
    }

    public function testAHeightUnderOneFootIsRefusedAsAHeightProblemNotAMissingOne(): void
    {
        // 10 cm and 10 kg typed into the metric boxes: OpenEMR stores 3.94 in
        // and 22.05 lb. The backend answers "Minimum height in feet must be at
        // least 1".
        $vitals = [['date' => '2026-11-25 14:53:03', 'height' => '3.937008', 'weight' => '22.046226']];

        $this->assertSame(
            [PatientReadiness::HEIGHT_UNDER_ONE_FOOT],
            PatientReadiness::vitalsProblems('2026-07-08', $vitals, $this->asOf())
        );
        $this->assertSame(
            [PatientReadiness::HEIGHT_UNDER_ONE_FOOT],
            PatientReadiness::problems($this->patient(['DOB' => '2026-07-08']), $vitals, $this->asOf())
        );
    }

    public function testAHeightOfAFootOrMoreIsAccepted(): void
    {
        foreach (['11.6', '12', '24.5'] as $inches) {
            $this->assertSame(
                [],
                PatientReadiness::vitalsProblems(
                    '2026-07-08',
                    [['date' => '2026-11-25', 'height' => $inches, 'weight' => '14']],
                    $this->asOf()
                ),
                $inches
            );
        }
    }

    public function testAnAdultIsNeverHeldToTheHeightRule(): void
    {
        $this->assertSame(
            [],
            PatientReadiness::vitalsProblems(
                '1990-01-01',
                [['date' => '2026-11-25', 'height' => '3.9', 'weight' => '150']],
                $this->asOf()
            )
        );
    }

    public function testTheMessageSaysWhatToRecordAndOnWhichScreen(): void
    {
        // xl() would otherwise look the string up in the translation tables.
        $GLOBALS['temp_skip_translations'] = true;

        $lines = PatientReadiness::lines([
            PatientReadiness::PHONE,
            PatientReadiness::ADDRESS_POSTAL_CODE,
            PediatricObservation::MISSING_WEIGHT,
            PediatricObservation::MISSING_WEIGHT_DATE,
            PatientReadiness::HEIGHT_UNDER_ONE_FOOT,
        ]);

        $this->assertCount(3, $lines);
        $this->assertStringContainsString(
            'Not recorded in OpenEMR: Mobile Phone or Home Phone (10 digits), Postal Code.',
            $lines[0]
        );
        $this->assertStringContainsString('Demographics', $lines[0]);
        $this->assertStringNotContainsString('City', $lines[0]);
        $this->assertStringContainsString('Not recorded in OpenEMR: Weight, Weight Observation Date.', $lines[1]);
        $this->assertStringContainsString('under 1 ft (12 in)', $lines[2]);
        $this->assertStringContainsString('Vitals form', $lines[2]);

        $this->assertSame(implode(' ', $lines), PatientReadiness::message([
            PatientReadiness::PHONE,
            PatientReadiness::ADDRESS_POSTAL_CODE,
            PediatricObservation::MISSING_WEIGHT,
            PediatricObservation::MISSING_WEIGHT_DATE,
            PatientReadiness::HEIGHT_UNDER_ONE_FOOT,
        ]));
        // xl() turns an apostrophe into a backtick on screen.
        $this->assertStringNotContainsString("'", implode(' ', $lines));

        $this->assertSame([], PatientReadiness::lines([]));
        $this->assertCount(1, PatientReadiness::lines([PatientReadiness::HEIGHT_UNDER_ONE_FOOT]));
    }

    public function testTheExceptionCarriesTheProblemKeysAndNoPatientDetails(): void
    {
        $e = new PatientNotReadyException([PatientReadiness::PHONE, PediatricObservation::MISSING_HEIGHT]);

        $this->assertSame([PatientReadiness::PHONE, PediatricObservation::MISSING_HEIGHT], $e->getProblems());
        $this->assertSame('Patient is not ready for eRx: phone, height', $e->getMessage());
        $this->assertInstanceOf(PrescriptionWriteException::class, $e);
    }
}
