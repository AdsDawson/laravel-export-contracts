<?php

declare(strict_types=1);

namespace DawsonyWeb\ExportContracts\Reader;

use DawsonyWeb\ExportContracts\InvalidExport;
use Generator;
use JsonException;
use SensitiveParameter;

/**
 * Walk the entire document, but only retain selected scalar leaves of one row.
 *
 * @internal
 */
final class JsonReader
{
    private const MAX_DEPTH = 64;

    private const MAX_KEY_BYTES = 1024;

    private const MAX_OPEN_KEYS = 16384;

    private const MAX_OPEN_KEY_BYTES = 1048576;

    private bool $found = false;

    private ?array $row = null;

    private int $openKeys = 0;

    private int $keyBytes = 0;

    private function __construct(
        private readonly JsonTokens $tokens,
        private readonly string $items,
        private readonly array $fields,
    ) {}

    /** Reject duplicate keys that json_decode silently discards in valid contracts. */
    public static function checkKeys(string $json): void
    {
        $stream = fopen('php://memory', 'w+b');
        try {
            fwrite($stream, $json);
            rewind($stream);
            $tokens = new JsonTokens($stream);
            $reader = new self($tokens, '', []);
            // A null path disables row selection for this syntax-only traversal.
            foreach ($reader->read($tokens->next(), null, 0) as $_) {
            }
        } finally {
            fclose($stream);
        }
    }

    /** @return Generator<int, array<array-key, string|bool|int|JsonNumber|null>> */
    public static function rows(string $file, array $config): Generator
    {
        if ($file === '' || str_contains($file, "\0") || str_contains($file, '://') || ! @is_file($file)) {
            throw new InvalidExport('Expected a local JSON file.');
        }
        $stream = @fopen($file, 'rb');
        if ($stream === false) {
            throw new InvalidExport('Cannot open JSON input.');
        }

        try {
            $tokens = new JsonTokens($stream);
            $fields = array_fill_keys(array_column($config['fields'], 'path'), true);
            $reader = new self($tokens, $config['items'] ?? '', $fields);
            yield from $reader->read($tokens->next(), '', 0);
            if ($tokens->next() !== '') {
                throw new InvalidExport('Trailing data after JSON document.');
            }
            if (! $reader->found) {
                throw new InvalidExport('JSON items path missing.');
            }
        } finally {
            fclose($stream);
        }
    }

    private function read(
        #[SensitiveParameter] string $token,
        #[SensitiveParameter] ?string $path,
        int $depth,
    ): Generator {
        $items = $this->row === null && $path === $this->items;
        $selected = $this->row !== null && $path !== null && isset($this->fields[$path]);

        if ($items) {
            if ($token !== '[') {
                throw new InvalidExport('Expected an array at JSON items path.');
            }
            $this->found = true;
        }

        $object = $token === '{';
        if (! $object && $token !== '[') {
            $value = $this->scalar($token);
            if ($selected) {
                $this->row[$path] = $value;
            }

            return;
        }

        if ($selected) {
            throw new InvalidExport('Expected a scalar at JSON field path.');
        }
        if ($depth >= self::MAX_DEPTH) {
            throw new InvalidExport('JSON nesting exceeds 64 levels.');
        }

        $end = $object ? '}' : ']';
        $next = $this->tokens->next();
        if ($next === $end) {
            return;
        }

        $seen = [];
        $bytes = 0;
        for ($index = 0; ; $index++) {
            $key = (string) $index;
            if ($object) {
                $key = $this->readKey($next, $seen, $bytes);
                $next = $this->tokens->next();
            }

            if ($items) {
                if ($next !== '{') {
                    throw new InvalidExport('Expected a JSON object for each item.');
                }
                $this->tokens->startRow();
                $this->row = [];
                yield from $this->read($next, '', $depth + 1);
                $this->tokens->endRow();
                yield $this->row;
                $this->row = null;
            } else {
                // Literal dots and empty keys cannot alias a nested path.
                $child = null;
                if ($path !== null && $key !== '' && ! str_contains($key, '.')) {
                    $child = $path === '' ? $key : $path.'.'.$key;
                }
                yield from $this->read($next, $child, $depth + 1);
            }

            $separator = $this->tokens->next();
            if ($separator === $end) {
                break;
            }
            if ($separator !== ',') {
                throw new InvalidExport('Expected JSON separator.');
            }
            $next = $this->tokens->next();
        }

        $this->openKeys -= count($seen);
        $this->keyBytes -= $bytes;
    }

    private function readKey(
        #[SensitiveParameter] string $token,
        #[SensitiveParameter] array &$seen,
        int &$bytes,
    ): string {
        $key = $this->decodeString($token);
        $length = strlen($key);
        $bytes += $length;
        $this->keyBytes += $length;
        $this->openKeys++;
        if ($length > self::MAX_KEY_BYTES || $this->keyBytes > self::MAX_OPEN_KEY_BYTES || $this->openKeys > self::MAX_OPEN_KEYS) {
            throw new InvalidExport('JSON object key limit exceeded.');
        }
        if (isset($seen[$key])) {
            throw new InvalidExport('Duplicate JSON object key.');
        }
        $seen[$key] = true;
        if ($this->tokens->next() !== ':') {
            throw new InvalidExport('Expected colon after JSON key.');
        }

        return $key;
    }

    private function scalar(#[SensitiveParameter] string $token): string|int|bool|JsonNumber|null
    {
        if (str_starts_with($token, '"')) {
            return $this->decodeString($token);
        }

        return match ($token) {
            'null' => null,
            'true' => true,
            'false' => false,
            default => $this->number($token),
        };
    }

    private function decodeString(#[SensitiveParameter] string $raw): string
    {
        if (! str_starts_with($raw, '"')) {
            throw new InvalidExport('Expected JSON string.');
        }

        try {
            return json_decode($raw, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidExport('Invalid JSON string.');
        }
    }

    private function number(#[SensitiveParameter] string $raw): int|JsonNumber
    {
        if (! preg_match('/\A-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?\z/', $raw)) {
            throw new InvalidExport('Invalid JSON value.');
        }

        if (strpbrk($raw, '.eE') === false && (string) (int) $raw === $raw) {
            return (int) $raw;
        }

        return new JsonNumber($raw);
    }
}
