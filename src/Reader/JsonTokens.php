<?php

declare(strict_types=1);

namespace DawsonyWeb\ExportContracts\Reader;

use DawsonyWeb\ExportContracts\InvalidExport;

/**
 * Reads raw JSON tokens, keeping just one chunk and the current token.
 *
 * @internal
 */
final class JsonTokens
{
    private const CHUNK_BYTES = 16384;

    private const MAX_ROW_BYTES = 4194304;

    private const MAX_STRING_BYTES = 1048576;

    private const MAX_LITERAL_BYTES = 1024;

    private string $chunk = '';

    private int $offset = 0;

    private int $consumed = 0;

    private ?int $rowStart = null;

    /** @param resource $stream */
    public function __construct(private readonly mixed $stream)
    {
        $this->peek();
        if (str_starts_with($this->chunk, "\xEF\xBB\xBF")) {
            $this->offset = 3;
        }
    }

    public function startRow(): void
    {
        // The object's opening brace has already been consumed.
        $this->rowStart = $this->consumed + $this->offset - 1;
    }

    public function endRow(): void
    {
        $this->checkRowSize();
        $this->rowStart = null;
    }

    public function next(): string
    {
        while (($char = $this->peek()) !== '' && str_contains(" \t\r\n", $char)) {
            $this->offset += strspn($this->chunk, " \t\r\n", $this->offset);
        }

        if ($char === '') {
            return '';
        }
        if (str_contains('{}[],:', $char)) {
            $this->offset++;

            return $char;
        }
        if ($char === '"') {
            return $this->quoted();
        }

        $raw = '';
        do {
            $length = strspn($this->chunk, '0123456789-+.eEfalstrun', $this->offset);
            $raw .= substr($this->chunk, $this->offset, $length);
            $this->offset += $length;
            if (strlen($raw) > self::MAX_LITERAL_BYTES || $raw === '') {
                throw new InvalidExport('Invalid or oversized JSON token.');
            }
        } while ($this->offset === strlen($this->chunk) && $this->peek() !== '');

        return $raw;
    }

    private function quoted(): string
    {
        $raw = '"';
        $this->offset++;
        while ($this->peek() !== '') {
            $length = strcspn($this->chunk, '"\\', $this->offset);
            $raw .= substr($this->chunk, $this->offset, $length);
            $this->offset += $length;
            if (strlen($raw) >= self::MAX_STRING_BYTES) {
                throw new InvalidExport('JSON string exceeds 1 MiB.');
            }
            if ($this->offset === strlen($this->chunk)) {
                continue;
            }

            $char = $this->chunk[$this->offset++];
            if ($char === '"') {
                return $raw.'"';
            }

            // Preserve the escape pair. json_decode validates escapes and UTF-8.
            if ($this->peek() === '') {
                break;
            }
            $raw .= '\\'.$this->chunk[$this->offset++];
        }

        throw new InvalidExport('Unclosed JSON string.');
    }

    private function peek(): string
    {
        if ($this->offset === strlen($this->chunk)) {
            $this->checkRowSize();
            $this->consumed += $this->offset;
            $this->offset = 0;
            $chunk = @fread($this->stream, self::CHUNK_BYTES);
            if ($chunk === false || ($chunk === '' && ! feof($this->stream))) {
                throw new InvalidExport('Cannot read JSON input.');
            }
            $this->chunk = $chunk;
        }

        return $this->chunk[$this->offset] ?? '';
    }

    private function checkRowSize(): void
    {
        if ($this->rowStart !== null && $this->consumed + $this->offset - $this->rowStart > self::MAX_ROW_BYTES) {
            throw new InvalidExport('JSON item exceeds 4 MiB.');
        }
    }
}
