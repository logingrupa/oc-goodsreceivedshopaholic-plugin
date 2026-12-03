<?php

declare(strict_types=1);

namespace Logingrupa\GoodsReceivedShopaholic\Classes\Dto;

/**
 * Per-row data carrier produced by HtmInvoiceParser (Phase 2 plan 02-05) and
 * consumed by EanMatcherService (Phase 2 plan 02-06). Wraps a single data row
 * extracted from the distributor `.HTM` invoice (`<TR CLASS=R20|R21>`).
 *
 * Pure value type. No DOM, no DB, no validation logic — D-23 keeps validators
 * in dedicated normalizer classes (QuantityNormalizer / PriceNormalizer in
 * plan 02-03). It only holds CODE_PATTERN, the item-code shape shared by the
 * parser and EanMatcherService. EAN is preserved as STRING so leading zeros
 * survive (D-27).
 *
 * Field names `ean` and `qty` are canonical domain terms from the distributor
 * invoice schema (PROJECT.md / captures) — `ean` is the printed item code
 * (GS1 barcodes plus numeric proprietary codes, 8 to 13 digits, stored
 * exactly as printed); qty matches Shopaholic `offers.quantity` semantics.
 * Renaming is rejected: `ean` → `code` would collide with `offers.code` (the
 * product SKU), and `qty` → `quantity` is verbose without disambiguation gain.
 *
 * Note: PHPMD ShortVariable (min 4) and ExcessiveParameterList (max 8) thresholds
 * are tuned in phpmd.xml to accommodate this DTO — see `goodsreceivedshopaholic`
 * project notes (Phase 2 plan 02-07 QA gate).
 *
 * @property-read int $row_index
 * @property-read string $ean
 * @property-read string $product_name_raw
 * @property-read string $unit
 * @property-read int $qty
 * @property-read float|null $unit_price
 * @property-read float|null $discount
 * @property-read float|null $line_price
 * @property-read float|null $total
 */
final readonly class ParsedLine
{
    /**
     * Item code shape, compared as an exact string against `offers.code`.
     * 8 is the shortest catalog code; 13 is the `invoice_lines.ean` column width.
     */
    public const string CODE_PATTERN = '/^\d{8,13}\z/';

    public function __construct(
        public int $row_index,
        public string $ean,
        public string $product_name_raw,
        public string $unit,
        public int $qty,
        public ?float $unit_price,
        public ?float $discount,
        public ?float $line_price,
        public ?float $total,
    ) {
    }
}
