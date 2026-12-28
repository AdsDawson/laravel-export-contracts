<?php

declare(strict_types=1);

namespace DawsonyWeb\ExportContracts\Tests;

use DawsonyWeb\ExportContracts\InvalidExport;
use DawsonyWeb\ExportContracts\Reader\JsonNumber;
use DawsonyWeb\ExportContracts\Reader\JsonReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JsonReaderTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'export-json-');
    }

    protected function tearDown(): void
    {
        unlink($this->file);
    }

    private function read(string $json, array $paths = ['id'], string $items = ''): array
    {
        file_put_contents($this->file, $json);

        return iterator_to_array(JsonReader::rows($this->file, [
            'items' => $items,
            'fields' => array_map(static fn (string $path) => ['path' => $path], $paths),
        ]));
    }

    public function test_nested_items_keep_types_and_distinguish_missing_from_null(): void
    {
        $json = <<<'JSON'
        {"name":"Report","batches":[{"rows":[
          {"id":"0001","values":[{"qty":0}],"note":null,"active":false},
          {"id":"0002","values.0.qty":99,"note":"","active":true},
          {"id":3,"values":[]}
        ]}],"metadata":{}}
        JSON;

        self::assertSame([
            ['id' => '0001', 'values.0.qty' => 0, 'note' => null, 'active' => false],
            ['id' => '0002', 'note' => '', 'active' => true],
            ['id' => 3],
        ], $this->read("\xEF\xBB\xBF".$json, ['id', 'values.0.qty', 'note', 'active'], 'batches.0.rows'));
        self::assertSame([], $this->read('{"rows":[]}', ['id'], 'rows'));
    }

    public function test_preserves_exact_json_numbers_without_floats(): void
    {
        [$row] = $this->read(
            '[{"id":987654321098765432109876,"price":-104999901234567.020,"unit":3.50e-01,"qty":-8}]',
            ['id', 'price', 'unit', 'qty']
        );

        self::assertInstanceOf(JsonNumber::class, $row['id']);
        self::assertSame('987654321098765432109876', $row['id']->value);
        self::assertSame('-104999901234567.020', $row['price']->value);
        self::assertSame('3.50e-01', $row['unit']->value);
        self::assertSame(-8, $row['qty']);
    }

    public function test_strings_and_numbers_across_chunk_boundaries(): void
    {
        $prefix = '[{"id":"';
        $padding = str_repeat('x', 16384 - strlen($prefix) - 1);
        foreach (['\"', '\\\\', '\u00e7', '🦊'] as $suffix) {
            $json = $prefix.$padding.$suffix.'"}]';
            self::assertSame(json_decode($json, true, flags: JSON_THROW_ON_ERROR), $this->read($json));
        }

        $prefix = '[{"id":';
        $json = $prefix.str_repeat(' ', 16384 - strlen($prefix) - 1).'12345}]';
        self::assertSame([['id' => 12345]], $this->read($json));
    }

    #[DataProvider('invalidJson')]
    public function test_rejects_invalid_or_ambiguous_input(string $json, string $path = ''): void
    {
        $this->expectException(InvalidExport::class);
        $this->read($json, ['id'], $path);
    }

    public static function invalidJson(): iterable
    {
        foreach ([
            '', ' ', '[', '[{}', '[{}{}]', '[{},]', '[{"id":1,}]', '[{"id" 1}]',
            '[{"ignored":{{"a":1}}]', '[null]', '[1]', '[[]]', '{}', '[{}] false', '[{"id":[]}]', '[{"id":{}}]',
            '[{"id":true,"i\u0064":null}]', '[{"id":01}]', '[{"id":-.2}]', '[{"id":1e}]',
            '[{"unused":"\uD800"}]', '[{"id":"unclosed}]', '[{"id":NaN}]', "[{\"id\":\"\xff\"}]",
            "[{}]\0", '[{"id":1.}]', '[{"id":+1}]', '[{"a":tru}]', '[{"a":fal se}]',
        ] as $bad) {
            yield [$bad];
        }

        yield 'missing path' => ['{"items":[]}', 'rows'];
        yield 'not array' => ['{"rows":{}}', 'rows'];
        yield 'duplicate path' => ['{"rows":[],"rows":[]}', 'rows'];
        yield 'malformed after items' => ['{"rows":[{}],"ignored":{"x":2,"x":3}}', 'rows'];
        yield 'depth' => ['[{"x":'.str_repeat('[', 64).'null'.str_repeat(']', 64).'}]'];
        yield 'number length' => ['[{"id":'.str_repeat('9', 1025).'}]'];
        yield 'key length' => ['[{"'.str_repeat('x', 1025).'":1}]'];
    }

    public function test_duplicate_key_diagnostic_omits_input(): void
    {
        $this->expectException(InvalidExport::class);
        $this->expectExceptionMessageMatches('/^Duplicate JSON object key\.$/');
        $this->read('[{"private-key":"private-value","private-key":null}]');
    }

    public function test_large_string_is_rejected_even_if_not_selected(): void
    {
        $this->expectException(InvalidExport::class);
        $this->expectExceptionMessage('JSON string exceeds');
        $this->read('[{"ignore":"'.str_repeat('x', 1048576).'"}]');
    }

    public function test_bounds_open_object_keys_across_nesting(): void
    {
        $this->expectException(InvalidExport::class);
        $this->expectExceptionMessage('JSON object key limit');
        $keys = array_fill_keys(range(1, 16384), null);
        $this->read(json_encode([['nested' => $keys]], flags: JSON_THROW_ON_ERROR));
    }

    public function test_stream_wrappers_are_not_accepted_as_files(): void
    {
        $this->expectException(InvalidExport::class);
        iterator_to_array(JsonReader::rows('data://text/plain,[]', ['fields' => []]));
    }

    public function test_row_size_limit_includes_whitespace(): void
    {
        $this->expectException(InvalidExport::class);
        $this->expectExceptionMessage('JSON item exceeds');
        $this->read('[{'.str_repeat(' ', 4194304).'}]');
    }
}
