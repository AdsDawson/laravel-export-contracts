<?php

declare(strict_types=1);

namespace DawsonyWeb\ExportContracts;

use DawsonyWeb\ExportContracts\Reader\JsonReader;
use JsonException;
use PDOException;

final readonly class ExportContract
{
    private function __construct(private array $config) {}

    public static function fromArray(array $config): self
    {
        return new self(Definition::validate($config));
    }

    public static function fromFile(string $path): self
    {
        if (! self::local($path) || ! @is_file($path)) {
            throw new InvalidExport('Expected a local JSON contract.');
        }
        $json = @file_get_contents($path, false, null, 0, 262145);
        if ($json === false || strlen($json) > 262144) {
            throw new InvalidExport('Unreadable contract or larger than 256 KiB.');
        }
        if (str_starts_with($json, "\xEF\xBB\xBF")) {
            $json = substr($json, 3);
        }
        try {
            $config = json_decode($json, false, 16, JSON_THROW_ON_ERROR);
            JsonReader::checkKeys($json);
        } catch (JsonException|InvalidExport) {
            throw new InvalidExport('Invalid contract JSON or duplicate key.');
        }
        if (! is_object($config) || ! is_object($config->fields ?? null)) {
            throw new InvalidExport('Expected a contract object with a fields map.');
        }
        $fields = [];
        foreach ($config->fields as $name => $field) {
            if (! is_object($field)) {
                throw new InvalidExport('Expected a field rule object.');
            }
            $fields[$name] = (array) $field;
        }
        $config->fields = $fields;
        if (isset($config->namespaces)) {
            if (! is_object($config->namespaces)) {
                throw new InvalidExport('Expected a namespace map.');
            }
            $config->namespaces = (array) $config->namespaces;
        }

        return self::fromArray((array) $config);
    }

    public function compare(string $baseline, string $actual): Report
    {
        try {
            return (new Comparison($this->config))->run($baseline, $actual);
        } catch (PDOException) {
            throw new InvalidExport('Cannot use the temporary SQLite index. Check disk space and permissions.');
        }
    }

    public function compareContent(string $baseline, #[\SensitiveParameter] string $actualBytes): Report
    {
        $file = @tempnam(sys_get_temp_dir(), 'export-');
        if ($file === false) {
            throw new InvalidExport('Cannot create a temporary file.');
        }
        try {
            if (@file_put_contents($file, $actualBytes) !== strlen($actualBytes)) {
                throw new InvalidExport('Cannot write a temporary file.');
            }

            return $this->compare($baseline, $file);
        } finally {
            @unlink($file);
        }
    }

    /** Explicit local approval only. The normal comparison path never writes a baseline. */
    public function approveLocally(string $candidate, string $baseline): void
    {
        if (PHP_SAPI !== 'cli' || getenv('CI') !== false || ! self::local($baseline) || ! self::local($candidate)
            || ! @is_file($candidate) || @is_link($baseline) || ! @is_dir(dirname($baseline))) {
            throw new InvalidExport('Approval requires local CLI files, an existing directory and CI unset.');
        }

        $stage = @tempnam(dirname($baseline), '.review-');
        if ($stage === false) {
            throw new InvalidExport('Cannot create approval staging file.');
        }
        try {
            if (dirname($stage) !== realpath(dirname($baseline)) || ! @copy($candidate, $stage)) {
                throw new InvalidExport('Cannot stage candidate for approval.');
            }
            if (! $this->compare($stage, $stage)->passed() || ! @rename($stage, $baseline)) {
                throw new InvalidExport('Cannot approve this export.');
            }
        } finally {
            if (is_file($stage)) {
                @unlink($stage);
            }
        }
    }

    private static function local(string $path): bool
    {
        return $path !== '' && ! str_contains($path, "\0") && ! str_contains($path, '://');
    }
}
