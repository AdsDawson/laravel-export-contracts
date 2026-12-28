<?php

declare(strict_types=1);

namespace DawsonyWeb\ExportContracts\Tests;

use DawsonyWeb\ExportContracts\ExportAssert;
use DawsonyWeb\ExportContracts\ExportContract;
use DawsonyWeb\ExportContracts\InvalidExport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;

final class ComparisonTest extends TestCase
{
    private const EXAMPLES = __DIR__.'/../examples/';

    private array $paths = [];

    private function file(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'export-test-');
        $this->paths[] = $path;
        file_put_contents($path, $bytes);

        return $path;
    }

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function contract(array $fields = [], array $options = []): ExportContract
    {
        return ExportContract::fromArray($options + [
            'version' => 1,
            'format' => 'csv',
            'key' => ['id'],
            'fields' => $fields + ['id' => []],
        ]);
    }

    public function test_shopping_example_matches_by_id_and_reports_only_positions_and_states(): void
    {
        $dir = self::EXAMPLES.'shopping/';
        $contract = ExportContract::fromFile($dir.'contract.json');
        $baseline = $dir.'approved.csv';

        $report = $contract->compare($baseline, $dir.'changed.csv');
        self::assertFalse($report->passed());
        self::assertSame([
            'version' => 1, 'status' => 'diff', 'counts' => ['field_changed' => 1],
            'issues' => [[
                'kind' => 'field_changed', 'baseline' => 1, 'actual' => 1, 'field' => 'case_price',
                'before' => 'string', 'after' => 'string',
            ]],
            'omitted' => 0,
        ], $report->toArray());
        self::assertSame($report->toArray(), json_decode(json_encode($report, JSON_THROW_ON_ERROR), true));

        $identity = $contract->compare($baseline, $dir.'identity.csv');
        self::assertSame([
            ['kind' => 'row_added', 'actual' => 1],
            ['kind' => 'row_missing', 'baseline' => 1],
        ], $identity->toArray()['issues']);

        // Each run gets a fresh index, even after an earlier diff.
        $pass = $contract->compare($baseline, $dir.'reordered.csv');
        self::assertTrue($pass->passed());
        self::assertSame(['version' => 1, 'status' => 'pass', 'counts' => [], 'issues' => [], 'omitted' => 0], $pass->toArray());
        self::assertStringContainsString('"counts":{}', json_encode($pass, JSON_THROW_ON_ERROR));
        ExportAssert::matches($contract, $baseline, $dir.'reordered.csv');
        ExportAssert::matchesContent($contract, $baseline, file_get_contents($dir.'approved.csv'));

        $this->expectException(InvalidExport::class);
        $this->expectExceptionMessage('Duplicate identity in actual record 3');
        $contract->compare($baseline, $dir.'duplicate.csv');
    }

    public static function examples(): iterable
    {
        yield 'TSV marker becomes blank' => ['inventory', 'tsv', 'note', 'field_changed', 'null', 'blank'];
        yield 'JSON null becomes absent' => ['catalog', 'json', 'subtitle', 'field_removed', 'null', 'absent'];
        yield 'XML currency attribute changes' => ['xml', 'xml', 'currency', 'field_changed', 'string', 'string'];
    }

    #[DataProvider('examples')]
    public function test_examples_use_their_own_contracts(
        string $name, string $extension, string $field, string $kind, string $before, string $after,
    ): void {
        $dir = self::EXAMPLES.$name.'/';
        $contract = ExportContract::fromFile($dir.'contract.json');
        $baseline = $dir.'approved.'.$extension;
        $actual = $dir.'changed.'.$extension;
        self::assertTrue($contract->compare($baseline, $baseline)->passed());
        $report = $contract->compare($baseline, $actual)->toArray();
        self::assertSame([$kind => 1], $report['counts']);
        self::assertSame([[
            'kind' => $kind, 'baseline' => 1, 'actual' => 1, 'field' => $field, 'before' => $before, 'after' => $after,
        ]], $report['issues']);
    }

    public function test_composite_tuples_do_not_collide_or_coerce_numeric_looking_identifiers(): void
    {
        $contract = $this->contract(['id' => [], 'site' => [], 'label' => []], ['key' => ['site', 'id']]);
        $baseline = $this->file("site,id,label\na|b,c,T1\na,b|c,T2\na,01,T3\na,1,T4\n");
        $reordered = "id,label,site\n1,T4,a\nb|c,T2,a\n01,T3,a\nc,T1,a|b\n";
        self::assertTrue($contract->compareContent($baseline, $reordered)->passed());
        $diff = $contract->compareContent($baseline, str_replace('T1', 'T2', $reordered))->toArray();
        self::assertSame(['field_changed' => 1], $diff['counts']);
        self::assertSame(1, $diff['issues'][0]['baseline']);
        self::assertSame(4, $diff['issues'][0]['actual']);
    }

    public function test_integer_identity_preserves_json_wire_type_and_lexeme(): void
    {
        $contract = $this->contract(['id' => ['type' => 'integer']], ['format' => 'json']);
        $baseline = $this->file('[{"id":1},{"id":"1"},{"id":"01"},{"id":-0},{"id":0},{"id":99999999999999999999}]');
        $actual = '[{"id":"1"},{"id":-0},{"id":"01"},{"id":1},{"id":0},{"id":99999999999999999998}]';
        self::assertSame(['row_added' => 1, 'row_missing' => 1], $contract->compareContent($baseline, $actual)->toArray()['counts']);
    }

    public function test_ordered_comparison_reports_moves_independently_of_value_changes(): void
    {
        $contract = $this->contract(['qty' => ['type' => 'integer']], ['ordered' => true]);
        $baseline = $this->file("id,qty\na,1\nb,2\n");
        $report = $contract->compareContent($baseline, "id,qty\nb,2\na,3\n")->toArray();
        self::assertSame(['row_moved' => 2, 'field_changed' => 1], $report['counts']);
        self::assertSame(['kind' => 'row_moved', 'baseline' => 2, 'actual' => 1], $report['issues'][0]);
        self::assertSame(['kind' => 'row_moved', 'baseline' => 1, 'actual' => 2], $report['issues'][1]);
    }

    public function test_missing_columns_do_not_trigger_repeated_field_or_identity_errors(): void
    {
        $contract = $this->contract(['qty' => []], ['headers' => ['id', 'qty']]);
        $baseline = $this->file("id,qty\na,5\nb,6\n");
        foreach (['id' => "qty\n5\n6\n", 'qty' => "id\na\nb\n"] as $field => $csv) {
            self::assertSame([
                ['kind' => 'headers_changed'],
                ['kind' => 'column_missing', 'field' => $field],
            ], $contract->compareContent($baseline, $csv)->toArray()['issues']);
        }
        foreach (["qty,id\n5,a\n6,b\n", "id,qty,extra\na,5,x\nb,6,y\n"] as $csv) {
            self::assertSame(['headers_changed' => 1], $contract->compareContent($baseline, $csv)->toArray()['counts']);
        }
        self::assertSame(['row_missing' => 2], $contract->compareContent($baseline, "id,qty\n")->toArray()['counts']);

        $this->expectException(InvalidExport::class);
        $contract->compareContent($baseline, "qty\n5\n6,malformed\n");
    }

    public function test_baseline_headers_must_match_even_when_both_files_have_the_same_order(): void
    {
        $contract = $this->contract(['label' => []], ['headers' => ['id', 'label']]);
        $baseline = $this->file("label,id\nlabel,a\n");
        $this->expectException(InvalidExport::class);
        $contract->compare($baseline, $baseline);
    }

    public function test_bom_line_endings_and_custom_delimiters_do_not_change_field_values(): void
    {
        $contract = $this->contract(['label' => []], ['delimiter' => ';']);
        $baseline = $this->file("\xEF\xBB\xBFid;label\r\na;\"nut; bolt\"\r\n");
        self::assertTrue($contract->compareContent($baseline, "id;label\na;\"nut; bolt\"\n")->passed());
    }

    public function test_json_default_identity_requires_strings(): void
    {
        $contract = $this->contract([], ['format' => 'json']);
        $this->expectException(InvalidExport::class);
        $this->expectExceptionMessage('Invalid identity in actual record 1');
        $contract->compareContent($this->file('[{"id":"1"}]'), '[{"id":1}]');
    }

    public function test_optional_and_required_paths_have_distinct_diagnostics(): void
    {
        $contract = $this->contract([
            'description' => ['path' => 'info.label', 'required' => false, 'nullable' => true],
            'available' => ['type' => 'boolean'],
        ], ['format' => 'json']);
        $baseline = $this->file('[{"id":"a","available":true},{"id":"b","info":{"label":""},"available":false}]');
        $actual = '[{"id":"a","info":{"label":null}},{"id":"b","available":false},{"id":"c","available":2}]';
        $issues = $contract->compareContent($baseline, $actual)->toArray()['issues'];
        self::assertSame(['field_added', 'field_missing', 'field_removed', 'row_added', 'field_invalid'], array_column($issues, 'kind'));
        self::assertSame(['absent', 'boolean', 'blank'], array_column($issues, 'before'));
        self::assertSame(['null', 'absent', 'absent', 'number'], array_column($issues, 'after'));
        self::assertSame('description', $issues[0]['field']);
        self::assertArrayNotHasKey('baseline', $issues[4]);
    }

    public function test_unmapped_columns_are_ignored_and_validation_can_run_without_equality(): void
    {
        $baseline = $this->file("id,status,date\na,available,2024-02-29\n");
        $bad = "id,status,date\na,unknown,2025-02-29\n";
        self::assertTrue($this->contract()->compareContent($baseline, $bad)->passed());

        $contract = $this->contract([
            'status' => ['oneOf' => ['available', 'sold'], 'compare' => false],
            'date' => ['type' => 'date', 'compare' => false],
        ]);
        self::assertTrue($contract->compareContent($baseline, "id,status,date\na,sold,2025-03-01\n")->passed());
        self::assertSame(['field_invalid' => 2], $contract->compareContent($baseline, $bad)->toArray()['counts']);
    }

    public static function values(): iterable
    {
        $money = ['type' => 'decimal', 'scale' => 2];
        $cent = $money + ['tolerance' => '0.01'];
        yield 'exact cents beyond float precision' => [$money, '9007199254740993.00', '9007199254740993.01', 'field_changed'];
        yield 'upper tolerance inclusive' => [$cent, '9999999999999999.99', '10000000000000000.00', null];
        yield 'lower tolerance inclusive' => [$cent, '0.00', '-0.01', null];
        yield 'cross zero beyond tolerance' => [$cent, '-0.01', '0.01', 'field_changed'];
        yield 'maximum scale' => [['type' => 'decimal', 'scale' => 18], '0.000000000000000000', '0.000000000000000001', 'field_changed'];
        yield 'scale zero' => [['type' => 'decimal', 'scale' => 0], '1', '1.0', 'field_invalid'];
        yield 'fractional digits missing' => [$cent, '21.40', '21.4', 'field_invalid'];
        yield 'fractional digits extra' => [$money, '21.45', '21.450', 'field_invalid'];
        yield 'scientific notation' => [$money, '21.45', '2145e-2', 'field_invalid'];
        yield 'wire type despite tolerance' => [$cent, '3.50', '"3.50"', 'field_changed'];
        yield 'boolean string' => [['type' => 'boolean'], 'false', '"false"', 'field_changed'];
        yield 'integer string' => [['type' => 'integer'], '2', '"2"', 'field_changed'];
        yield 'string becomes number' => [[], '"2"', '2', 'field_invalid'];
        yield 'currency case' => [['type' => 'currency'], '"GBP"', '"gbp"', 'field_invalid'];
        yield 'currency allowlist' => [['type' => 'currency', 'oneOf' => ['GBP']], '"GBP"', '"EUR"', 'field_invalid'];
        yield 'plain string accepts blank' => [[], '"a"', '""', 'field_changed'];
        yield 'allowlist rejects blank' => [['oneOf' => ['a']], '"a"', '""', 'field_invalid'];
        yield 'blank price' => [$money, '0.00', '""', 'field_invalid'];
        yield 'blank price explicitly allowed' => [$money + ['allowBlank' => true], '0.00', '""', 'field_changed'];
        yield 'blank currency' => [['type' => 'currency'], '"GBP"', '""', 'field_invalid'];
        yield 'blank boolean' => [['type' => 'boolean'], 'false', '""', 'field_invalid'];
        yield 'blank date' => [['type' => 'date'], '"2024-02-29"', '""', 'field_invalid'];
        yield 'blank integer' => [['type' => 'integer'], '0', '""', 'field_invalid'];
        yield 'blank disallowed' => [['allowBlank' => false], '"a"', '""', 'field_invalid'];
        yield 'null disallowed' => [[], '""', 'null', 'field_invalid'];
    }

    #[DataProvider('values')]
    public function test_json_wire_values_and_decimal_precision(array $rule, string $before, string $after, ?string $kind): void
    {
        $contract = $this->contract(['value' => $rule], ['format' => 'json']);
        $baseline = $this->file('[{"id":"a","value":'.$before.'}]');
        $report = $contract->compareContent($baseline, '[{"id":"a","value":'.$after.'}]');
        self::assertSame($kind === null ? [] : [$kind => 1], $report->toArray()['counts']);
    }

    public function test_issue_limit_caps_details_without_hiding_totals_or_leaking_input(): void
    {
        $contract = $this->contract(['label' => ['path' => 'private-header']], ['maxIssues' => 2]);
        $baseline = $this->file("id,private-header\nprivate-a,old-note\nprivate-b,old-note\nprivate-c,old-note\n");
        $actual = "id,private-header\nprivate-b,new-note\nprivate-a,new-note\nprivate-d,new-note\n";
        $report = $contract->compareContent($baseline, $actual);
        $data = $report->toArray();
        self::assertSame(['field_changed' => 2, 'row_added' => 1, 'row_missing' => 1], $data['counts']);
        self::assertSame(2, $data['omitted']);
        self::assertCount(2, $data['issues']);
        self::assertStringContainsString('2 more', $report->summary());
        self::assertStringContainsString('field=label', $report->summary());

        try {
            ExportAssert::matchesContent($contract, $baseline, $actual);
            self::fail('A changed export must fail the assertion.');
        } catch (ExpectationFailedException $failure) {
            self::assertStringContainsString($report->summary(), $failure->getMessage());
            $output = $failure->getMessage().$report->summary().json_encode($report, JSON_THROW_ON_ERROR);
            foreach (['private-', 'old-note', 'new-note', $baseline] as $detail) {
                self::assertStringNotContainsString($detail, $output);
            }
        }
    }

    public static function invalidExports(): iterable
    {
        $good = "id,qty\nprivate-item,1\n";
        yield 'duplicate in baseline' => [$good."private-item,2\n", $good];
        yield 'duplicate after an addition' => [$good, $good."private-new,3\nprivate-new,4\n"];
        yield 'invalid baseline field' => ["id,qty\nprivate-item,private-value\n", $good];
        yield 'missing baseline field' => ["id\nprivate-item\n", $good];
        yield 'blank actual key' => [$good, "id,qty\n,2\n"];
        yield 'blank baseline key' => ["id,qty\n,2\n", $good];
        yield 'malformed baseline' => ["id,qty\n\"private-item,2\n", $good];
        yield 'malformed actual after difference' => [$good, "id,qty\nprivate-item,2\nprivate-item\n"];
    }

    #[DataProvider('invalidExports')]
    public function test_invalid_input_is_an_error_even_after_reaching_the_report_limit(string $before, string $after): void
    {
        $contract = $this->contract(['qty' => ['type' => 'integer']], ['maxIssues' => 1]);
        try {
            $contract->compareContent($this->file($before), $after);
            self::fail('Invalid input returned an ordinary comparison result.');
        } catch (InvalidExport $error) {
            self::assertStringNotContainsString('private-', $error->getMessage());
        }
    }

    public static function malformedContracts(): iterable
    {
        yield 'broken JSON' => ['{"version":1,"private-note"'];
        yield 'null' => ['null'];
        yield 'duplicate escaped property' => ['{"version":1,"versi\u006fn":1,"format":"csv","key":["id"],"fields":{"id":{}}}'];
        yield 'duplicate nested property' => ['{"version":1,"format":"csv","key":["id"],"fields":{"id":{"type":"string","type":"string"}}}'];
        yield 'index object as key' => ['{"version":1,"format":"csv","key":{"0":"id"},"fields":{"id":{}}}'];
        yield 'index object as headers' => ['{"version":1,"format":"csv","key":["id"],"headers":{"0":"id"},"fields":{"id":{}}}'];
        yield 'index object as allowed list' => ['{"version":1,"format":"csv","key":["id"],"fields":{"id":{"oneOf":{"0":"a"}}}}'];
        yield 'list as field rule' => ['{"version":1,"format":"csv","key":["id"],"fields":{"id":[]}}'];
        yield 'list as namespace map' => ['{"version":1,"format":"xml","key":["id"],"items":"root.row","namespaces":[],"fields":{"id":{}}}'];
    }

    #[DataProvider('malformedContracts')]
    public function test_contract_file_rejects_invalid_json_shapes_and_duplicate_options(string $json): void
    {
        $this->expectException(InvalidExport::class);
        ExportContract::fromFile($this->file($json));
    }

    public function test_contract_file_size_limit_is_inclusive_and_utf8_bom_is_supported(): void
    {
        $json = "\xEF\xBB\xBF".'{"version":1,"format":"csv","key":["id"],"fields":{"id":{}}}';
        $atLimit = str_pad($json, 262144);
        $contract = ExportContract::fromFile($this->file($atLimit));
        self::assertTrue($contract->compareContent($this->file("id\n"), "id\n")->passed());
        $this->expectException(InvalidExport::class);
        ExportContract::fromFile($this->file($atLimit.' '));
    }

    public function test_contract_file_rejects_nonlocal_sources(): void
    {
        $this->expectException(InvalidExport::class);
        ExportContract::fromFile('data://text/plain,{}');
    }
}
