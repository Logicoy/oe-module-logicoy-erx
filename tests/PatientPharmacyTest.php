<?php

/**
 * The pharmacy on a patient's chart, turned into a directory search. The rows
 * are what OpenEMR's pharmacies and addresses tables hold; synthetic only.
 *
 * @package   OpenEMR Module: LogiCoy eRx
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace LogiCoy\ERx\Tests;

use LogiCoy\ERx\Prescription\PatientPharmacy;
use LogiCoy\ERx\Prescription\PharmacySearchInput;
use PHPUnit\Framework\TestCase;

class PatientPharmacyTest extends TestCase
{
    /**
     * @param array<string, mixed> $over
     * @return array<string, mixed>
     */
    private function row(array $over = []): array
    {
        return $over + [
            'name' => 'Synthetic Corner Pharmacy',
            'line1' => '1 Test Street',
            'city' => 'Testville',
            'state' => 'CA',
            'zip' => '90000',
        ];
    }

    public function testNameAndZipAreSearchedWhenThereIsAZip(): void
    {
        $terms = PatientPharmacy::searchTerms($this->row());

        $this->assertSame('Synthetic Corner Pharmacy', $terms['name']);
        $this->assertSame('90000', $terms['zip']);
        $this->assertSame('', $terms['city']);
        $this->assertSame('', $terms['state']);
        $this->assertSame('Synthetic Corner Pharmacy, 1 Test Street, Testville, CA 90000', $terms['label']);
    }

    public function testCityAndStateAreSearchedWhenThereIsNoUsableZip(): void
    {
        foreach (['', '900', 'n/a'] as $zip) {
            $terms = PatientPharmacy::searchTerms($this->row(['zip' => $zip]));

            $this->assertSame('', $terms['zip']);
            $this->assertSame('Testville', $terms['city']);
            $this->assertSame('CA', $terms['state']);
        }
    }

    public function testAStateWrittenOutIsNotSent(): void
    {
        $terms = PatientPharmacy::searchTerms($this->row(['zip' => '', 'state' => 'California']));

        $this->assertSame('Testville', $terms['city']);
        $this->assertSame('', $terms['state']);
    }

    public function testZipPlusFourIsCutToFiveDigits(): void
    {
        $this->assertSame('90000', PatientPharmacy::searchTerms($this->row(['zip' => '90000-1234']))['zip']);
    }

    public function testAPharmacyWithNoAddressIsSearchedByName(): void
    {
        // The LEFT JOIN gives nulls when the pharmacy has no address row.
        $terms = PatientPharmacy::searchTerms(
            ['name' => 'Synthetic Corner Pharmacy', 'line1' => null, 'city' => null, 'state' => null, 'zip' => null]
        );

        $this->assertSame('Synthetic Corner Pharmacy', $terms['name']);
        $this->assertSame('', $terms['zip'] . $terms['city'] . $terms['state']);
        $this->assertSame('Synthetic Corner Pharmacy', $terms['label']);
    }

    public function testNothingToSearchForIsNoOffer(): void
    {
        $this->assertNull(PatientPharmacy::searchTerms(['name' => '', 'city' => '', 'state' => 'CA', 'zip' => '']));
        $this->assertNull(PatientPharmacy::searchTerms([]));
    }

    public function testFreeTextFromTheChartIsHeldToTheSearchRules(): void
    {
        $terms = PatientPharmacy::searchTerms($this->row([
            'name' => str_repeat('n', 300),
            'city' => '<img src=x onerror=alert(1)>',
            'zip' => "90000' OR 1=1",
        ]));

        // A long name is cut, not dropped; the other two do not fit and are
        // left out, so the search these terms make is one parse() accepts.
        $this->assertSame(PharmacySearchInput::NAME_MAX, mb_strlen($terms['name']));
        $this->assertSame('', $terms['city']);
        $this->assertSame('', $terms['zip']);
        $this->assertSame([], PharmacySearchInput::parse($terms)['problems']);
    }

    public function testEveryOfferIsASearchTheApiAccepts(): void
    {
        $rows = [
            $this->row(),
            $this->row(['zip' => '']),
            $this->row(['zip' => '', 'city' => '']),
            $this->row(['name' => "Synthetic\tPharmacy\n#2"]),
            $this->row(['name' => '']),
        ];
        foreach ($rows as $row) {
            $terms = PatientPharmacy::searchTerms($row);

            $this->assertNotNull($terms);
            $this->assertSame([], PharmacySearchInput::parse($terms)['problems']);
        }
    }

    public function testTheLabelIsOneLine(): void
    {
        $terms = PatientPharmacy::searchTerms(
            $this->row(['name' => "Synthetic\r\nPharmacy", 'line1' => "1 Test\tStreet"])
        );

        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', $terms['label']);
    }
}
