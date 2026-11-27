<?php

/**
 * What OpenEMR still has to hold before a patient can go to the eRx side.
 *
 * The backend refuses a patient with no date of birth, phone or address
 * (PatientAddModel and AddressModel in the LogiCoy OpenAPI document), a
 * patient under 19 without height, weight and their dates, and a height below
 * one foot ("heightInFeet: Minimum height in feet must be at least 1", seen on
 * staging 2026-11-25). Its validation error does not say where in OpenEMR the
 * value belongs, so the same rules are checked here first and the prescriber
 * is told what to record and on which screen.
 *
 * This mirrors the backend's input rules only; it decides nothing clinical.
 * Free of database access so it is unit testable: PatientSync and the
 * prescribing screen hand it the patient_data row and the form_vitals rows.
 *
 * Problems are reported as keys, never values, so they are safe in a log.
 *
 * @package   OpenEMR Module: LogiCoy eRx
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace LogiCoy\ERx\Prescription;

use DateTimeImmutable;

class PatientReadiness
{
    public const DOB = 'dob';
    public const PHONE = 'phone';
    public const ADDRESS_STREET = 'address_street';
    public const ADDRESS_CITY = 'address_city';
    public const ADDRESS_STATE = 'address_state';
    public const ADDRESS_POSTAL_CODE = 'address_postal_code';
    public const ADDRESS_COUNTRY = 'address_country';
    public const HEIGHT_UNDER_ONE_FOOT = 'height_under_one_foot';

    /** A US number: the eRx network takes ten digits. */
    private const PHONE_DIGITS = 10;

    /**
     * How OpenEMR installs spell the United States. The stock country list
     * holds the single option "USA", and the backend takes two uppercase
     * letters only ("Country Code must be exactly 2 uppercase letters. Eg:
     * US", seen on staging 2026-11-25).
     */
    private const UNITED_STATES = [
        'US',
        'USA',
        'UNITEDSTATES',
        'UNITEDSTATESOFAMERICA',
        'THEUNITEDSTATES',
        'THEUNITEDSTATESOFAMERICA',
        'AMERICA',
    ];

    /**
     * Everything that would make the backend refuse this patient, in the
     * order the screen lists it: demographics, then the PediatricObservation
     * MISSING_* keys, then a height it will not take. Empty when the patient
     * can be sent.
     *
     * @param array<string, mixed> $patient the patient_data row
     * @param array<int, array<string, mixed>> $vitalsRows as for PediatricObservation::build()
     * @return array<int, string>
     */
    public static function problems(array $patient, array $vitalsRows, ?DateTimeImmutable $asOf = null): array
    {
        return array_merge(
            self::demographicProblems($patient),
            self::vitalsProblems((string)($patient['DOB'] ?? ''), $vitalsRows, $asOf)
        );
    }

    /**
     * The date of birth, phone and address parts OpenEMR does not hold.
     *
     * @param array<string, mixed> $patient the patient_data row
     * @return array<int, string>
     */
    public static function demographicProblems(array $patient): array
    {
        $problems = [];

        $dob = substr(trim((string)($patient['DOB'] ?? '')), 0, 10);
        if ($dob === '' || str_starts_with($dob, '0000')) {
            $problems[] = self::DOB;
        }
        if (self::phone($patient) === '') {
            $problems[] = self::PHONE;
        }

        $address = [
            self::ADDRESS_STREET => 'street',
            self::ADDRESS_CITY => 'city',
            self::ADDRESS_STATE => 'state',
            self::ADDRESS_POSTAL_CODE => 'postal_code',
        ];
        foreach ($address as $key => $column) {
            if (trim((string)($patient[$column] ?? '')) === '') {
                $problems[] = $key;
            }
        }
        if (self::countryCode($patient) === '') {
            $problems[] = self::ADDRESS_COUNTRY;
        }

        return $problems;
    }

    /**
     * What is wrong with the height and weight of a patient under 19: the
     * values not on file, or a height the backend will not take. Empty for an
     * adult or an unknown date of birth.
     *
     * @param array<int, array<string, mixed>> $vitalsRows
     * @return array<int, string>
     */
    public static function vitalsProblems(string $dob, array $vitalsRows, ?DateTimeImmutable $asOf = null): array
    {
        $problems = PediatricObservation::missing($dob, $vitalsRows, $asOf);

        $fields = PediatricObservation::build($dob, $vitalsRows, $asOf);
        if (($fields[PediatricObservation::FIELD_HEIGHT_FEET] ?? 1) < 1) {
            $problems[] = self::HEIGHT_UNDER_ONE_FOOT;
        }

        return $problems;
    }

    /**
     * The number to send: the mobile phone when it is a full ten digits,
     * otherwise the home phone, otherwise ''. A leading country code is
     * dropped.
     *
     * @param array<string, mixed> $patient the patient_data row
     */
    public static function phone(array $patient): string
    {
        foreach (['phone_cell', 'phone_home'] as $column) {
            $digits = preg_replace('/\D/', '', (string)($patient[$column] ?? '')) ?? '';
            if (strlen($digits) === self::PHONE_DIGITS + 1 && $digits[0] === '1') {
                $digits = substr($digits, 1);
            }
            if (strlen($digits) === self::PHONE_DIGITS) {
                return $digits;
            }
        }

        return '';
    }

    /**
     * The two-letter country code to send. No country on file means the
     * United States, as does any usual spelling of it; another two-letter
     * code is passed on in upper case. '' for anything else, since guessing a
     * code for it would put the wrong country on a prescription.
     *
     * @param array<string, mixed> $patient the patient_data row
     */
    public static function countryCode(array $patient): string
    {
        $country = strtoupper(trim((string)($patient['country_code'] ?? '')));
        // Letters only, so "U.S.A.", "U S A" and "United States" all match.
        $letters = preg_replace('/[^A-Z]/', '', $country) ?? '';

        if ($country === '' || in_array($letters, self::UNITED_STATES, true)) {
            return 'US';
        }

        return preg_match('/^[A-Z]{2}$/', $country) === 1 ? $country : '';
    }

    /**
     * What to tell the prescriber, one sentence group per screen the fix is
     * made on. Names no patient and no value.
     *
     * @param array<int, string> $problems keys from problems()
     * @return array<int, string>
     */
    public static function lines(array $problems): array
    {
        $lines = [];

        $labels = [
            self::DOB => xl('DOB'),
            self::PHONE => xl('Mobile Phone or Home Phone (10 digits)'),
            self::ADDRESS_STREET => xl('Address'),
            self::ADDRESS_CITY => xl('City'),
            self::ADDRESS_STATE => xl('State'),
            self::ADDRESS_POSTAL_CODE => xl('Postal Code'),
        ];
        $named = array_values(array_intersect_key($labels, array_flip($problems)));
        if ($named !== []) {
            $lines[] = xl('An electronic prescription must carry the date of birth, a phone number and the full address of the patient.')
                . ' ' . xl('Not recorded in OpenEMR') . ': ' . implode(', ', $named) . '. '
                . xl('Add them in Demographics for this patient (the Who and Contact sections), then try again.');
        }

        if (in_array(self::ADDRESS_COUNTRY, $problems, true)) {
            $lines[] = xl('The Country recorded for this patient is not one the eRx network can use: it takes a two-letter country code, such as US.')
                . ' ' . xl('Change it in Demographics for this patient (the Contact section), then try again.');
        }

        $vitals = array_values(array_intersect($problems, [
            PediatricObservation::MISSING_HEIGHT,
            PediatricObservation::MISSING_HEIGHT_DATE,
            PediatricObservation::MISSING_WEIGHT,
            PediatricObservation::MISSING_WEIGHT_DATE,
        ]));
        if ($vitals !== []) {
            $lines[] = PediatricObservation::missingMessage($vitals);
        }

        if (in_array(self::HEIGHT_UNDER_ONE_FOOT, $problems, true)) {
            $lines[] = xl('The latest height recorded for this patient is under 1 ft (12 in), and the eRx network accepts 1 ft or more.')
                . ' ' . xl('Check the height in the latest Vitals form (it may have been typed in the wrong unit), correct it, then try again.');
        }

        return $lines;
    }

    /**
     * @param array<int, string> $problems keys from problems()
     */
    public static function message(array $problems): string
    {
        return implode(' ', self::lines($problems));
    }
}
