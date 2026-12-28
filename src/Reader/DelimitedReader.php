<?php

declare(strict_types=1);

namespace DawsonyWeb\ExportContracts\Reader;

use DawsonyWeb\ExportContracts\InvalidExport;
use Generator;

/** @internal */
final class DelimitedReader
{
    private const MAX_RECORD_BYTES = 1048576;

    private const MAX_COLUMNS = 1024;

    /**
     * Yields the header list first, then associative records.
     *
     * @return Generator<int, array<array-key, string|null>>
     */
    public static function rows(string $file, array $config): Generator
    {
        $delimiter = $config['delimiter'] ?? ($config['format'] === 'tsv' ? "\t" : ',');
        $encoding = $config['encoding'] ?? 'UTF-8';
        $marker = $config['nullMarker'] ?? null;
        if (! is_string($delimiter) || ! preg_match('/^[\t\x20-\x21\x23-\x7E]$/D', $delimiter)) {
            throw new InvalidExport('Expected a single ASCII delimiter other than a double quote or line break.');
        }
        if (! in_array($encoding, ['UTF-8', 'Windows-1252', 'ISO-8859-1'], true)) {
            throw new InvalidExport('Unsupported export encoding.');
        }
        if ($marker !== null && (! is_string($marker) || $marker === '')) {
            throw new InvalidExport('Expected a non-empty null marker.');
        }

        $headers = null;
        foreach (self::records(InputChunks::read($file, $encoding), $delimiter) as $record) {
            foreach ($record as $index => $cell) {
                $value = $encoding === 'UTF-8' ? $cell : @iconv($encoding, 'UTF-8', $cell);
                if ($value === false || ! preg_match('//u', $value)) {
                    throw new InvalidExport('Invalid export encoding.');
                }
                $record[$index] = $headers !== null && $value === $marker ? null : $value;
            }

            if ($headers === null) {
                if (count(array_unique($record)) !== count($record) || in_array('', array_map('trim', $record), true)) {
                    throw new InvalidExport('Empty or duplicate column name.');
                }
                $headers = $record;
                yield $headers;
            } else {
                if (count($record) !== count($headers)) {
                    throw new InvalidExport('Record width differs from header width.');
                }
                yield array_combine($headers, $record);
            }
        }
        if ($headers === null) {
            throw new InvalidExport('Missing export header.');
        }
    }

    /**
     * fgetcsv accepts unfinished quotes and can grow beyond its length argument
     * for multiline records. Bound the complete source record before decoding.
     *
     * @param  iterable<string>  $chunks
     * @return Generator<int, list<string>>
     */
    private static function records(iterable $chunks, string $delimiter): Generator
    {
        $record = [];
        $cell = '';
        $bytes = 0;
        $quoted = $afterQuote = $skipLf = false;

        foreach ($chunks as $chunk) {
            $length = strlen($chunk);
            for ($i = 0; $i < $length; $i++) {
                $char = $chunk[$i];
                if ($skipLf) {
                    $skipLf = false;
                    if ($char === "\n") {
                        continue;
                    }
                }

                $lineEnd = $char === "\n" || $char === "\r";
                if (($quoted || ! $lineEnd) && ++$bytes > self::MAX_RECORD_BYTES) {
                    throw new InvalidExport('Delimited record exceeds 1 MiB.');
                }

                if ($quoted) {
                    if ($char === '"') {
                        $quoted = false;
                        $afterQuote = true;
                    } else {
                        $cell .= $char;
                    }
                } elseif ($char === '"') {
                    if ($afterQuote) {
                        $cell .= '"';
                    } elseif ($cell !== '') {
                        throw new InvalidExport('Unexpected quote in unquoted field.');
                    }
                    $quoted = true;
                    $afterQuote = false;
                } elseif ($char === $delimiter || $lineEnd) {
                    $record[] = $cell;
                    $cell = '';
                    $afterQuote = false;
                    if ($lineEnd) {
                        yield $record;
                        $skipLf = $char === "\r";
                        $record = [];
                        $bytes = 0;
                    } elseif (count($record) >= self::MAX_COLUMNS) {
                        throw new InvalidExport('Delimited record exceeds 1024 columns.');
                    }
                } elseif ($afterQuote) {
                    throw new InvalidExport('Unexpected data after closing quote.');
                } else {
                    $cell .= $char;
                }
            }
        }
        if ($quoted) {
            throw new InvalidExport('Unterminated quoted field.');
        }
        if ($bytes > 0) {
            $record[] = $cell;
            yield $record;
        }
    }
}
