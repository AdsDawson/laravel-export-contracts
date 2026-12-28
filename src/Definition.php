<?php

declare(strict_types=1);

namespace DawsonyWeb\ExportContracts;

use DawsonyWeb\ExportContracts\Reader\XmlReader;

/** @internal */
final class Definition
{
    public static function validate(array $config): array
    {
        $format = $config['format'] ?? null;
        $options = match ($format) {
            'csv', 'tsv' => ['headers', 'delimiter', 'encoding', 'nullMarker'],
            'json' => ['items'],
            'xml' => ['items', 'namespaces'],
            default => throw new InvalidExport('Unsupported contract format.'),
        };
        self::options($config, ['version', 'format', 'key', 'fields', 'ordered', 'maxIssues', ...$options]);
        $config += ['ordered' => false, 'maxIssues' => 10];
        if (($config['version'] ?? null) !== 1 || ! is_bool($config['ordered'])
            || ! is_int($config['maxIssues']) || $config['maxIssues'] < 1 || $config['maxIssues'] > 100) {
            throw new InvalidExport('Invalid contract version, order or issue limit.');
        }

        $fields = $config['fields'] ?? null;
        if (! is_array($fields) || ! $fields || count($fields) > 256 || ! self::strings($config['key'] ?? null)
            || array_diff($config['key'], array_keys($fields))) {
            throw new InvalidExport('Expected 1–256 fields and a list of unique identity fields.');
        }
        $paths = [];
        foreach ($fields as $name => $field) {
            if (! is_string($name) || ! preg_match('/^[A-Za-z_][A-Za-z0-9_-]{0,63}$/D', $name) || ! is_array($field)) {
                throw new InvalidExport('Invalid field name or configuration.');
            }
            $field = self::field($name, $field, in_array($name, $config['key'], true));
            if (isset($paths[$field['path']])) {
                throw new InvalidExport('Duplicate source path.');
            }
            $paths[$field['path']] = true;
            $config['fields'][$name] = $field;
        }

        return match ($format) {
            'json' => self::json($config),
            'xml' => self::xml($config),
            default => self::delimited($config),
        };
    }

    private static function field(string $name, array $field, bool $key): array
    {
        $field += ['path' => $name, 'type' => 'string', 'required' => true, 'nullable' => false, 'compare' => true];
        $field += ['allowBlank' => ! $key && $field['type'] === 'string' && ! isset($field['oneOf'])];
        $extra = match ($field['type']) {
            'string', 'currency' => ['oneOf'],
            'decimal' => ['scale', 'tolerance'],
            'date', 'integer', 'boolean' => [],
            default => throw new InvalidExport('Invalid field type.'),
        };
        self::options($field, ['path', 'type', 'required', 'nullable', 'allowBlank', 'compare', ...$extra]);
        foreach (['required', 'nullable', 'allowBlank', 'compare'] as $option) {
            if (! is_bool($field[$option])) {
                throw new InvalidExport('Expected boolean field options.');
            }
        }
        if ($key && (! $field['required'] || $field['nullable'] || $field['allowBlank'] || ! $field['compare']
            || ! in_array($field['type'], ['string', 'integer'], true))) {
            throw new InvalidExport('Identity must be a required, non-blank, non-null, compared string or integer.');
        }
        if (! self::text($field['path']) || (isset($field['oneOf']) && ! self::strings($field['oneOf']))) {
            throw new InvalidExport('Invalid field path or list of allowed values.');
        }
        if ($field['type'] === 'decimal') {
            $scale = $field['scale'] ?? null;
            $field += ['tolerance' => '0'];
            if (! is_int($scale) || $scale < 0 || $scale > 18 || ! is_string($field['tolerance'])
                || ! preg_match('/^[0-9]+(?:\.([0-9]{1,18}))?$/D', $field['tolerance'], $matches)
                || strlen($matches[1] ?? '') > $scale) {
                throw new InvalidExport('Decimal fields need scale 0–18 and a nonnegative string tolerance within that scale.');
            }
        }

        return $field;
    }

    private static function delimited(array $config): array
    {
        $config += ['encoding' => 'UTF-8', 'delimiter' => $config['format'] === 'tsv' ? "\t" : ','];
        if (! in_array($config['encoding'], ['UTF-8', 'Windows-1252', 'ISO-8859-1'], true)
            || ! is_string($config['delimiter']) || ! preg_match('/^[\t\x20-\x21\x23-\x7E]$/D', $config['delimiter'])
            || (isset($config['nullMarker']) && ! self::text($config['nullMarker']))) {
            throw new InvalidExport('Invalid encoding, delimiter or null marker.');
        }
        if (isset($config['headers'])) {
            $headers = $config['headers'];
            if (! self::strings($headers) || count($headers) > 1024 || in_array('', array_map('trim', $headers), true)) {
                throw new InvalidExport('Expected a list of unique nonempty headers.');
            }
            foreach ($config['fields'] as $field) {
                if ($field['required'] && ! in_array($field['path'], $headers, true)) {
                    throw new InvalidExport('Required field absent from configured headers.');
                }
            }
        }

        return $config;
    }

    private static function json(array $config): array
    {
        $config += ['items' => ''];
        foreach ([$config['items'], ...array_column($config['fields'], 'path')] as $path) {
            if ($path === '') {
                continue;
            }
            if (! self::text($path)) {
                throw new InvalidExport('Expected a JSON path.');
            }
            foreach (explode('.', $path) as $step) {
                if ($step === '' || strlen($step) > 1024) {
                    throw new InvalidExport('Invalid JSON path step.');
                }
            }
        }

        return $config;
    }

    private static function xml(array $config): array
    {
        $config += ['namespaces' => []];
        if (! self::text($config['items'] ?? null) || ! is_array($config['namespaces'])) {
            throw new InvalidExport('Expected an XML items path and namespace map.');
        }
        foreach ($config['namespaces'] as $prefix => $uri) {
            if (! is_string($prefix) || ! preg_match('/^[\pL_][\pL\pN_-]*$/uD', $prefix)
                || ! self::text($uri) || preg_match('/[\x00-\x20]/', $uri)) {
                throw new InvalidExport('Invalid XML namespace.');
            }
        }
        XmlReader::validatePaths($config);

        return $config;
    }

    private static function options(array $values, array $allowed): void
    {
        if (array_diff(array_keys($values), $allowed) || in_array(null, $values, true)) {
            throw new InvalidExport('Unknown, misplaced or null contract option.');
        }
    }

    private static function strings(mixed $values): bool
    {
        if (! is_array($values) || ! $values || ! array_is_list($values)) {
            return false;
        }
        foreach ($values as $value) {
            if (! self::text($value)) {
                return false;
            }
        }

        return count(array_unique($values)) === count($values);
    }

    private static function text(mixed $value): bool
    {
        return is_string($value) && $value !== '' && preg_match('//u', $value) && ! str_contains($value, "\0");
    }
}
