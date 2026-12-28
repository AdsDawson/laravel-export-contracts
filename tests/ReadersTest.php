<?php

declare(strict_types=1);

namespace DawsonyWeb\ExportContracts\Tests;

use DawsonyWeb\ExportContracts\InvalidExport;
use DawsonyWeb\ExportContracts\Reader\DelimitedReader;
use DawsonyWeb\ExportContracts\Reader\XmlReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReadersTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'export-reader-');
    }

    protected function tearDown(): void
    {
        unlink($this->file);
    }

    private function csv(string $content, array $config = []): array
    {
        file_put_contents($this->file, $content);

        return iterator_to_array(DelimitedReader::rows($this->file, $config + ['format' => 'csv']));
    }

    private function xml(string $content, array $config = []): array
    {
        file_put_contents($this->file, $content);

        return iterator_to_array(XmlReader::rows($this->file, $config + [
            'format' => 'xml',
            'items' => 'rss.channel.item',
            'namespaces' => ['g' => 'urn:example:shop'],
            'fields' => array_map(static fn (string $path): array => ['path' => $path], [
                '@id', 'g:price', 'g:price.@currency', 'details.note', 'status',
            ]),
        ]));
    }

    public function test_delimited_preserves_strings_multiline_and_explicit_nulls(): void
    {
        $content = "\xEF\xBB\xBF\"ID\",note,status\r\n0001,\"stock, \"\"in\"\"\r\nstore\",NULL\r\n0002,,";
        self::assertSame([
            ['ID', 'note', 'status'],
            ['ID' => '0001', 'note' => "stock, \"in\"\r\nstore", 'status' => null],
            ['ID' => '0002', 'note' => '', 'status' => ''],
        ], $this->csv($content, ['nullMarker' => 'NULL']));
        self::assertSame([['id'], ['id' => 'NULL'], ['id' => '']], $this->csv("id\rNULL\r\r"));
    }

    public function test_tsv_and_explicit_encoding_and_delimiter(): void
    {
        $rows = $this->csv("id\tnote\n01\t\"a\tb\"\n", ['format' => 'tsv']);
        self::assertSame(['id' => '01', 'note' => "a\tb"], $rows[1]);
        $rows = $this->csv("id;note\n01;\x80", ['encoding' => 'Windows-1252', 'delimiter' => ';']);
        self::assertSame(['id' => '01', 'note' => '€'], $rows[1]);
        $rows = $this->csv("title\nCaf\xe9", ['encoding' => 'ISO-8859-1']);
        self::assertSame(['title' => 'Café'], $rows[1]);
    }

    public function test_csv_handles_chunk_boundaries_inside_utf8_quote_pairs_and_crlf(): void
    {
        $long = str_repeat('a', 16380);
        self::assertSame(['x' => $long.'è'], $this->csv("x\n\"".$long."è\"\r\n")[1]);
        self::assertSame(['x' => $long.'"'], $this->csv("x\n\"".$long.'"""')[1]);
        self::assertCount(3, $this->csv("x\n".$long."a\r\nb"));
    }

    public static function badDelimited(): iterable
    {
        yield 'empty' => [''];
        yield 'empty header' => ["a, ,b\n"];
        yield 'duplicate header' => ["a,b,a\n"];
        yield 'short' => ["a,b\na\n"];
        yield 'long' => ["a\na,b\n"];
        yield 'unterminated' => ["a\n\"x\n"];
        yield 'unquoted' => ["a\nx\"x\n"];
        yield 'garbage after quote' => ["a\n\"x\"x\n"];
        yield 'NUL' => ["a\nx\0y\n"];
        yield 'invalid UTF-8' => ["a\n\x80\n"];
        yield 'BOM encoding disagreement' => ["\xEF\xBB\xBFa\n", ['encoding' => 'Windows-1252']];
        yield 'invalid delimiter' => ["a\n", ['delimiter' => '"']];
        yield 'blank marker' => ["a\n", ['nullMarker' => '']];
        yield 'overlong record' => ["a\n\"".str_repeat("a\n", 524288).'"'];
        yield 'too many fields' => [implode(',', range(1, 1025))];
    }

    #[DataProvider('badDelimited')]
    public function test_bad_delimited_exports_fail_closed(string $input, array $config = []): void
    {
        $this->expectException(InvalidExport::class);
        $this->csv($input, $config);
    }

    public function test_xml_aliases_match_by_uri_and_preserve_nil_empty_and_absent(): void
    {
        $input = <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<rss xmlns:shop="urn:example:shop" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
    <channel>
        <item id="0001">
            <shop:price currency="GBP">21.45</shop:price>
            <details><note>First &amp; <![CDATA[<last>]]></note></details>
            <status xsi:nil="true"/>
        </item>
        <item id="0002"><price>unmapped</price><status/></item>
    </channel>
</rss>
XML;
        self::assertSame([
            ['@id' => '0001', 'g:price.@currency' => 'GBP', 'g:price' => '21.45', 'details.note' => 'First & <last>', 'status' => null],
            ['@id' => '0002', 'status' => ''],
        ], $this->xml("\xEF\xBB\xBF".$input));
    }

    public function test_default_namespace_and_namespaced_attribute(): void
    {
        $input = '<feed xmlns="urn:example:shop" xmlns:alias="urn:example:shop"><item alias:id="0010"/></feed>';
        self::assertSame([['@g:id' => '0010']], $this->xml($input, [
            'items' => 'g:feed.g:item', 'fields' => [['path' => '@g:id']],
        ]));
    }

    public function test_xml_can_have_empty_container_or_many_items_across_chunks(): void
    {
        self::assertSame([], $this->xml('<rss><channel/></rss>'));
        $input = '<rss><channel>'.str_repeat('<item><status>ok</status></item>', 2000).'</channel></rss>';
        $rows = $this->xml($input);
        self::assertCount(2000, $rows);
        self::assertSame(['status' => 'ok'], $rows[1999]);
    }

    public static function badXml(): iterable
    {
        yield 'empty' => [''];
        yield 'truncated' => ['<rss><channel><item/>'];
        yield 'missing parent' => ['<rss/>'];
        yield 'undeclared namespace' => ['<rss><channel><item><g:price/></item></channel></rss>'];
        yield 'unknown prefix' => ['<rss><channel/></rss>', ['items' => 'missing:rss.channel.item']];
        yield 'repeated field' => ['<rss><channel><item><status/><status/></item></channel></rss>'];
        yield 'compound field' => ['<rss><channel><item><status><value/></status></item></channel></rss>'];
        yield 'nil with data' => ['<rss xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><channel><item><status xsi:nil="true">bad</status></item></channel></rss>'];
        yield 'entity' => ['<rss><channel><item><status>&unknown;</status></item></channel></rss>'];
        yield 'external subset' => ['<!DOCTYPE rss SYSTEM "https://example.invalid/feed.dtd"><rss><channel/></rss>'];
        yield 'split DTD' => [str_repeat(' ', 16380).'<!DOCTYPE rss><rss><channel/></rss>'];
        yield 'UTF-16' => ["\xFF\xFE<\0r\0"];
        yield 'non-UTF-8 declaration' => ['<?xml version="1.0" encoding="ISO-8859-1"?><rss><channel/></rss>'];
        yield 'deep' => ['<rss><channel>'.str_repeat('<x>', 64).str_repeat('</x>', 64).'</channel></rss>'];
        yield 'large ignored attribute' => ['<rss x="'.str_repeat('x', 1081344).'"><channel/></rss>'];
        yield 'large scalar' => ['<rss><channel><item><status>'.str_repeat('x', 1048577).'</status></item></channel></rss>'];
    }

    #[DataProvider('badXml')]
    public function test_bad_xml_exports_fail_closed(string $input, array $config = []): void
    {
        $this->expectException(InvalidExport::class);
        $this->xml($input, $config);
    }

    public function test_local_entity_is_rejected_before_parsing_or_revealing_input(): void
    {
        $input = '<!DOCTYPE rss [<!ENTITY private SYSTEM "file:///fictional-private-file">]>'
            .'<rss><channel><item id="sensitive-id"><status>&private;</status></item></channel></rss>';
        try {
            $this->xml($input);
            self::fail('Expected DTD rejection.');
        } catch (InvalidExport $e) {
            self::assertSame('XML document types are forbidden.', $e->getMessage());
        }
    }

    public function test_stream_wrappers_are_not_opened(): void
    {
        $this->expectException(InvalidExport::class);
        iterator_to_array(DelimitedReader::rows('data://text/plain,id', ['format' => 'csv']));
    }
}
