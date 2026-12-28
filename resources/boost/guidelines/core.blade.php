## Laravel Export Contracts

Use `DawsonyWeb\ExportContracts\ExportContract` to check a real CSV, TSV, XML or JSON export against a reviewed local fixture. Keep IDs as strings. Map only fields that matter, set decimal scale explicitly and choose tolerances with the maintainer. Run `php artisan exports:compare contract.json approved.csv actual.csv --json` for a redacted comparison. Exit 0 means pass, 1 means drift, 2 means invalid input or comparison error.

@verbatim
<code-snippet name="Assert a rendered download" lang="php">
use DawsonyWeb\ExportContracts\{ExportAssert, ExportContract};

$dir = base_path('tests/Fixtures/feed');
ExportAssert::matchesResponse(
    ExportContract::fromFile("$dir/contract.json"),
    "$dir/approved.csv",
    $this->get('/feed')->assertOk()->assertDownload('feed.csv'),
);
</code-snippet>
@endverbatim

Read the `laravel-export-contracts` skill when adding rules or interpreting results. Never replace a baseline or relax a rule just to clear a failure.
