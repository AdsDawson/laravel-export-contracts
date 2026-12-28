# How to test CSV, TSV, JSON and XML exports

An export can finish successfully after a price calculation changes or an ID loses its leading zeroes. A contract names the fields you care about, how to recognise the same row and which changes you accept. The baseline is a reviewed export produced from a repeatable dataset.

Use one contract for one format. Compare two runs of your own exporter against the same fixture. A passing comparison only covers the checks you chose. It cannot establish that a marketplace will accept a feed or that an approved price is correct.

For a complete first project, [create a price check with three files](https://dawsony.com/open-source/laravel-export-contracts#first-contract). The website also covers [installing the package](https://dawsony.com/open-source/laravel-export-contracts#requirements), [common problems](https://dawsony.com/open-source/laravel-export-contracts#troubleshooting) and [upgrading or removing it](https://dawsony.com/open-source/laravel-export-contracts#maintenance).

[Run the examples](#run-the-examples) · [Choose rules](#choose-rules) · [Read each format](#read-each-format) · [Test a download](#test-a-download) · [Read a report](#read-a-report) · [Update a baseline](#update-a-baseline) · [Limits](#limits-and-data-handling)

## Run the examples

Install with Composer in your application. The core requires PHP 8.2 or later in the PHP 8 series, with BCMath, iconv, PDO SQLite and XML. The Laravel integration adds the auto-discovered console command and HTTP test helpers. [Laravel's support table](https://laravel.com/docs/13.x/releases#support-policy) lists PHP 8.2 as the minimum for Laravel 12 and 8.3 for Laravel 13. PHPUnit assertions also work in Pest.

```sh
composer require --dev dawsonyweb/laravel-export-contracts
```

Check discovery with `php artisan help exports:compare`. If the command is missing, check that development packages are installed with `composer show dawsonyweb/laravel-export-contracts`. For apps that disable discovery, register `DawsonyWeb\ExportContracts\Laravel\ExportContractsServiceProvider::class` in `bootstrap/providers.php` only when the class exists. See the [manual registration example](../README.md#if-package-discovery-is-disabled). This keeps a production deployment using `--no-dev` from referencing a missing package.

There are no migrations or settings to publish. Each export uses a JSON contract or equivalent PHP array. If you use Laravel Boost, run `php artisan boost:install` and choose the package guidelines and skill when offered.

From the Laravel application root, point Artisan at the contract, the approved file and the candidate, in that order.

```sh
demo=vendor/dawsonyweb/laravel-export-contracts/examples/shopping
php artisan exports:compare "$demo/contract.json" "$demo/approved.csv" "$demo/reordered.csv"
php artisan exports:compare "$demo/contract.json" "$demo/approved.csv" "$demo/changed.csv" --json
```

The second command intentionally exits with code 1. Swap the last filename to try the other [fictional shopping feeds](../examples/shopping).

| Candidate | What happened | Result |
| --- | --- | --- |
| `reordered.csv` | Rows `0001` and `0002` swap places | Pass |
| `changed.csv` | Case price for `0001` drops from `21.45` to `0.02` | One `field_changed` |
| `identity.csv` | `0001` becomes `1` | One `row_missing` and one `row_added` |
| `duplicate.csv` | The third record repeats `0001` | Error, exit 2 |

### Standalone PHP

Save this script at your application's root. In a checkout of this package, set `$dir` to `__DIR__.'/examples/shopping'`.

```php
<?php

use DawsonyWeb\ExportContracts\ExportContract;
use DawsonyWeb\ExportContracts\InvalidExport;

require __DIR__.'/vendor/autoload.php';

$dir = __DIR__.'/vendor/dawsonyweb/laravel-export-contracts/examples/shopping';

try {
    $contract = ExportContract::fromFile("$dir/contract.json");
    $report = $contract->compare("$dir/approved.csv", "$dir/changed.csv");
    echo $report->summary(), PHP_EOL;
    exit($report->passed() ? 0 : 1);
} catch (InvalidExport $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(2);
}
```

Use `compareContent($baselinePath, $candidateBytes)` for an export you already hold in memory. Reuse an `ExportContract` for multiple comparisons. Each call creates a separate index and report.

## Choose rules

Start with [the shopping contract](../examples/shopping/contract.json). The same rules work in a JSON file and a PHP array passed to `ExportContract::fromArray()`. The [JSON Schema](contract.schema.json) helps editors flag typos. The PHP validator also checks references, key constraints, path conflicts and decimal precision. Unknown options, explicit null settings and options for the wrong format fail validation.

| Contract option | Meaning |
| --- | --- |
| `version` | Required integer `1`. Track revisions to your actual fixtures in source control. |
| `format` | Required. Choose `csv`, `tsv`, `json` or `xml`. The same reader handles both files. |
| `key` | Required nonempty list of distinct logical field names. Together they identify exactly one record. |
| `fields` | Required map of 1–256 field names to rule objects. Names match `[A-Za-z_][A-Za-z0-9_-]{0,63}`. Each source path can be mapped once. |
| `ordered` | Default `false`. Set `true` to report every matched row whose position changed. An insertion can shift several positions. |
| `maxIssues` | Integer 1–100, default 10. Caps individual details while counting every issue. |

### Match records by identity

Use a string key for codes such as `0001`. Identifiers retain their type and spelling. Each identity field must be required, non-null, non-blank, compared, and typed as `string` or `integer`. A duplicate on either side prevents an unambiguous comparison.

In a stock report, a single SKU may occur in several warehouses. Combine both logical names in the key. For example, this contract accepts a new count date so long as the date is valid. It still reports quantity changes.

```php
use DawsonyWeb\ExportContracts\ExportContract;

$stock = ExportContract::fromArray([
    'version' => 1,
    'format' => 'tsv',
    'key' => ['warehouse', 'sku'],
    'fields' => [
        'warehouse' => ['path' => 'Site'],
        'sku' => ['path' => 'Item code'],
        'quantity' => ['path' => 'On hand', 'type' => 'integer', 'allowBlank' => false],
        'counted' => [
            'path' => 'Count date', 'type' => 'date',
            'allowBlank' => false, 'compare' => false,
        ],
    ],
]);
```

### Require, validate or ignore a field

Fields default to type `string` and a `path` equal to the logical name. Use a different `path` for a source column, element or nested property.

| Field option | Default | Effect |
| --- | --- | --- |
| `required` | `true` | A missing path or column is invalid. Set to `false` to accept absence. |
| `nullable` | `false` | Set to `true` to accept explicit null. |
| `allowBlank` | `true` only for non-key strings without `oneOf` | Accept the empty string. The default is `false` for all other rules. Keys can never be blank. Whitespace remains part of a string. |
| `compare` | `true` | Set to `false` to validate each file independently and allow changes between valid states. |
| `oneOf` | Unset | For `string` or `currency`, restrict values to a nonempty list of distinct, case-sensitive strings. |

Missing, null and blank values use their own flags before type or `oneOf` checks. Even if you allow all three, switching from one state to another produces a difference when `compare` is on.

To ignore availability completely, leave it out of `fields`. To check only permitted statuses, use `{"oneOf":["in_stock","out_of_stock"],"allowBlank":false,"compare":false}`. Omit `compare` if a valid status change should also fail the comparison.

### Compare prices and other typed values

| Type | Accepted nonempty values |
| --- | --- |
| `string` | Text, compared exactly including case and whitespace. JSON numbers and booleans cannot substitute for strings. |
| `integer` | Digits with an optional leading minus sign. `001` and `1` remain different strings. |
| `decimal` | Digits with an optional leading minus sign and exactly `scale` fractional digits, at most 256 bytes. A leading plus, exponent or thousands separator is invalid. |
| `currency` | Three uppercase ASCII letters. Restrict accepted codes with `oneOf` if needed. |
| `date` | A valid calendar date in `YYYY-MM-DD` form. |
| `boolean` | JSON booleans or the exact lowercase text `true` and `false`. |

For a decimal, supply integer `scale` from 0 to 18. At scale 0, omit the decimal point. The optional `tolerance` is a nonnegative decimal **string** with at most that many fractional digits. It defaults to `"0"`. BCMath compares the absolute difference with the inclusive limit. For example, `{"type":"decimal","scale":2,"tolerance":"0.01","allowBlank":false}` accepts `21.46` against `21.45`. It rejects `21.47` as a difference and `21.5` as invalid precision.

Keep separate rules for unit price, case price and currency. No currency conversion or price-unit inference occurs.

## Read each format

### CSV and TSV headers, delimiters and nulls

The first record must contain unique, nonempty column names. Map fields by their exact headings, including spaces and case. Without `headers`, columns may move and unmapped columns may come and go. Set `headers` to the complete ordered list to catch renamed, added, removed or reordered headings, even for fields whose values you ignore. The shopping example fixes the position of `updated_at` but ignores timestamp changes.

- `delimiter` defaults to comma for CSV and tab for TSV. Choose one printable ASCII character other than double quote, or a tab.
- `encoding` defaults to `UTF-8`, with an optional BOM. Also supported are `Windows-1252` and `ISO-8859-1`. A UTF-8 BOM conflicts with either legacy encoding.
- `nullMarker` is an optional nonempty string matched after decoding the cell. In a JSON contract, `"nullMarker": "\\N"` makes a literal `\N` null, including when quoted. Empty cells and `""` remain blank.

Use double quotes around cells containing separators or newlines and double embedded quotes. CR, LF and CRLF end records outside quotes. Every record must match the header width. Delimiters, quoting style and line endings are interpreted during parsing. To enforce byte-for-byte formatting, test the raw output separately.

Try the [inventory report](../examples/inventory). The first row's note moves from null to blank, even though both values are allowed.

### JSON arrays and nested paths

Set `items` to the array of objects, such as `data.products`. Omit it or use `""` for a root array. Relative field paths select scalar values, including null. Use `prices.0.amount` for the first array element. Paths use literal dot separators, without wildcards or escaping for dots in key names. Missing arrays, duplicate keys and mapped objects or arrays are errors.

JSON numbers retain decimal digits without a float conversion. A number changing to a quoted string can be a difference even if both values satisfy the same rule. Keep padded IDs quoted and choose `string`. In the [catalogue example](../examples/catalog), the optional `listing.subtitle` goes from null to absent, producing `field_removed`.

### XML namespaces and attributes

Give `items` the full element path including the root. Bind your own prefix to the namespace URI, including for elements using a default namespace. In the [XML example](../examples/xml), the file uses `shop:price` and the rule uses `p:price`. They resolve to the same URI.

```json
{
  "version": 1,
  "format": "xml",
  "items": "feed.product",
  "namespaces": {"p": "urn:example:products"},
  "key": ["sku"],
  "fields": {
    "sku": {"path": "@sku"},
    "price": {"path": "p:price", "type": "decimal", "scale": 2},
    "currency": {"path": "p:price.@currency", "type": "currency"}
  }
}
```

Use `@` only on a final attribute step. A selected element must be a single leaf. Repeated values or child elements inside a mapped scalar are errors. An empty element gives a blank string. A mapped element with `xsi:nil="true"` or `xsi:nil="1"` in the XML Schema instance namespace must contain no text and gives null. An existing parent with no matching children gives zero records. A missing parent is an error.

## Test a download

In a Laravel feature test, seed your usual fictional data, call your export route and check the HTTP response. Replace the route and file paths below with your application's. Pest uses the same PHPUnit assertion helpers.

```php
use DawsonyWeb\ExportContracts\ExportAssert;
use DawsonyWeb\ExportContracts\ExportContract;

it('exports the approved product feed', function () {
    $dir = base_path('tests/Fixtures/feed');
    $response = $this->get('/exports/products')->assertOk()->assertDownload('products.csv');

    ExportAssert::matchesResponse(
        ExportContract::fromFile("$dir/contract.json"),
        "$dir/approved.csv",
        $response,
    );
});
```

In PHPUnit, use the same calls inside a test method. For example, this method compares a file your test setup has already generated. Import the same two classes as above.

```php
public function test_inventory_export(): void
{
    $dir = base_path('tests/Fixtures/inventory');
    ExportAssert::matches(
        ExportContract::fromFile("$dir/contract.json"),
        "$dir/approved.tsv",
        storage_path('app/inventory.tsv'),
    );
}
```

For a small in-memory string use `ExportAssert::matchesContent($contract, $baselinePath, $bytes)`. A difference fails the assertion with a summary. Invalid input raises `InvalidExport`.

`matchesResponse` requires an HTTP 200 Laravel `TestResponse`. It reads a binary download from its file path. Laravel buffers the body for `streamDownload()` using `streamedContent()`. For large streams, send the export to a temporary file in your test setup and compare paths instead. The [feature tests](../tests/Feature/ExportDownloadTest.php) exercise real generated files and streamed responses.

## Read a report

| Artisan exit | JSON `status` | Meaning |
| --- | --- | --- |
| 0 | `pass` | All configured checks passed. |
| 1 | `diff` | Comparison completed and found issues. Review the candidate. |
| 2 | `error` | Comparison could not finish. Check the contract, input files, identity and temporary storage. |

Use `--json` to parse results in CI. Save the original exit code so a failed comparison still fails the job.

```sh
code=0
php artisan exports:compare tests/Fixtures/feed/contract.json \
    tests/Fixtures/feed/approved.csv storage/app/products.csv \
    --json > export-report.json || code=$?
cat export-report.json
exit "$code"
```

In PHP, use `$report->passed()`, `$report->summary()`, `$report->toArray()` or `json_encode($report, JSON_THROW_ON_ERROR)`. The shopping price change returns this JSON.

```json
{
  "version": 1,
  "status": "diff",
  "counts": {"field_changed": 1},
  "issues": [
    {
      "kind": "field_changed",
      "baseline": 1,
      "actual": 1,
      "field": "case_price",
      "before": "string",
      "after": "string"
    }
  ],
  "omitted": 0
}
```

Positions count data records from 1, excluding headers. A quoted multiline record counts once. `before` and `after` describe the parsed states `absent`, `null`, `blank`, `string`, `number` or `boolean`. They reveal no cell values. A CSV decimal remains a string in this report. `counts` includes every issue by kind, and `omitted` counts details beyond `maxIssues`. One record can have multiple issues.

| Issue kind | Meaning |
| --- | --- |
| `headers_changed` | Actual column list differs from the exact configured headers. |
| `column_missing` | A required mapped column is missing. Losing a key column prevents row matching. |
| `row_added`, `row_missing`, `row_moved` | Identity appears on only one side, or its position changed with `ordered` enabled. |
| `field_missing`, `field_invalid` | Required path absent or value fails a rule. Added rows are validated too. |
| `field_added`, `field_removed` | An optional field appears or disappears on a matched row. |
| `field_changed` | A compared field changed value or state beyond the rule's allowance. |

A malformed file, invalid baseline, duplicate identity or invalid row key raises `InvalidExport` in PHP. Artisan returns an error object such as `{"version":1,"status":"error","error":"Duplicate identity in actual record 3."}`. Branch on the status and issue kinds. Human messages may change.

## Troubleshoot an unexpected result

- **Missing and added rows together.** Compare the identity columns in both files. A spreadsheet can strip leading zeroes from SKU text. For repeated SKUs across sites, include the warehouse in the key.
- **Several moved rows.** One insertion can shift every row after it. Keep `ordered` off when the supplier accepts any row order.
- **Valid candidate but exit code 2.** Check the baseline and contract as well. You can run the comparison with the baseline as both arguments to check it independently. Check the temporary directory for available space and confirm both files are readable.
- **A download test runs out of memory.** Write the export to a temporary file and call `ExportAssert::matches()` with its path. A streamed test response still buffers the body.

## Update a baseline

Review changes locally. If the output is intentional, update the field rules first where needed. Run approval only in a dedicated local CLI script, outside the test suite. This call **replaces the destination file** and takes the candidate first.

```php
$contract->approveLocally($candidatePath, $baselinePath);
```

Approval can create the first baseline. It stages a copy beside the destination, validates it against itself, then renames it into place. It requires an existing destination directory and rejects a symlink destination. Leave `CI` unset. Check the resulting version-control diff for unintended data or changes before committing the baseline and contract together. Ordinary comparisons and assertions leave both input files alone.

## Limits and data handling

Use trusted local files and synthetic fixtures. Keep source data, contracts and temporary storage private. Reports omit identities and raw values, but logical field names and record positions are visible. A redacted report does not protect application logs, debug traces or files uploaded as CI artifacts.

File comparisons parse in chunks. A temporary SQLite index stores the baseline's selected cells and identities, plus identities of added rows. It uses a separate database from your app. Budget temporary disk space for the index, which can exceed the original file size. `compareContent()` additionally writes the supplied bytes to a temporary file during comparison.

| Input | Practical limits |
| --- | --- |
| Contract file | 256 KiB, UTF-8, optional BOM, JSON decoder depth 16. Duplicate keys are rejected. |
| CSV and TSV | 1 MiB per source record including multiline content, 1,024 columns. |
| JSON | UTF-8 with optional BOM, 64 nesting levels, 4 MiB per item, 1 MiB per quoted token, 1,024 bytes per other literal or decoded key. Open objects can hold up to 16,384 keys totalling 1 MiB. |
| XML | UTF-8 with optional BOM, 64 levels, 1 MiB of mapped content per item, 1 MiB pending parser data at chunk boundaries, 1,024 attributes per element, 1,024 bytes per expanded element name. Keep the XML declaration within 1 KiB. |

XML is parsed from bytes. The reader refuses external entities and rejects the literal `<!DOCTYPE` sequence, including inside comments and CDATA. Use simple element and attribute paths. XPath expressions and names containing literal dots are unsupported.
