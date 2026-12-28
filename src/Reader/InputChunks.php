<?php

declare(strict_types=1);

namespace DawsonyWeb\ExportContracts\Reader;

use DawsonyWeb\ExportContracts\InvalidExport;
use Generator;

/** @internal */
final class InputChunks
{
    /** @return Generator<int, string> */
    public static function read(string $file, string $encoding = 'UTF-8'): Generator
    {
        if ($file === '' || str_contains($file, "\0") || str_contains($file, '://') || ! @is_file($file)) {
            throw new InvalidExport('Expected a local export file.');
        }

        $stream = @fopen($file, 'rb');
        if ($stream === false) {
            throw new InvalidExport('Cannot open export file.');
        }

        try {
            $first = true;
            while (! feof($stream)) {
                $chunk = @fread($stream, 16384);
                if ($chunk === false || ($chunk === '' && ! feof($stream))) {
                    throw new InvalidExport('Cannot read export file.');
                }
                if ($first && str_starts_with($chunk, "\xEF\xBB\xBF")) {
                    if ($encoding !== 'UTF-8') {
                        throw new InvalidExport('Unexpected UTF-8 BOM.');
                    }
                    $chunk = substr($chunk, 3);
                }
                $first = false;
                if (str_contains($chunk, "\0")) {
                    throw new InvalidExport('NUL byte or unsupported encoding.');
                }
                if ($chunk !== '') {
                    yield $chunk;
                }
            }
        } finally {
            fclose($stream);
        }
    }
}
