<?php

declare(strict_types=1);

namespace DawsonyWeb\ExportContracts;

use DawsonyWeb\ExportContracts\Reader\JsonNumber;

/** @internal Each cell is a pair of wire state and lossless scalar text. */
final class Field
{
    /** @return array{string, string} */
    public static function cell(array $row, string $path): array
    {
        $value = $row[$path] ?? null;

        return match (true) {
            ! array_key_exists($path, $row) => ['absent', ''],
            $value === null => ['null', ''],
            $value === '' => ['blank', ''],
            is_bool($value) => ['boolean', $value ? 'true' : 'false'],
            is_int($value) => ['number', (string) $value],
            $value instanceof JsonNumber => ['number', $value->value],
            default => ['string', $value],
        };
    }

    public static function valid(array $cell, array $rule): bool
    {
        [$state, $value] = $cell;
        if ($state === 'absent') {
            return ! $rule['required'];
        }
        if ($state === 'null') {
            return $rule['nullable'];
        }
        if ($state === 'blank') {
            return $rule['allowBlank'];
        }
        if (isset($rule['oneOf']) && ! in_array($value, $rule['oneOf'], true)) {
            return false;
        }

        return match ($rule['type']) {
            'string' => $state === 'string',
            'integer' => preg_match('/^-?[0-9]+$/D', $value) === 1,
            'boolean' => in_array($value, ['true', 'false'], true),
            'currency' => preg_match('/^[A-Z]{3}$/D', $value) === 1,
            'date' => preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $parts) === 1
                && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]),
            'decimal' => strlen($value) <= 256 && preg_match(
                '/^-?[0-9]+'.($rule['scale'] ? '\.[0-9]{'.$rule['scale'].'}' : '').'$/D',
                $value
            ) === 1,
        };
    }

    /** Both cells must already be validated. */
    public static function equal(array $before, array $after, array $rule): bool
    {
        if (! $rule['compare'] || $before === $after) {
            return true;
        }
        if ($before[0] !== $after[0] || $rule['type'] !== 'decimal') {
            return false;
        }

        $scale = $rule['scale'];
        $delta = ltrim(bcsub($after[1], $before[1], $scale), '-');

        return bccomp($delta, $rule['tolerance'], $scale) <= 0;
    }
}
