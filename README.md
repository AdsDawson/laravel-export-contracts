# Laravel Export Contracts

Catch regressions in **CSV, TSV, XML and JSON exports** before a shopping feed, inventory report or ERP file leaves your application. Compare the generated file or Laravel response with a reviewed baseline. Choose the row identity, the fields that matter and the changes you allow.

A download can return HTTP 200 after a case price drops from £21.45 to £0.02. This package identifies the changed field and record positions without printing the product, price or ID in CI.

[Documentation](https://dawsony.com/open-source/laravel-export-contracts) · [Write your first contract](https://dawsony.com/open-source/laravel-export-contracts#first-contract) · [Compare a download](https://dawsony.com/open-source/laravel-export-contracts#download) · [Troubleshooting](https://dawsony.com/open-source/laravel-export-contracts#troubleshooting)

## Try it in 30 seconds

Run these commands in a Laravel 12 or 13 application. The package includes a fictional two-product feed.

```sh
composer require --dev dawsonyweb/laravel-export-contracts
demo=vendor/dawsonyweb/laravel-export-contracts/examples/shopping
php artisan exports:compare "$demo/contract.json" "$demo/approved.csv" "$demo/reordered.csv"
php artisan exports:compare "$demo/contract.json" "$demo/approved.csv" "$demo/changed.csv"
```

The first comparison passes. The second intentionally exits with code 1.

```text
Export differs (1 issue)
  field_changed field=case_price baseline=1 actual=1
```

Try `identity.csv` to change `0001` to `1`. You get one missing and one added row. Try `duplicate.csv` to see the command reject an ambiguous ID.

## Write an export contract

Keep the rules for each export in a JSON contract or PHP array. There is no application configuration to publish. [Build a price check from scratch](https://dawsony.com/open-source/laravel-export-contracts#first-contract) or start with the [field rules](https://dawsony.com/open-source/laravel-export-contracts#rules).

Check a JSON contract and a small approved export into your test fixtures. Generate a fresh candidate from the same fictional data. A minimal CSV contract looks like this.

```json
{
  "version": 1,
  "format": "csv",
  "key": ["sku"],
  "fields": {
    "sku": {},
    "case_price": {"type": "decimal", "scale": 2},
    "currency": {"type": "currency", "oneOf": ["GBP"]}
  }
}
```

IDs are compared as strings by default. Row order is ignored unless `ordered` is true. Decimal rules use exact arithmetic and default to zero tolerance. Only mapped fields participate. Add `headers` to pin all column names and their order. Use `compare: false` to check a field's validity while permitting its value to change.

| Example | What to try |
| --- | --- |
| [Shopping CSV](examples/shopping) | Catch price changes, duplicate IDs and lost leading zeroes. Ignore changing timestamps. |
| [Inventory TSV](examples/inventory) | Match warehouse and item together. Keep null distinct from a blank cell. |
| [Nested JSON](examples/catalog) | Allow a penny of price variation. Detect an optional field disappearing. |
| [Namespaced XML](examples/xml) | Read attributes and compare currency across different namespace prefixes. |

## Test an actual Laravel download

In PHPUnit or Pest, call your route and pass its `TestResponse` to the assertion. Adjust the fixture and route names for your application.

```php
use DawsonyWeb\ExportContracts\ExportAssert;
use DawsonyWeb\ExportContracts\ExportContract;

$dir = base_path('tests/Fixtures/feed');
$contract = ExportContract::fromFile("$dir/contract.json");
$response = $this->get('/exports/products')->assertOk()->assertDownload('products.csv');

ExportAssert::matchesResponse($contract, "$dir/approved.csv", $response);
```

For large exports, use `ExportAssert::matches($contract, $baselinePath, $actualPath)`. Laravel buffers streamed test responses. The file comparison reads in chunks and uses a temporary SQLite index. [See memory, disk and parser limits](docs/guide.md#limits-and-data-handling).

## Get a JSON diff in CI

```sh
php artisan exports:compare "$demo/contract.json" "$demo/approved.csv" "$demo/changed.csv" --json
```

```json
{"version":1,"status":"diff","counts":{"field_changed":1},"issues":[{"kind":"field_changed","baseline":1,"actual":1,"field":"case_price","before":"string","after":"string"}],"omitted":0}
```

Exit **0** means the contract passed. **1** means review the differences. **2** means comparison failed, for example because of malformed input or duplicate identity. The report includes up to 10 individual issues by default and counts the rest. [Keep the exit code when saving a report](https://dawsony.com/open-source/laravel-export-contracts#ci).

## Use standalone PHP

```php
use DawsonyWeb\ExportContracts\ExportContract;

$report = ExportContract::fromFile('contract.json')->compare('approved.csv', 'actual.csv');
echo $report->summary(), PHP_EOL;
```

Invalid inputs raise `DawsonyWeb\ExportContracts\InvalidExport`. Ordinary comparisons never update the baseline. [Approve a reviewed change locally](docs/guide.md#update-a-baseline) and inspect the version-control diff.

## Requirements and integrations

- The standalone library uses PHP 8.2+ within PHP 8, BCMath, iconv, PDO SQLite and XML. It has no runtime Composer dependencies beyond PHP and extensions.
- Laravel 12 on PHP 8.2–8.5 and Laravel 13 on PHP 8.3–8.6 follow [Laravel's PHP support matrix](https://laravel.com/php/docs/13.x/releases#support-policy). Composer package discovery registers `exports:compare` in console applications.
- Use PHPUnit 11.5, 12 or 13, or Pest with a compatible PHPUnit version, for assertions.
- Using [Laravel Boost](https://laravel.com/php/docs/boost)? Run `php artisan boost:install` and select this package's [guidelines](resources/boost/guidelines/core.blade.php) and [skill](resources/boost/skills/laravel-export-contracts/SKILL.md) when offered. [Contract schema](docs/contract.schema.json) · [Report schema](docs/report.schema.json).

### If package discovery is disabled

Import `DawsonyWeb\ExportContracts\Laravel\ExportContractsServiceProvider` in `bootstrap/providers.php`. Add this entry to the existing provider array, keeping your other providers. The `class_exists()` check lets the application boot after `composer install --no-dev` skips this development package.

```php
...(class_exists(ExportContractsServiceProvider::class)
    ? [ExportContractsServiceProvider::class]
    : []),
```

Check the command with `php artisan help exports:compare` in your development environment. Leave the providers file alone when discovery is enabled.

## When to use this package

Keep your current generator, such as [Laravel Excel](https://docs.laravel-excel.com/3.1/exports/testing.html) or [laravel-export](https://github.com/philiprehberger/laravel-export). Use [daff](https://github.com/paulfitz/daff) for general table diffs and [Laravel API Contracts](https://packagist.org/packages/ssdev/laravel-api-contracts) for API snapshots. Export Contracts combines business rules, keyed file comparisons and Laravel download assertions. A match only covers the configured rules and approved data. It cannot certify Merchant Center acceptance or the correctness of the baseline.

[Website guide](https://dawsony.com/open-source/laravel-export-contracts) · [Reference for this version](docs/guide.md) · [Update or remove](https://dawsony.com/open-source/laravel-export-contracts#maintenance) · [Contributing](CONTRIBUTING.md) · [Security](SECURITY.md) · [Changelog](CHANGELOG.md) · [MIT licence](LICENSE)
