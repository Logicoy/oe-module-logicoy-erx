<?php

/**
 * The pharmacy recorded on a patient's chart (Demographics, Choices,
 * Pharmacy), as something to look for in the LogiCoy pharmacy directory.
 *
 * OpenEMR's pharmacy list and the LogiCoy directory are separate lists with
 * no shared identifier this module can rely on, so the chart's pharmacy is
 * never turned into a directory entry here. It is offered as a search: its
 * name with its ZIP, or with its city and state when it has no usable ZIP,
 * and the prescriber picks the matching entry from the results.
 *
 * Read only. forPatient() reads core tables; searchTerms() is pure.
 *
 * @package   OpenEMR Module: LogiCoy eRx
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace LogiCoy\ERx\Prescription;

use OpenEMR\Common\Database\QueryUtils;

class PatientPharmacy
{
    /**
     * The search to offer for this patient, or null when the chart names no
     * pharmacy or nothing about it can be searched for.
     *
     * @return array{name: string, city: string, state: string, zip: string, label: string}|null
     */
    public static function forPatient(int $pid): ?array
    {
        if ($pid <= 0) {
            return null;
        }

        // addresses.foreign_id holds the pharmacy's id, as core's own
        // Pharmacy class reads it. The lowest address id is the one core
        // created with the pharmacy.
        $rows = QueryUtils::fetchRecords(
            'SELECT ph.name, a.line1, a.city, a.state, a.zip '
            . 'FROM patient_data pd '
            . 'JOIN pharmacies ph ON ph.id = pd.pharmacy_id '
            . 'LEFT JOIN addresses a ON a.foreign_id = ph.id '
            . 'WHERE pd.pid = ? AND pd.pharmacy_id > 0 '
            . 'ORDER BY a.id LIMIT 1',
            [$pid]
        );

        return isset($rows[0]) ? self::searchTerms($rows[0]) : null;
    }

    /**
     * Turn a pharmacies row (with its address) into search fields. OpenEMR's
     * fields are free text, so each part is held to the same rule as a typed
     * search (PharmacySearchInput) and one that does not fit is left blank
     * rather than sent.
     *
     * @param array<string, mixed> $row name, line1, city, state, zip
     * @return array{name: string, city: string, state: string, zip: string, label: string}|null
     */
    public static function searchTerms(array $row): ?array
    {
        $text = static fn(string $key): string => is_scalar($row[$key] ?? null) ? trim((string)$row[$key]) : '';

        $rawName = $text('name');
        $name = $rawName === ''
            ? ''
            : (string)PharmacySearchInput::name(mb_substr($rawName, 0, PharmacySearchInput::NAME_MAX));
        $zip = (string)PharmacySearchInput::zip($text('zip'));
        // A partial ZIP on the chart is a typing slip, not a search.
        $zip = strlen($zip) === 5 ? $zip : '';
        $city = (string)PharmacySearchInput::city($text('city'));
        $state = (string)PharmacySearchInput::state($text('state'));

        if ($name === '' && $zip === '' && $city === '') {
            return null;
        }

        // What the prescriber is shown, so they can recognise the entry:
        // "Name, 1 Main St, Springfield, IL 62701".
        $label = implode(', ', array_filter([
            $rawName !== '' ? self::oneLine($rawName) : '',
            self::oneLine($text('line1')),
            self::oneLine($text('city')),
            trim(self::oneLine($text('state')) . ' ' . self::oneLine($text('zip'))),
        ], static fn(string $part): bool => $part !== ''));

        return [
            'name' => $name,
            // The ZIP narrows better than the city, and a city spelled two
            // ways would hide the pharmacy; so one or the other.
            'city' => $zip === '' ? $city : '',
            'state' => $zip === '' && $city !== '' ? $state : '',
            'zip' => $zip,
            'label' => $label,
        ];
    }

    private static function oneLine(string $value): string
    {
        return mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? ''), 0, 120);
    }
}
