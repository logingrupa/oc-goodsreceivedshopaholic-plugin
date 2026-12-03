# Quick 261203-orf: orphan offers stop blocking matches, proprietary numeric codes accepted

Lane R (version bump under `updates/**`, production deploy to .lv/.lt/.no).
Revision 3: council round 1 and round 2 findings folded in (round 2: Neon BLOCK on ship procedure, Fable
APPROVE with Lows, Codex did not vote: proxy unreachable from IMPORTA-PC).

## Symptom

Invoice PRO036037 (.no), row 12 `833379001190` "ProLinc Dry Heel" shows `ambiguous - pick an offer before apply`.
Owner reads it as "the parser rejects codes that are not EAN-13/EAN-8".

## Root cause (verified read-only: .no production tinker, and the local DB holds the same two rows)

`833379001190` is 12 digits and parses fine (UPC-A shape, accepted since 1.0.7). Two offers carry it:

| offer | product_id | active (.no) | qty (.no) |
|---|---|---|---|
| 623 | 278 (live) | 0 | 0 |
| 2480 | NULL (orphan) | 0 | 0 |

`OfferCodeMatcher` queries `Offer::whereIn('code', ...)` with no product check, so the orphan counts as a
candidate. `DuplicateCodeResolver` needs exactly one active offer; both are inactive, so the line becomes
`ambiguous`. An offer with no product, or with a soft-deleted product, is not sellable and must never receive
stock. On .no 1575 live offers are orphans, so this recurs.

Second, owner-reported: some items use proprietary codes. .no catalog has live 10-digit codes on an active
product (offers 120/121 `2801223450`, `2801220561`, product 122). Numeric code lengths in the .no catalog are
8, 10, 12 and 13 only. The 1.0.7 rule (`8|12|13`) skips 10-digit invoice rows as `invalid_ean`.

## Changes

1. `classes/match/OfferCodeMatcher.php`: `Offer::whereIn('code', $arEans)->whereHas('product')->get([...])`.
   `Offer.product` is belongsTo, Product uses SoftDelete, so `whereHas` adds one EXISTS with
   `deleted_at IS NULL`: orphan, dangling and soft-deleted-product offers drop out. Still one query.
2. `classes/match/VariationMatcher.php`: same `->whereHas('product')` on the variation lookup.
3. `classes/apply/LineResolutionService.php` `loadCandidateRows()`: `leftJoin` -> `join` on products, keep
   `whereNull('gr_product.deleted_at')`. Candidate list = same live set the matchers use.
4. Code shape: one shared constant replaces the two private copies. `ParsedLine::CODE_PATTERN = '/^\d{8,13}\z/'`
   (`\z` so a trailing newline never passes on direct matcher calls)
   (digits only; 8 = shortest code in the catalog, 13 = `invoice_lines.ean` column width and the model's
   `max:13` rule, so no migration). Parser and `EanMatcherService` reference it. Non-digit codes and empty cells
   (shipping rows) still skip as `invalid_ean`. `expected_format` context becomes `8 to 13 digits`.
   Note: newly accepted 9-11 digit rows now reach `QuantityNormalizer`, which fails the whole file on a decimal,
   zero or negative qty, same as every other accepted row today.
5. Lang, all four of `lang/{en,lv,ru,nb-no}/lang.php`:
   - `exception.invalid_ean`: "Item code must be 8 to 13 digits." (+ LV/RU/NB).
   - `validation.ean_invalid_length`: unused anywhere in code (grep), remove from all four files.
6. `tests/unit/Lang/LangCompletenessTest.php`: still loads `lang/no` (moved to `lang/nb-no` in 1.0.9), so the
   suite is red today. Switch `no` -> `nb-no` at lines 146, 165 (both arguments), 180, 207, 214, 229, both the
   loadLocale argument and the assertion labels.
7. Comment and doc sweep, found by grepping `EAN-13`, `UPC-A`, `12 or 13`, `13-digit`, `lang/no` and the old
   query strings, not by one phrase: docblocks and the inline comment in `HtmInvoiceParser.php` (47, 71, 116),
   `EanMatcherService.php` (30-31, 49, 90), `ParsedLine.php` (12-19), `OfferCodeMatcher.php` (19),
   `VariationMatcher.php` (22), `LineResolutionService.php` (the `loadCandidateRows` docblock: live offers =
   inner join), test docblocks `OfferCodeMatcherTest.php:21` and `VariationMatcherTest.php:26`,
   `models/settings/fields.yaml:4` (`lang/{en,lv,nb-no,ru}`),
   `README.md:119` ("8 to 13 digits"). `ParsedLine` docblock reworded: it holds the shared code-shape constant,
   still no validation logic.
8. Tests (seed helpers `ocm_seedOffer`, `vm_seedOfferWithVariation`, `seedApplyOffer` widen `$iProductId` to
   `?int` so orphans can be seeded):
   - OfferCodeMatcherTest: live inactive offer + orphan inactive offer with the same code -> `offer_code` to the
     live one; offers whose product is soft-deleted or whose `product_id` points at no row are not matched.
   - VariationMatcherTest: orphan, dangling and soft-deleted-product offers with the variation are ignored.
   - LineResolutionServiceTest: orphan, dangling and soft-deleted-product offers are not candidates.
   - EanMatcherServiceTest: `"40092454\n"` throws InvalidEanException before any query (`\z` guard).
   - Stale test docblocks and messages fixed while editing: `HtmInvoiceParserTest.php:23`,
     `OfferCodeMatcherTest.php:21`, `VariationMatcherTest.php:26-27`, `LangCompletenessTest.php:194` (`NO` label).
   - HtmInvoiceParserTest: REWRITE the "skips a 10-digit code" test: 10-digit row accepted, 7-digit, 14-digit and
     non-digit rows skipped; new test: 10-digit row with decimal qty throws InvalidQuantityException.
   - EanMatcherServiceTest: REWRITE the "throws for a 10-digit code" test: 10-digit code matches an offer;
     7-digit and 14-digit codes throw before any query with `expected_format` `8 to 13 digits`.
9. `updates/version.yaml` 1.0.10 entry.

## Not changed

- `DuplicateCodeResolver` rule (one active wins, else ambiguous): two live offers on live products with the same
  code still need an operator pick.
- `ProductCodeSingleOfferMatcher` starts from `Product` (SoftDelete scope), never sees orphans.
- Other offer queries are not code lookups and stay as they are: `Invoices::reverseAppliedStockWrites` and
  apply-side writes go by id (they must reverse or write exactly what was matched); `InitialResetService` and the
  `Invoices` initial-reset confirm counts deliberately cover every offer/product; `ActiveFlagService::
  reconcileAllDetailed()` (CLI recompute) still toggles `active` on orphan offers, harmless since an orphan is
  never shown and `product_id > 0` guards product writes. Out of scope for this fix.
- Already persisted invoice lines are not re-matched. PRO036037 row 12 on .no: after deploy the pick list shows
  only offer 623; operator picks it (or deletes and re-uploads the invoice). A persisted `ambiguous` line whose
  candidates were all orphans shows an empty pick list after deploy: delete and re-upload that invoice.

## Verification

- `php artisan plugin:test Logingrupa.GoodsReceivedShopaholic` from `C:\laragon\www\nc` (full suite green).
- PHPStan level 10, Pint (judge on LF copies, CRLF noise), PHPMD over the Makefile path list
  (`classes,console,controllers,models,Plugin.php`).
- `ean_invalid_length` repo grep returns zero hits outside `lang/` before removal.
- Local read-only tinker: `EanMatcherService::matchLines` on a synthetic `833379001190` line -> `offer_code`,
  offer 623 (local DB holds offers 623 and 2480 with the same shape as .no).
- After deploy, read-only on .no: `LineResolutionService::candidatesFor` for PRO036037 row 12 lists only offer 623.

## Ship: the /nc-ship skill procedure as written, no shortcuts

1. Pre-flight: `git status` in plugin and root; Windows junction scan of `plugins/` and `themes/logingrupa-*`;
   `composer install --dry-run --no-interaction` in root must report nothing to do (dirty lagging repos are
   reconciled with `git stash push -u`, never `COMPOSER_DISCARD_CHANGES=stash`); plugin suite green.
2. Plugin repo: commit (version.yaml 1.0.10), `git push origin master`, capture PLUGIN_HASH.
3. Root, fail-closed: `composer update logingrupa/oc-goodsreceivedshopaholic-plugin --no-interaction`, abort on
   non-zero `$LASTEXITCODE`; `git diff composer.lock` shows only this package; dry-run parity again; every locked
   `plugins/logingrupa/*` package still has `Plugin.php`; `https://nc.test` smoke (`/lv`, a category, a product,
   `/en/checkout`) all 200; `Logingrupa.GoogleAnalytics` + `Logingrupa.Metapixel` still registered; root
   `version.yaml` entry (plugin and root descriptions quoted, they contain `: `); commit `composer.lock` +
   `version.yaml`; push; capture ROOT_HASH with `git rev-parse HEAD`.
4. Forge deploys .lv/.lt/.no; deployed root hash = ROOT_HASH and plugin 1.0.10 on all three, OPcache reload per
   the skill, Forge polled in the background (never sleep-then-check); then the read-only .no candidate check
   above; end with the skill's site/hash/version report table.

## Rollback

1. Plugin repo: `git revert <commit>`, `git push origin master` (first, so root does not pull the bad HEAD).
2. Root: the same fail-closed step 3 above with the reverted HEAD, then the same step 4 hash checks.
No schema change and no data written by this change.
