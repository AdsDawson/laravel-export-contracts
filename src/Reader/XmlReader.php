<?php

declare(strict_types=1);

namespace DawsonyWeb\ExportContracts\Reader;

use DawsonyWeb\ExportContracts\InvalidExport;
use Generator;
use XMLParser;

/** @internal */
final class XmlReader
{
    // These separators cannot occur in XML 1.0 names or namespace URIs.
    private const NS = "\x1F";

    private const STEP = "\x1E";

    private const NIL = 'http://www.w3.org/2001/XMLSchema-instance'.self::NS.'nil';

    private array $items;

    private array $fields = [];

    private array $stack = [];

    private array $ready = [];

    private ?array $row = null;

    private ?string $active = null;

    private int $bytes = 0;

    private bool $foundContainer = false;

    private function __construct(array $config)
    {
        $namespaces = $config['namespaces'] ?? [];
        $this->items = self::expand($config['items'], $namespaces, false);
        foreach ($config['fields'] as $field) {
            $path = $field['path'];
            $key = implode(self::STEP, self::expand($path, $namespaces, true));
            if (isset($this->fields[$key]) && $this->fields[$key] !== $path) {
                throw new InvalidExport('Ambiguous XML field aliases.');
            }
            $this->fields[$key] = $path;
        }
    }

    public static function validatePaths(array $config): void
    {
        new self($config);
    }

    /** @return Generator<int, array<string, string|null>> */
    public static function rows(string $file, array $config): Generator
    {
        $reader = new self($config);
        $parser = xml_parser_create_ns('UTF-8', self::NS);
        xml_parser_set_option($parser, XML_OPTION_CASE_FOLDING, false);
        xml_set_element_handler($parser, $reader->start(...), $reader->end(...));
        xml_set_character_data_handler($parser, $reader->text(...));
        xml_set_external_entity_ref_handler($parser, static fn (): int => 0);

        // Feed bytes directly, never a filename or URI. Limit the input to UTF-8
        // before checking DTD tokens, including tokens split across reads.
        $first = true;
        $tail = '';
        $fed = 0;
        foreach (InputChunks::read($file) as $chunk) {
            if ($first) {
                self::checkProlog($chunk);
                $first = false;
            }
            if (str_contains($tail.$chunk, '<!DOCTYPE')) {
                throw new InvalidExport('XML document types are forbidden.');
            }
            $tail = substr($tail.$chunk, -8);
            if (! @xml_parse($parser, $chunk, false)) {
                throw new InvalidExport('Malformed XML export.');
            }
            // Limit unfinished tokens (including attributes on ignored elements)
            // before libxml can buffer an entire oversized tag.
            $fed += strlen($chunk);
            if ($fed - xml_get_current_byte_index($parser) > 1048576) {
                throw new InvalidExport('Buffered XML token exceeds 1 MiB.');
            }
            foreach ($reader->ready as $row) {
                yield $row;
            }
            $reader->ready = [];
        }
        if (! @xml_parse($parser, '', true)) {
            throw new InvalidExport('Incomplete XML export.');
        }
        if (! $reader->foundContainer) {
            throw new InvalidExport('Missing XML item container.');
        }
        foreach ($reader->ready as $row) {
            yield $row;
        }
    }

    private static function checkProlog(#[\SensitiveParameter] string $chunk): void
    {
        if (! preg_match('/^[ \t\r\n<]/', $chunk)) {
            throw new InvalidExport('Expected UTF-8 XML.');
        }
        if (preg_match('/^<\?xml\s/i', $chunk)) {
            $end = strpos($chunk, '?>');
            if ($end === false || $end > 1024) {
                throw new InvalidExport('Missing or oversized XML declaration terminator.');
            }
            if (preg_match('/encoding\s*=\s*["\']([^"\']+)/i', substr($chunk, 0, $end), $match)
                && strcasecmp($match[1], 'UTF-8') !== 0) {
                throw new InvalidExport('Expected UTF-8 XML.');
            }
        }
    }

    /** @return list<string> */
    private static function expand(string $path, array $namespaces, bool $attributes): array
    {
        $steps = explode('.', $path);
        foreach ($steps as $i => $step) {
            $attribute = str_starts_with($step, '@');
            if ($attribute && (! $attributes || $i !== count($steps) - 1)) {
                throw new InvalidExport('Only the final XML field step may be an attribute.');
            }
            $name = $attribute ? substr($step, 1) : $step;
            if (! preg_match('/^(?:[\pL_][\pL\pN_-]*:)?[\pL_][\pL\pN_-]*$/uD', $name)) {
                throw new InvalidExport('Invalid XML path.');
            }
            if (str_contains($name, ':')) {
                [$prefix, $local] = explode(':', $name, 2);
                $uri = $namespaces[$prefix] ?? null;
                if (! is_string($uri) || $uri === '' || preg_match('/[\x00-\x20]/', $uri)) {
                    throw new InvalidExport('Missing or invalid XML namespace mapping.');
                }
                $name = $uri.self::NS.$local;
            }
            $steps[$i] = ($attribute ? '@' : '').$name;
        }

        return $steps;
    }

    private function start(XMLParser $parser, #[\SensitiveParameter] string $name, #[\SensitiveParameter] array $attributes): void
    {
        if ($this->active !== null) {
            throw new InvalidExport('Expected a scalar XML field.');
        }
        if (count($this->stack) >= 64 || strlen($name) > 1024 || count($attributes) > 1024) {
            throw new InvalidExport('XML depth, name or attribute limit exceeded.');
        }

        $this->stack[] = $name;
        if ($this->stack === $this->items) {
            $this->foundContainer = true;
            $this->row = [];
            $this->bytes = 0;
        } elseif ($this->row === null) {
            if ($this->stack === array_slice($this->items, 0, -1)) {
                $this->foundContainer = true;
            }

            return;
        }

        $steps = array_slice($this->stack, count($this->items));
        $key = implode(self::STEP, $steps);
        $prefix = $key === '' ? '@' : $key.self::STEP.'@';
        foreach ($attributes as $attribute => $value) {
            if (isset($this->fields[$prefix.$attribute])) {
                $this->put($this->fields[$prefix.$attribute], $value);
            }
        }

        if (isset($this->fields[$key])) {
            $this->active = $this->fields[$key];
            $value = match ($attributes[self::NIL] ?? 'false') {
                'true', '1' => null,
                'false', '0' => '',
                default => throw new InvalidExport('Invalid XML nil attribute.'),
            };
            $this->put($this->active, $value);
        }
    }

    private function put(string $path, #[\SensitiveParameter] ?string $value): void
    {
        if (array_key_exists($path, $this->row)) {
            throw new InvalidExport('Repeated scalar XML field.');
        }
        $this->reserve(strlen($value ?? ''));
        $this->row[$path] = $value;
    }

    private function text(XMLParser $parser, #[\SensitiveParameter] string $value): void
    {
        if ($this->active !== null) {
            if ($this->row[$this->active] === null) {
                throw new InvalidExport('Nil XML field contains text.');
            }
            $this->reserve(strlen($value));
            $this->row[$this->active] .= $value;
        }
    }

    private function reserve(int $bytes): void
    {
        $this->bytes += $bytes;
        if ($this->bytes > 1048576) {
            throw new InvalidExport('Mapped XML item exceeds 1 MiB.');
        }
    }

    private function end(): void
    {
        $this->active = null;
        if ($this->row !== null && count($this->stack) === count($this->items)) {
            $this->ready[] = $this->row;
            $this->row = null;
        }
        array_pop($this->stack);
    }
}
