<?php

/**
 * The pharmacy search fields as they arrive from a request: what is passed on
 * to the LogiCoy directory, what is refused, and that a refusal never repeats
 * what was typed.
 *
 * @package   OpenEMR Module: LogiCoy eRx
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace LogiCoy\ERx\Tests;

use LogiCoy\ERx\Prescription\PharmacySearchInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PharmacySearchInputTest extends TestCase
{
    public function testAllFourFieldsBecomeTheBackendFilters(): void
    {
        $search = PharmacySearchInput::parse([
            'name' => '  Synthetic   Corner Pharmacy #12 ',
            'city' => ' Testville ',
            'state' => 'ca',
            'zip' => '90000-1234',
            // Anything else in the request is not a filter.
            'action' => 'pharmacy-search',
            'pharmacyOrgId' => '1',
        ]);

        $this->assertSame([], $search['problems']);
        $this->assertSame([
            'organizationName' => 'Synthetic Corner Pharmacy #12',
            'city' => 'Testville',
            'stateProvince' => 'CA',
            'postalCode' => '90000',
        ], $search['filters']);
    }

    public function testBlankFieldsAreLeftOut(): void
    {
        $search = PharmacySearchInput::parse(['name' => '', 'city' => 'Testville', 'state' => 'TX', 'zip' => '  ']);

        $this->assertSame([], $search['problems']);
        $this->assertSame(['city' => 'Testville', 'stateProvince' => 'TX'], $search['filters']);
    }

    public function testASearchWithNothingInItIsRefused(): void
    {
        foreach ([[], ['name' => '', 'city' => ' ', 'state' => '', 'zip' => '']] as $request) {
            $search = PharmacySearchInput::parse($request);

            $this->assertSame([PharmacySearchInput::PROBLEM_EMPTY], $search['problems']);
            $this->assertSame([], $search['filters']);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function cityNames(): array
    {
        return [
            'plain' => ['Testville'],
            'period' => ['St. Louis'],
            'apostrophe' => ["Coeur d'Alene"],
            'hyphen' => ['Winston-Salem'],
            'accent' => ['Cañon City'],
        ];
    }

    #[DataProvider('cityNames')]
    public function testCityNamesAreAccepted(string $city): void
    {
        $this->assertSame($city, PharmacySearchInput::city($city));
    }

    public function testAPartialZipIsPassedAsTyped(): void
    {
        $this->assertSame('900', PharmacySearchInput::zip('900'));
        $this->assertSame('90000', PharmacySearchInput::zip('900001234'));
    }

    /**
     * @return array<string, array{0: string, 1: mixed}>
     */
    public static function refused(): array
    {
        return [
            'state as a name' => ['state', 'California'],
            'state with a digit' => ['state', 'C1'],
            'state with a quote' => ['state', "C'"],
            'state as a path' => ['state', '..'],
            'state as an array' => ['state', ['CA']],
            'zip with letters' => ['zip', '9000A'],
            'zip too long' => ['zip', '900001234567'],
            'zip with SQL' => ['zip', "90000' OR '1'='1"],
            'zip as an array' => ['zip', ['90000']],
            'city with markup' => ['city', '<script>alert(1)</script>'],
            'city with SQL' => ['city', "Testville'; DROP TABLE pharmacies; --"],
            'city with a line break' => ['city', "Test\nville"],
            'city starting with punctuation' => ['city', '-Testville'],
            'city too long' => ['city', str_repeat('a', PharmacySearchInput::CITY_MAX + 1)],
            'city not UTF-8' => ['city', "Test\xFFville"],
            'name with a null byte' => ['name', "Synthetic\0Pharmacy"],
            'name with a line break' => ['name', "Synthetic\r\nPharmacy"],
            'name too long' => ['name', str_repeat('a', PharmacySearchInput::NAME_MAX + 1)],
            'name not UTF-8' => ['name', "Synthetic\xC3\x28"],
            'name as an array' => ['name', ['Synthetic']],
        ];
    }

    #[DataProvider('refused')]
    public function testAValueThatDoesNotFitIsRefusedAndNothingIsSearched(string $field, mixed $value): void
    {
        // A second, valid field: one bad field refuses the whole search.
        $request = ['name' => 'Synthetic Pharmacy', 'city' => 'Testville'];
        $request[$field] = $value;

        $search = PharmacySearchInput::parse($request);

        $this->assertSame([$field], $search['problems']);

        // xl() would otherwise look the string up in the translation tables.
        $GLOBALS['temp_skip_translations'] = true;
        $message = PharmacySearchInput::message($search['problems']);
        $this->assertNotSame('', $message);
        if (is_string($value)) {
            $this->assertStringNotContainsString($value, $message);
        }
    }

    public function testEveryBadFieldIsNamed(): void
    {
        $search = PharmacySearchInput::parse(['name' => 'Synthetic', 'state' => 'Texas', 'zip' => 'abc']);

        $this->assertSame(
            [PharmacySearchInput::PROBLEM_STATE, PharmacySearchInput::PROBLEM_ZIP],
            $search['problems']
        );
    }

    public function testAPharmacyNameKeepsItsPunctuation(): void
    {
        // Sent to the backend as a JSON value and shown through esc() on the
        // screen, so punctuation is data here, not something to strip.
        $name = "CVS/pharmacy #1234 & O'Brien's";

        $this->assertSame($name, PharmacySearchInput::name($name));
    }
}
