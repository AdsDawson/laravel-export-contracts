<?php

declare(strict_types=1);

namespace DawsonyWeb\ExportContracts\Tests;

use DawsonyWeb\ExportContracts\Definition;
use DawsonyWeb\ExportContracts\InvalidExport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DefinitionTest extends TestCase
{
    private const BASE = ['version' => 1, 'format' => 'csv', 'key' => ['sku'], 'fields' => ['sku' => []]];

    public function test_defaults_preserve_text_identity_and_exact_comparison(): void
    {
        $config = Definition::validate([
            'fields' => ['sku' => [], 'price' => ['type' => 'decimal', 'scale' => 2]],
        ] + self::BASE);
        self::assertSame(false, $config['ordered']);
        self::assertSame(10, $config['maxIssues']);
        self::assertSame(',', $config['delimiter']);
        self::assertSame('UTF-8', $config['encoding']);
        self::assertSame([
            'path' => 'sku', 'type' => 'string', 'required' => true,
            'nullable' => false, 'compare' => true, 'allowBlank' => false,
        ], $config['fields']['sku']);
        self::assertSame('0', $config['fields']['price']['tolerance']);
        self::assertFalse($config['fields']['price']['allowBlank']);
        self::assertSame($config, Definition::validate($config));
    }

    public function test_composite_key_and_optional_field_do_not_change_exact_header_order(): void
    {
        $config = Definition::validate([
            'format' => 'tsv', 'key' => ['warehouse', 'sku'], 'headers' => ['Item', 'Location', 'Total'],
            'fields' => [
                'warehouse' => ['type' => 'integer', 'path' => 'Location'],
                'sku' => ['path' => 'Item', 'oneOf' => ['01', '1']],
                'price' => ['path' => 'Total', 'type' => 'decimal', 'scale' => 18, 'tolerance' => '0.000000000000000001'],
                'currency' => ['type' => 'currency', 'oneOf' => ['GBP'], 'required' => false],
            ],
        ] + self::BASE);
        self::assertSame("\t", $config['delimiter']);
        self::assertSame(['Item', 'Location', 'Total'], $config['headers']);
        self::assertSame(false, $config['fields']['warehouse']['allowBlank']);
        self::assertSame('0.000000000000000001', $config['fields']['price']['tolerance']);
    }

    public function test_nested_format_defaults(): void
    {
        self::assertSame('', Definition::validate(['format' => 'json'] + self::BASE)['items']);
        self::assertSame([], Definition::validate(['format' => 'xml', 'items' => 'feed.item'] + self::BASE)['namespaces']);
    }

    public static function invalidContracts(): iterable
    {
        yield 'missing version' => [array_diff_key(self::BASE, ['version' => true])];
        foreach ([
            ['version' => '1'], ['format' => 'yaml'], ['unknown' => true], ['ordered' => 1],
            ['maxIssues' => 0], ['maxIssues' => 101], ['maxIssues' => 1.5],
            ['fields' => []], ['fields' => ['sku' => null]], ['fields' => ['sku' => [], 'bad.name' => []]],
            ['fields' => ['sku' => [], 'name' => ['path' => 'sku']]],
            ['fields' => ['sku' => []] + array_fill_keys(array_map(fn ($i) => 'f'.$i, range(1, 256)), [])],
            ['key' => []], ['key' => 'sku'], ['key' => ['missing']], ['key' => ['sku', 'sku']],
            ['key' => ['sku' => 'sku']], ['headers' => ['other']], ['headers' => ['sku', 'sku']],
            ['headers' => ['sku', ' ']], ['delimiter' => '||'], ['encoding' => 'UTF-16'], ['nullMarker' => ''],
            ['items' => 'foo'], ['format' => 'json', 'headers' => ['sku']], ['format' => 'json', 'items' => 'data..items'],
            ['format' => 'json', 'items' => null], ['format' => 'json', 'namespaces' => []], ['format' => 'xml'],
            ['format' => 'xml', 'items' => 'feed.item', 'namespaces' => ['bad alias' => 'urn:example']],
            ['format' => 'xml', 'items' => 'feed.item', 'namespaces' => ['g' => '']],
            ['format' => 'xml', 'items' => 'feed.item', 'fields' => ['sku' => ['path' => 'g:id']]],
        ] as $index => $patch) {
            yield array_key_first($patch).' '.$index => [$patch + self::BASE];
        }

        foreach ([
            ['type' => 'currency'], ['type' => 'decimal', 'scale' => 2], ['required' => false],
            ['compare' => false], ['allowBlank' => true], ['nullable' => true],
        ] as $index => $rule) {
            yield 'identity '.$index => [['fields' => ['sku' => $rule]] + self::BASE];
        }

        foreach ([
            ['path' => ''], ['type' => 'float'], ['compare' => 1], ['nullable' => null], ['tolerence' => '0.01'],
            ['scale' => 0], ['tolerance' => '0'], ['oneOf' => []], ['oneOf' => ['x', 'x']],
            ['oneOf' => [1]], ['type' => 'boolean', 'oneOf' => ['true']], ['type' => 'decimal'],
            ['type' => 'decimal', 'scale' => 19], ['type' => 'decimal', 'scale' => '2'],
        ] as $index => $rule) {
            yield 'field '.$index => [['fields' => ['sku' => [], 'value' => $rule]] + self::BASE];
        }

        foreach ([-1, 0.0, '1.000', '1e4', '-1', '0.', '.01', "1\n"] as $index => $value) {
            $rule = ['type' => 'decimal', 'scale' => 2, 'tolerance' => $value];
            yield 'tolerance '.$index => [['fields' => ['sku' => [], 'price' => $rule]] + self::BASE];
        }
    }

    #[DataProvider('invalidContracts')]
    public function test_invalid_definitions_are_rejected_before_reading_any_exports(array $config): void
    {
        $this->expectException(InvalidExport::class);
        Definition::validate($config);
    }
}
