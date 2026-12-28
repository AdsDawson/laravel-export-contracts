---
name: laravel-export-contracts
description: Use when testing a generated CSV, TSV, XML or JSON export, configuring identity or typed fields, or diagnosing a failed exports:compare run in a Laravel or PHP application.
---

# Test a generated export

1. Locate the existing contract, approved fixture, and generator or HTTP endpoint. Use synthetic examples in source control. Keep sensitive records and private paths out of logs.
2. Check the installed package under `vendor/dawsonyweb/laravel-export-contracts`. Read `docs/contract.schema.json`, `docs/guide.md` and the relevant `examples/` folder before adding rules.
3. Define version 1, format, key and fields. Keys reference logical field names. Use multiple entries for composite identity. Default strings preserve leading zeroes. Map each source column or relative path with `path`. Pin exact delimited column order with `headers` when required. JSON uses a dot path to the item array. XML uses a root-inclusive path and namespace aliases.
4. Check the intended semantics. Decimal scale is exact and tolerance is a nonnegative string. Currency checks three uppercase letters and can restrict codes with `oneOf`. Use `required`, `nullable` and `allowBlank` separately. Omit untracked fields. Set `compare: false` to keep validation while allowing value changes. Set `ordered: true` only when row position matters.
5. Exercise the real generator. For Pest or PHPUnit use `DawsonyWeb\ExportContracts\ExportAssert::matches($contract, $approvedPath, $actualPath)` or `matchesResponse($contract, $approvedPath, $response)` on a successful Laravel TestResponse. Use file paths for large exports because Laravel buffers streamed test responses.
6. Run the relevant test plus `php artisan exports:compare contract.json approved.csv actual.csv --json`. Interpret 0 as matching, 1 as differences and 2 as invalid input or execution failure. Inspect counts and one-based record positions. The issues array may be truncated. Duplicate keys or malformed exports need correction before comparing again.
7. Explain the drift without pasting raw records. Do not approve a baseline, change tolerance or disable comparison without an explicit decision. Keep approval out of CI.

A matching export demonstrates agreement with the selected rules. It does not validate a third-party platform's acceptance criteria.
