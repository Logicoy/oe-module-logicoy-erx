<?php

/**
 * What the prescribing screen sends when a favorite is saved or removed,
 * checked before it goes to the LogiCoy backend.
 *
 * The values come from a request, so each is held to the shape it can have:
 * an id is letters, digits and hyphens, an NDC is digits, a quantity is a
 * number, and the drug name and directions are one line of printable text of
 * a sensible length. Nothing here is clinical and nothing here talks to the
 * backend or the database.
 *
 * @package   OpenEMR Module: LogiCoy eRx
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace LogiCoy\ERx\Prescription;

class FavoriteInput
{
    // What medication() reports. They name a field, never its value.
    public const PROBLEM_DRUG = 'drugName';
    public const PROBLEM_NDC = 'ndcNumber';
    public const PROBLEM_SIG = 'sig';
    public const PROBLEM_QUANTITY = 'quantity';
    public const PROBLEM_DAYS = 'daysSupply';
    public const PROBLEM_REFILLS = 'refills';

    public const DRUG_MAX = 255;
    public const SIG_MAX = 1000;

    // A single drug. Compound favorites are made in LogiCoy's own screens;
    // this module prescribes one NDC at a time.
    private const DRUG_TYPE_STANDARD = '1';

    /**
     * A favorite's id as the backend issues it, or null when the value is not
     * one string shaped like an id.
     */
    public static function id(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $value = trim($raw);

        return preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{0,63}$/', $value) === 1 ? $value : null;
    }

    /**
     * A pharmacy's directory id as the pharmacy search returns it, or null.
     */
    public static function pharmacyOrgId(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $value = HeldDraftService::cleanPharmacyOrgId($raw);

        return $value === '' ? null : $value;
    }

    /**
     * The prescribing form's medication (ndcNumber, drugName, sig, quantity,
     * daysSupply, refills) as the backend's favorite. Days supply and refills
     * may be left blank. When problems is not empty nothing may be saved.
     *
     * @param array<string, mixed> $request
     * @return array{medication: array<string, mixed>, problems: array<int, string>}
     */
    public static function medication(array $request): array
    {
        $problems = [];
        $text = static function (string $field) use ($request, &$problems): ?string {
            $raw = $request[$field] ?? '';
            if (!is_string($raw)) {
                // sig[]=..., or anything else that is not one value.
                $problems[] = $field;

                return null;
            }

            return trim($raw);
        };

        $ndc = $text(self::PROBLEM_NDC);
        $digits = $ndc === null ? '' : (preg_replace('/\D/', '', $ndc) ?? '');
        if (
            $ndc !== null
            && (preg_match('/^[0-9-]{9,13}$/', $ndc) !== 1 || strlen($digits) < 9 || strlen($digits) > 11)
        ) {
            $problems[] = self::PROBLEM_NDC;
        }

        $drug = $text(self::PROBLEM_DRUG);
        if ($drug !== null && !self::isLine($drug, self::DRUG_MAX)) {
            $problems[] = self::PROBLEM_DRUG;
        }

        $sig = $text(self::PROBLEM_SIG);
        if ($sig !== null && !self::isLine($sig, self::SIG_MAX)) {
            $problems[] = self::PROBLEM_SIG;
        }

        $quantity = $text(self::PROBLEM_QUANTITY);
        if (
            $quantity !== null
            && (preg_match('/^\d{1,7}(\.\d{1,4})?$/', $quantity) !== 1 || (float)$quantity <= 0)
        ) {
            $problems[] = self::PROBLEM_QUANTITY;
        }

        $days = $text(self::PROBLEM_DAYS);
        if ($days !== null && $days !== '' && (preg_match('/^\d{1,3}$/', $days) !== 1 || (int)$days < 1)) {
            $problems[] = self::PROBLEM_DAYS;
        }

        $refills = $text(self::PROBLEM_REFILLS);
        if ($refills !== null && $refills !== '' && preg_match('/^\d{1,2}$/', $refills) !== 1) {
            $problems[] = self::PROBLEM_REFILLS;
        }

        if ($problems !== []) {
            return ['medication' => [], 'problems' => array_values(array_unique($problems))];
        }

        $medication = [
            'rxDrugType' => self::DRUG_TYPE_STANDARD,
            'ndcNumber' => (string)$ndc,
            'prescribersDrugDescription' => (string)$drug,
            'sig' => (string)$sig,
            'noOfUnits' => (string)$quantity,
            'refillCount' => (int)$refills,
        ];
        if ((string)$days !== '') {
            $medication['daysSupply'] = (int)$days;
        }

        return ['medication' => $medication, 'problems' => []];
    }

    /**
     * What to tell the prescriber about a favorite that was not saved.
     * Carries no value from the request.
     *
     * @param array<int, string> $problems PROBLEM_* keys
     */
    public static function message(array $problems): string
    {
        $lines = [
            self::PROBLEM_DRUG => xl('Choose a drug from the search results.'),
            self::PROBLEM_NDC => xl('The drug has no usable NDC number.'),
            self::PROBLEM_SIG => xl('Enter the directions, on one line.'),
            self::PROBLEM_QUANTITY => xl('The quantity is a number greater than zero.'),
            self::PROBLEM_DAYS => xl('Days supply is a whole number from 1 to 999, or blank.'),
            self::PROBLEM_REFILLS => xl('Refills is a whole number from 0 to 99, or blank.'),
        ];

        return implode(' ', array_values(array_intersect_key($lines, array_flip($problems))));
    }

    /**
     * One line of printable text, not empty and no longer than $max.
     */
    private static function isLine(string $value, int $max): bool
    {
        return $value !== ''
            && mb_check_encoding($value, 'UTF-8')
            && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1
            && mb_strlen($value) <= $max;
    }
}
