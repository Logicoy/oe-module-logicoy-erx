<?php

/**
 * What a prescriber typed into the pharmacy search, checked before it is sent
 * to the LogiCoy directory.
 *
 * The directory search takes a pharmacy name, a city, a state and a ZIP
 * (pharmacySearchFilters: organizationName, city, stateProvince, postalCode).
 * The values come from a request, so each is held to the shape it can have:
 * a state is two letters, a ZIP is digits, a city is a place name, and a
 * pharmacy name is printable text of a sensible length. Nothing here talks to
 * the backend or the database.
 *
 * @package   OpenEMR Module: LogiCoy eRx
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace LogiCoy\ERx\Prescription;

class PharmacySearchInput
{
    // What parse() reports. They name a field, never its value.
    public const PROBLEM_NAME = 'name';
    public const PROBLEM_CITY = 'city';
    public const PROBLEM_STATE = 'state';
    public const PROBLEM_ZIP = 'zip';
    public const PROBLEM_EMPTY = 'empty';

    public const NAME_MAX = 100;
    public const CITY_MAX = 60;

    /**
     * The search as the screen sends it (name, city, state, zip) turned into
     * the backend's filters. A field left blank is left out. When problems is
     * not empty the search must not be run.
     *
     * @param array<string, mixed> $request
     * @return array{filters: array<string, string>, problems: array<int, string>}
     */
    public static function parse(array $request): array
    {
        $filters = [];
        $problems = [];

        $read = [
            self::PROBLEM_NAME => ['organizationName', self::name(...)],
            self::PROBLEM_CITY => ['city', self::city(...)],
            self::PROBLEM_STATE => ['stateProvince', self::state(...)],
            self::PROBLEM_ZIP => ['postalCode', self::zip(...)],
        ];
        foreach ($read as $field => [$filter, $clean]) {
            $raw = $request[$field] ?? '';
            if (!is_string($raw)) {
                // name[]=..., or anything else that is not one value.
                $problems[] = $field;
                continue;
            }
            if (trim($raw) === '') {
                continue;
            }
            $value = $clean($raw);
            if ($value === null) {
                $problems[] = $field;
                continue;
            }
            $filters[$filter] = $value;
        }

        if ($problems === [] && $filters === []) {
            $problems[] = self::PROBLEM_EMPTY;
        }

        return ['filters' => $filters, 'problems' => $problems];
    }

    /**
     * What to tell the prescriber about a refused search. Carries no value
     * from the request.
     *
     * @param array<int, string> $problems PROBLEM_* keys
     */
    public static function message(array $problems): string
    {
        $lines = [
            self::PROBLEM_EMPTY => xl('Enter a pharmacy name, a city, a state or a ZIP to search.'),
            self::PROBLEM_NAME => xl('The pharmacy name is too long or has characters that cannot be searched for.'),
            self::PROBLEM_CITY => xl('The city can hold letters, spaces, periods, apostrophes and hyphens only.'),
            self::PROBLEM_STATE => xl('The state is its two-letter code, such as CA.'),
            self::PROBLEM_ZIP => xl('The ZIP is up to five digits.'),
        ];

        return implode(' ', array_values(array_intersect_key($lines, array_flip($problems))));
    }

    /**
     * A pharmacy name: one line of text, at most NAME_MAX characters. Names
     * carry digits and punctuation ("CVS/pharmacy #1234"), so only control
     * characters are refused. Null when it cannot be used.
     */
    public static function name(string $raw): ?string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $raw) === 1 || !mb_check_encoding($raw, 'UTF-8')) {
            return null;
        }
        $value = trim(preg_replace('/\s+/u', ' ', $raw) ?? '');

        return $value !== '' && mb_strlen($value) <= self::NAME_MAX ? $value : null;
    }

    /**
     * A city: letters, with spaces, periods, apostrophes and hyphens between
     * them ("St. Louis", "Coeur d'Alene", "Winston-Salem").
     */
    public static function city(string $raw): ?string
    {
        if (!mb_check_encoding($raw, 'UTF-8')) {
            return null;
        }
        $value = trim(preg_replace('/ +/', ' ', $raw) ?? '');
        if (mb_strlen($value) > self::CITY_MAX) {
            return null;
        }

        return preg_match('/^\p{L}[\p{L} .\'\-]*$/u', $value) === 1 ? $value : null;
    }

    /**
     * A state as its two-letter code, upper case.
     */
    public static function state(string $raw): ?string
    {
        $value = strtoupper(trim($raw));

        return preg_match('/^[A-Z]{2}$/', $value) === 1 ? $value : null;
    }

    /**
     * A ZIP: five digits, taken from ZIP+4 where that was typed. Fewer than
     * five digits are passed as typed, as the screen always has.
     */
    public static function zip(string $raw): ?string
    {
        $value = trim($raw);
        if (preg_match('/^(\d{5})(?:-?\d{4})?$/', $value, $m) === 1) {
            return $m[1];
        }

        return preg_match('/^\d{1,4}$/', $value) === 1 ? $value : null;
    }
}
