<?php

/**
 * What the prescribing screen sends when a favorite is saved or removed:
 * what is passed on to the LogiCoy backend, what is refused, and that a
 * refusal never repeats what was sent. All values are synthetic.
 *
 * @package   OpenEMR Module: LogiCoy eRx
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace LogiCoy\ERx\Tests;

use LogiCoy\ERx\Prescription\FavoriteInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FavoriteInputTest extends TestCase
{
    protected function setUp(): void
    {
        // message() goes through xl(); no translation table in a unit test.
        $GLOBALS['temp_skip_translations'] = true;
    }

    /** @return array<string, string> */
    private function form(): array
    {
        return [
            'ndcNumber' => '00000000001',
            'drugName' => 'SYNTHETIC DRUG 10 MG Tablet',
            'sig' => 'Take 1 tablet by mouth daily',
            'quantity' => '30',
            'daysSupply' => '30',
            'refills' => '2',
        ];
    }

    public function testTheFormBecomesTheBackendFavorite(): void
    {
        $input = FavoriteInput::medication($this->form() + [
            // Anything else in the request is not part of a favorite.
            'action' => 'favorite-drug-add',
            'erxClinicianUserPKUuid' => 'someone-else',
            'rxDrugType' => '2',
        ]);

        $this->assertSame([], $input['problems']);
        $this->assertSame([
            'rxDrugType' => '1',
            'ndcNumber' => '00000000001',
            'prescribersDrugDescription' => 'SYNTHETIC DRUG 10 MG Tablet',
            'sig' => 'Take 1 tablet by mouth daily',
            'noOfUnits' => '30',
            'refillCount' => 2,
            'daysSupply' => 30,
        ], $input['medication']);
    }

    public function testDaysSupplyAndRefillsMayBeLeftBlank(): void
    {
        $input = FavoriteInput::medication(['daysSupply' => ' ', 'refills' => ''] + $this->form());

        $this->assertSame([], $input['problems']);
        $this->assertArrayNotHasKey('daysSupply', $input['medication']);
        $this->assertSame(0, $input['medication']['refillCount']);
    }

    public function testAQuantityMayBeADecimalAndAnNdcMayCarryHyphens(): void
    {
        $input = FavoriteInput::medication(['quantity' => ' 2.5 ', 'ndcNumber' => '00000-0000-01'] + $this->form());

        $this->assertSame([], $input['problems']);
        $this->assertSame('2.5', $input['medication']['noOfUnits']);
        $this->assertSame('00000-0000-01', $input['medication']['ndcNumber']);
    }

    /** @return array<string, array{string, mixed}> */
    public static function refusedFields(): array
    {
        return [
            'ndc missing' => ['ndcNumber', ''],
            'ndc too short' => ['ndcNumber', '12345678'],
            'ndc too long' => ['ndcNumber', '123456789012'],
            'ndc with letters' => ['ndcNumber', '0000000000A'],
            'ndc as a path' => ['ndcNumber', '../../../../etc/cron.d'],
            'ndc as a list' => ['ndcNumber', ['00000000001']],
            'drug missing' => ['drugName', '   '],
            'drug with a line break' => ['drugName', "SYNTHETIC\nDRUG"],
            'drug with a null byte' => ['drugName', "SYNTHETIC\0DRUG"],
            'drug too long' => ['drugName', str_repeat('A', 256)],
            'drug not utf-8' => ['drugName', "SYNTHETIC \xC3\x28"],
            'drug as a list' => ['drugName', ['SYNTHETIC DRUG']],
            'sig missing' => ['sig', ''],
            'sig with a line break' => ['sig', "Take 1\r\nX-Injected: 1"],
            'sig too long' => ['sig', str_repeat('a', 1001)],
            'sig as a list' => ['sig', ['Take 1']],
            'quantity missing' => ['quantity', ''],
            'quantity zero' => ['quantity', '0'],
            'quantity negative' => ['quantity', '-5'],
            'quantity as words' => ['quantity', 'thirty'],
            'quantity as an expression' => ['quantity', '30; DROP TABLE prescriptions'],
            'quantity exponent' => ['quantity', '1e9'],
            'quantity as a list' => ['quantity', ['30']],
            'days zero' => ['daysSupply', '0'],
            'days negative' => ['daysSupply', '-1'],
            'days too many' => ['daysSupply', '1000'],
            'days decimal' => ['daysSupply', '7.5'],
            'days as a list' => ['daysSupply', ['30']],
            'refills negative' => ['refills', '-1'],
            'refills too many' => ['refills', '100'],
            'refills as words' => ['refills', 'two'],
            'refills as a list' => ['refills', ['1']],
        ];
    }

    #[DataProvider('refusedFields')]
    public function testAFieldThatDoesNotFitIsRefusedByName(string $field, mixed $value): void
    {
        $input = FavoriteInput::medication([$field => $value] + $this->form());

        $this->assertSame([$field], $input['problems']);
        // Nothing to send: a refused favorite never reaches the backend half built.
        $this->assertSame([], $input['medication']);
    }

    public function testEveryFieldThatDoesNotFitIsNamed(): void
    {
        $input = FavoriteInput::medication(['ndcNumber' => 'x', 'sig' => '', 'quantity' => 'x'] + $this->form());

        $this->assertEqualsCanonicalizing(['ndcNumber', 'sig', 'quantity'], $input['problems']);
    }

    public function testTheRefusalNeverRepeatsWhatWasSent(): void
    {
        $sent = '<script>alert(1)</script>';
        $input = FavoriteInput::medication(
            ['quantity' => $sent, 'refills' => $sent, 'daysSupply' => $sent] + $this->form()
        );
        $message = FavoriteInput::message($input['problems']);

        $this->assertNotSame('', $message);
        $this->assertStringNotContainsString('script', $message);
        $this->assertStringNotContainsString($sent, json_encode($input, JSON_THROW_ON_ERROR));
    }

    public function testAFavoriteIdIsLettersDigitsAndHyphens(): void
    {
        $this->assertSame('5sv51gs-sd5f65-5sv1', FavoriteInput::id(' 5sv51gs-sd5f65-5sv1 '));
        $this->assertSame('123', FavoriteInput::id('123'));
        $this->assertNull(FavoriteInput::id('-abc'));
    }

    /** @return array<string, array{mixed}> */
    public static function refusedIds(): array
    {
        return [
            'empty' => [''],
            'missing' => [null],
            'a list' => [['abc']],
            'a number, not text' => [123],
            'a path' => ['../../../../etc/cron.d'],
            'an encoded path' => ['..%2f..%2fescaped'],
            'spaces inside' => ['abc def'],
            'a quote' => ["abc' OR '1'='1"],
            'a null byte' => ["abc\0def"],
            'a line break' => ["abc\ndef"],
            'markup' => ['<b>abc</b>'],
            'too long' => [str_repeat('a', 65)],
        ];
    }

    #[DataProvider('refusedIds')]
    public function testAValueThatIsNotAnIdIsRefused(mixed $value): void
    {
        $this->assertNull(FavoriteInput::id($value));
        $this->assertNull(FavoriteInput::pharmacyOrgId($value));
    }

    public function testAPharmacyIdIsTheDirectoryIdAsTheSearchReturnsIt(): void
    {
        $this->assertSame('811873', FavoriteInput::pharmacyOrgId(' 811873 '));
    }
}
