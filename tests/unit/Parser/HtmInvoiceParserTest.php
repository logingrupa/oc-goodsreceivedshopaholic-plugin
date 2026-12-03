<?php

declare(strict_types=1);

use Logingrupa\GoodsReceivedShopaholic\Classes\Dto\ParsedInvoice;
use Logingrupa\GoodsReceivedShopaholic\Classes\Exception\InvalidQuantityException;
use Logingrupa\GoodsReceivedShopaholic\Classes\Exception\MalformedHtmException;
use Logingrupa\GoodsReceivedShopaholic\Classes\Parser\HtmInvoiceParser;

uses(\Logingrupa\GoodsReceivedShopaholic\Tests\GoodsReceivedTestCase::class);

/**
 * Plan 02-05 Task 2: HtmInvoiceParser real-fixture pin tests.
 *
 * Rolls up the QA-01 sub-cases into a single test file (per CONTEXT.md D-31):
 *   - HandlesUnquotedAttributesTest  — `<TR CLASS=R20>` UPPERCASE UNQUOTED parses
 *   - StripsBomBeforeParseTest       — leading UTF-8 BOM does not break loadHTML
 *   - HandlesBothR20AndR21RowsTest   — both row classes are extracted
 *   - HandlesCRLFLineEndingsTest     — CRLF and LF parse identically
 *   - RejectsMalformedHtmTest        — zero-rows / libxml-fatal → MalformedHtmException
 *
 * Plus two non-QA-01 invariants that round out coverage:
 *   - Invalid code guard (8 to 13)    — D-16 lenient: skip + record, never throw
 *   - Decimal qty bubble through      — QuantityNormalizer throws propagate, parser
 *                                       does not catch (T-02-05-05 mitigation proof)
 *
 * Hermetic note (D-32): tests read EXCLUSIVELY from `tests/fixtures/invoices/`.
 */

/**
 * Build a minimal HTML envelope containing the body invoice-number marker
 * (so InvoiceNumberResolver succeeds) plus the supplied data rows. Each
 * row spec is `[class, ean, qty]` with prices held constant — enough to
 * exercise the parser's row-level branches without dragging in fixture I/O.
 *
 * @param  list<array{class: string, ean: string, qty: string}>  $arRowSpecs
 */
function buildSyntheticInvoiceHtml(array $arRowSpecs, string $sInvoiceNumber = 'PRO999999'): string
{
    $sRows = '';

    foreach ($arRowSpecs as $iIndex => $arSpec) {
        $sRowIndex = (string) ($iIndex + 1);
        $sRows .= sprintf(
            '<TR CLASS=%s>'
            ."\n".'<TD CLASS="%sC0"><SPAN></SPAN></TD>'
            ."\n".'<TD CLASS="%sC1">%s</TD>'
            ."\n".'<TD CLASS="%sC2">%s</TD>'
            ."\n".'<TD CLASS="%sC2">Item %s</TD>'
            ."\n".'<TD CLASS="%sC1">PCE</TD>'
            ."\n".'<TD CLASS="%sC1">%s</TD>'
            ."\n".'<TD CLASS="%sC1">1,00</TD>'
            ."\n".'<TD CLASS="%sC1">0,00</TD>'
            ."\n".'<TD CLASS="%sC1">1,00</TD>'
            ."\n".'<TD CLASS="%sC9">%s,00</TD>'
            ."\n".'<TD><SPAN></SPAN></TD>'
            ."\n".'<TD></TD>'
            ."\n".'</TR>'."\n",
            $arSpec['class'],
            $arSpec['class'],
            $arSpec['class'],
            $sRowIndex,
            $arSpec['class'],
            $arSpec['ean'],
            $arSpec['class'],
            $sRowIndex,
            $arSpec['class'],
            $arSpec['class'],
            $arSpec['qty'],
            $arSpec['class'],
            $arSpec['class'],
            $arSpec['class'],
            $arSpec['class'],
            $arSpec['qty'],
        );
    }

    return <<<HTML
<HTML><BODY>
<P>Invoice No: {$sInvoiceNumber}</P>
<TABLE>
{$sRows}
</TABLE>
</BODY></HTML>
HTML;
}

it('HandlesUnquotedAttributesTest — parses real fixture with <TR CLASS=R20> unquoted attributes', function (): void {
    $sFixturePath = __DIR__.'/../../fixtures/invoices/Nr_PRO033328_no_13042026.HTM';
    $sHtml = file_get_contents($sFixturePath);

    expect($sHtml)->not->toBeFalse();

    /** @var string $sHtml */
    $obParsed = (new HtmInvoiceParser())->parse($sHtml, 'Nr_PRO033328_no_13042026.HTM');

    expect($obParsed)->toBeInstanceOf(ParsedInvoice::class);
    expect($obParsed->invoice_number)->toBe('PRO033328');
    // 22 structural data rows (numeric Nr. cell, 10+ TDs); 21 are valid
    // product lines, 1 has an empty EAN cell → invalid_ean. Header and
    // footer/totals rows are never selected.
    expect(count($obParsed->lines))->toBe(21);
    expect(count($obParsed->skipped_rows))->toBe(1);
    expect($obParsed->lines[0]->row_index)->toBe(1);
    expect($obParsed->lines[0]->ean)->toBe('4752307000097');
    expect($obParsed->lines[0]->qty)->toBe(5);
    expect($obParsed->lines[0]->unit)->toBe('PCE');
    expect($obParsed->lines[0]->unit_price)->toBe(3.86);
});

it('StripsBomBeforeParseTest — double-BOM input still parses cleanly', function (): void {
    $sFixturePath = __DIR__.'/../../fixtures/invoices/Nr_PRO033328_no_13042026.HTM';
    $sFixture = file_get_contents($sFixturePath);

    expect($sFixture)->not->toBeFalse();
    /** @var string $sFixture */
    expect(substr($sFixture, 0, 3))->toBe("\xEF\xBB\xBF");

    $sDoubleBom = "\xEF\xBB\xBF".$sFixture;

    $obParsed = (new HtmInvoiceParser())->parse($sDoubleBom, 'Nr_PRO033328_no_13042026.HTM');

    expect($obParsed->invoice_number)->toBe('PRO033328');
    expect(count($obParsed->lines))->toBeGreaterThan(0);
    expect($obParsed->lines[0]->ean)->toBe('4752307000097');
});

it('HandlesBothR20AndR21RowsTest — extracts data from both R20 and R21 row classes', function (): void {
    $sHtml = buildSyntheticInvoiceHtml([
        ['class' => 'R20', 'ean' => '4752307000097', 'qty' => '3'],
        ['class' => 'R21', 'ean' => '4752307000165', 'qty' => '5'],
    ]);

    $obParsed = (new HtmInvoiceParser())->parse($sHtml, 'Nr_PRO999999_no_01012026.HTM');

    expect(count($obParsed->lines))->toBe(2);
    expect($obParsed->lines[0]->ean)->toBe('4752307000097');
    expect($obParsed->lines[0]->qty)->toBe(3);
    expect($obParsed->lines[1]->ean)->toBe('4752307000165');
    expect($obParsed->lines[1]->qty)->toBe(5);
});

it('HandlesBothR20AndR21RowsTest — real fixture with mixed R20/R21 yields combined row count', function (): void {
    $sFixturePath = __DIR__.'/../../fixtures/invoices/Nr_PRO026712_no_28112024.HTM';
    $sHtml = file_get_contents($sFixturePath);

    expect($sHtml)->not->toBeFalse();

    /** @var string $sHtml */
    $obParsed = (new HtmInvoiceParser())->parse($sHtml, 'Nr_PRO026712_no_28112024.HTM');

    // Real fixture mixes 147 R20 + 7 R21 rows; 150 of them are structural
    // data rows (numeric Nr., 10+ TDs). 141 are valid product lines
    // (135 EAN-13 + 6 EAN-8 such as '40092454'), 9 are skipped (empty or
    // non-numeric barcode cells). Sum lines + skipped == 150 — pin invariant.
    expect(count($obParsed->lines) + count($obParsed->skipped_rows))->toBe(150);
    expect(count($obParsed->lines))->toBe(141);
    expect(count($obParsed->skipped_rows))->toBe(9);
    expect($obParsed->invoice_number)->toBe('PRO026712');
});

it('HandlesCRLFLineEndingsTest — CRLF and LF inputs yield identical parse results', function (): void {
    $sFixturePath = __DIR__.'/../../fixtures/invoices/Nr_PRO033328_no_13042026.HTM';
    $sCrlf = file_get_contents($sFixturePath);

    expect($sCrlf)->not->toBeFalse();
    /** @var string $sCrlf */
    expect(str_contains($sCrlf, "\r\n"))->toBeTrue();

    $sLf = str_replace("\r\n", "\n", $sCrlf);

    $obFromCrlf = (new HtmInvoiceParser())->parse($sCrlf, 'Nr_PRO033328_no_13042026.HTM');
    $obFromLf = (new HtmInvoiceParser())->parse($sLf, 'Nr_PRO033328_no_13042026.HTM');

    expect(count($obFromCrlf->lines))->toBe(count($obFromLf->lines));
    expect($obFromCrlf->lines[0]->ean)->toBe($obFromLf->lines[0]->ean);
    expect($obFromCrlf->lines[0]->qty)->toBe($obFromLf->lines[0]->qty);
});

it('RejectsMalformedHtmTest — HTML without any data rows throws MalformedHtmException', function (): void {
    $sHtml = '<HTML><BODY><P>Invoice No: PRO000001</P><P>No data rows here.</P></BODY></HTML>';

    expect(fn () => (new HtmInvoiceParser())->parse($sHtml, 'Nr_PRO000001_no_01012026.HTM'))
        ->toThrow(MalformedHtmException::class);
});

it('skips row with invalid EAN without throwing when other rows parse (D-16 lenient)', function (): void {
    $sHtml = buildSyntheticInvoiceHtml([
        ['class' => 'R20', 'ean' => '123', 'qty' => '5'],
        ['class' => 'R20', 'ean' => '4752307000097', 'qty' => '2'],
    ]);

    $obParsed = (new HtmInvoiceParser())->parse($sHtml, 'Nr_PRO999999_no_01012026.HTM');

    expect(count($obParsed->lines))->toBe(1);
    expect($obParsed->lines[0]->ean)->toBe('4752307000097');
    expect(count($obParsed->skipped_rows))->toBe(1);
    expect($obParsed->skipped_rows[0]['reason'])->toBe('invalid_ean');
    expect($obParsed->skipped_rows[0]['row_index'])->toBe(1);
});

it('accepts 8 to 13 digit codes as-is and skips 7-digit, 14-digit and non-digit codes', function (): void {
    $sHtml = buildSyntheticInvoiceHtml([
        ['class' => 'R20', 'ean' => '40092454', 'qty' => '2'],
        ['class' => 'R20', 'ean' => '012345678905', 'qty' => '3'],
        ['class' => 'R20', 'ean' => '2801223450', 'qty' => '4'],
        ['class' => 'R20', 'ean' => '4009245', 'qty' => '1'],
        ['class' => 'R20', 'ean' => '47523070000971', 'qty' => '1'],
        ['class' => 'R20', 'ean' => 'AB12345678', 'qty' => '1'],
    ]);

    $obParsed = (new HtmInvoiceParser())->parse($sHtml, 'Nr_PRO999999_no_01012026.HTM');

    expect(count($obParsed->lines))->toBe(3);
    expect($obParsed->lines[0]->ean)->toBe('40092454');
    expect($obParsed->lines[0]->qty)->toBe(2);
    // UPC-A keeps its 12 characters; no zero-padding to EAN-13.
    expect($obParsed->lines[1]->ean)->toBe('012345678905');
    expect($obParsed->lines[1]->qty)->toBe(3);
    // Proprietary 10-digit catalog code.
    expect($obParsed->lines[2]->ean)->toBe('2801223450');
    expect($obParsed->lines[2]->qty)->toBe(4);
    expect(array_column($obParsed->skipped_rows, 'reason'))->toBe(['invalid_ean', 'invalid_ean', 'invalid_ean']);
    expect(array_column($obParsed->skipped_rows, 'raw'))->toBe(['4009245', '47523070000971', 'AB12345678']);
});

it('throws missing-EAN-column MalformedHtmException when NO row yields a valid EAN (synthetic)', function (): void {
    $sHtml = buildSyntheticInvoiceHtml([
        ['class' => 'R20', 'ean' => '123', 'qty' => '5'],
    ]);

    try {
        (new HtmInvoiceParser())->parse($sHtml, 'Nr_PRO999999_no_01012026.HTM');
        $this->fail('Expected MalformedHtmException was not thrown.');
    } catch (MalformedHtmException $obException) {
        expect($obException->arContext['reason'])->toBe('no_valid_ean_lines');
        expect($obException->arContext['skipped_row_count'])->toBe(1);
    }
});

it('parses LV "Pavadzīme" template with R22 data rows and Svītrukods EAN column (UAT 2026-08-12)', function (): void {
    // Second distributor template: header row R21, data rows R22, EAN in
    // the "Svītrukods" column at position 2 — same column layout as the EN
    // template. 23 R22 product rows: 22 carry valid EANs, the zPAK shipping
    // row has an empty EAN cell; the R21 header + footer rows skip.
    $sFixturePath = __DIR__.'/../../fixtures/invoices/Nr_PRO034535_no_09072026 (1).HTM';
    $sHtml = file_get_contents($sFixturePath);

    expect($sHtml)->not->toBeFalse();

    /** @var string $sHtml */
    $obParsed = (new HtmInvoiceParser())->parse($sHtml, 'Nr_PRO034535_no_09072026 (1).HTM');

    expect($obParsed->invoice_number)->toBe('PRO034535');
    expect(count($obParsed->lines))->toBe(22);
    expect($obParsed->lines[0]->ean)->toBe('4752307000431');
    expect($obParsed->lines[0]->qty)->toBe(5);
    expect($obParsed->lines[0]->unit_price)->toBe(5.12);
});

it('selects data rows by structure, not CLASS — two-line R23 rows parse alongside R22 (Nr_PRO033436, 2026-09-08)', function (): void {
    // LV template where 10 of the 55 product rows wrap to two lines and
    // are styled R23 instead of R22. A class-keyed selector dropped them
    // silently (45 lines / 123 units imported instead of 55 / 144).
    $sFixturePath = __DIR__.'/../../fixtures/invoices/Nr_PRO033436_no_07082026.HTM';
    $sHtml = file_get_contents($sFixturePath);

    expect($sHtml)->not->toBeFalse();

    /** @var string $sHtml */
    $obParsed = (new HtmInvoiceParser())->parse($sHtml, 'Nr_PRO033436_no_07082026.HTM');

    expect($obParsed->invoice_number)->toBe('PRO033436');
    expect(count($obParsed->lines))->toBe(55);
    expect($obParsed->skipped_rows)->toBe([]);

    $iUnits = 0;
    foreach ($obParsed->lines as $obLine) {
        $iUnits += $obLine->qty;
    }
    expect($iUnits)->toBe(144);

    // Document row 2 is the first R23 row; row_index mirrors the Nr. column.
    expect($obParsed->lines[1]->row_index)->toBe(2);
    expect($obParsed->lines[1]->ean)->toBe('4751039484229');
    expect($obParsed->lines[1]->qty)->toBe(2);
});

it('throws missing-EAN-column MalformedHtmException on real no-EAN distributor template fixture', function (): void {
    // Distributor's alternate print form with no "Bar code" column at all
    // (Nr_PRO034535_no_09072026.HTM). Every data row's position-2 cell is
    // the product name — zero valid EAN lines → whole-file reject with the
    // operator message pointing at naiskonsultants@gmail.com.
    $sFixturePath = __DIR__.'/../../fixtures/invoices/Nr_PRO034535_no_09072026.HTM';
    $sHtml = file_get_contents($sFixturePath);

    expect($sHtml)->not->toBeFalse();

    try {
        /** @var string $sHtml */
        (new HtmInvoiceParser())->parse($sHtml, 'Nr_PRO034535_no_09072026.HTM');
        $this->fail('Expected MalformedHtmException was not thrown.');
    } catch (MalformedHtmException $obException) {
        expect($obException->arContext['reason'])->toBe('no_valid_ean_lines');
        // Harness runs with autoRegister=false, so the plugin lang namespace
        // is not loaded and \Lang::get returns the raw key — assert the key
        // is wired, then pin the operator-facing EN text (with the contact
        // email) straight from the lang file.
        expect($obException->getMessage())->toContain('missing_ean_column');

        $arLangEn = require __DIR__.'/../../../lang/en/lang.php';
        expect($arLangEn['exception']['missing_ean_column'])->toContain('naiskonsultants@gmail.com');
    }
});

it('throws InvalidQuantityException on decimal qty in a row (T-02-05-05 bubble-through)', function (): void {
    $sHtml = buildSyntheticInvoiceHtml([
        ['class' => 'R20', 'ean' => '4752307000097', 'qty' => '5,12'],
    ]);

    expect(fn () => (new HtmInvoiceParser())->parse($sHtml, 'Nr_PRO999999_no_01012026.HTM'))
        ->toThrow(InvalidQuantityException::class);
});

it('throws InvalidQuantityException on decimal qty in a 10-digit code row', function (): void {
    $sHtml = buildSyntheticInvoiceHtml([
        ['class' => 'R20', 'ean' => '2801223450', 'qty' => '1,5'],
    ]);

    expect(fn () => (new HtmInvoiceParser())->parse($sHtml, 'Nr_PRO999999_no_01012026.HTM'))
        ->toThrow(InvalidQuantityException::class);
});
