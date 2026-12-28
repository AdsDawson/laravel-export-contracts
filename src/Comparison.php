<?php

declare(strict_types=1);

namespace DawsonyWeb\ExportContracts;

use DawsonyWeb\ExportContracts\Reader\DelimitedReader;
use DawsonyWeb\ExportContracts\Reader\JsonReader;
use DawsonyWeb\ExportContracts\Reader\XmlReader;

/** @internal One comparison owns one index. No state is retained by ExportContract. */
final class Comparison
{
    private readonly Report $report;

    private readonly RowIndex $index;

    private array $missingColumns = [];

    public function __construct(private readonly array $config)
    {
        $this->report = new Report($config['maxIssues']);
        $this->index = new RowIndex;
    }

    public function run(string $baseline, string $actual): Report
    {
        $this->read($baseline, true);
        $this->read($actual, false);
        if (! $this->missingKeyColumn()) {
            foreach ($this->index->missing() as $position) {
                $this->report->add('row_missing', baseline: $position);
            }
        }

        return $this->report;
    }

    private function read(string $file, bool $baseline): void
    {
        $header = in_array($this->config['format'], ['csv', 'tsv'], true);
        $rows = match ($this->config['format']) {
            'xml' => XmlReader::rows($file, $this->config),
            'json' => JsonReader::rows($file, $this->config),
            default => DelimitedReader::rows($file, $this->config),
        };
        $position = 0;
        $canMatch = true;
        foreach ($rows as $row) {
            if ($header) {
                $this->headers($row, $baseline);
                $header = false;
                $canMatch = ! $this->missingKeyColumn();

                continue;
            }
            if (! $canMatch) {
                continue; // Keep parsing for malformed input even when identity cannot be resolved.
            }
            $position++;
            $cells = [];
            foreach ($this->config['fields'] as $name => $rule) {
                $cells[$name] = Field::cell($row, $rule['path']);
            }
            $identity = [];
            foreach ($this->config['key'] as $name) {
                if (! Field::valid($cells[$name], $this->config['fields'][$name])) {
                    $side = $baseline ? 'baseline' : 'actual';
                    throw new InvalidExport("Invalid identity in $side record $position ($name).");
                }
                $identity[] = $cells[$name];
            }
            // Typed tuple encoding avoids numeric key coercion and composite separator collisions.
            $id = json_encode($identity, JSON_THROW_ON_ERROR);
            if ($baseline) {
                foreach ($this->config['fields'] as $name => $rule) {
                    if (! Field::valid($cells[$name], $rule)) {
                        throw new InvalidExport("Invalid baseline record $position ($name).");
                    }
                }
                $this->index->approveRow($position, $id, $cells);
            } else {
                $this->compareRow($position, $cells, $this->index->matchRow($position, $id));
            }
        }
    }

    private function headers(#[\SensitiveParameter] array $headers, bool $baseline): void
    {
        if (isset($this->config['headers']) && $headers !== $this->config['headers']) {
            if ($baseline) {
                throw new InvalidExport('Baseline headers do not match the contract.');
            }
            $this->report->add('headers_changed');
        }
        foreach ($this->config['fields'] as $name => $rule) {
            if ($rule['required'] && ! in_array($rule['path'], $headers, true)) {
                if ($baseline) {
                    throw new InvalidExport("Missing baseline column ($name).");
                }
                $this->missingColumns[$name] = true;
                $this->report->add('column_missing', field: $name);
            }
        }
    }

    private function missingKeyColumn(): bool
    {
        return (bool) array_intersect($this->config['key'], array_keys($this->missingColumns));
    }

    private function compareRow(int $position, #[\SensitiveParameter] array $cells, #[\SensitiveParameter] ?array $match): void
    {
        [$original, $approved] = $match ?? [null, null];
        if ($original === null) {
            $this->report->add('row_added', actual: $position);
        } elseif ($this->config['ordered'] && $position !== $original) {
            $this->report->add('row_moved', $original, $position);
        }

        foreach ($this->config['fields'] as $name => $rule) {
            if (isset($this->missingColumns[$name])) {
                continue;
            }
            $current = $cells[$name];
            $before = $approved[$name][0] ?? null;
            $after = $current[0];
            if (! Field::valid($current, $rule)) {
                $kind = $after === 'absent' ? 'field_missing' : 'field_invalid';
            } elseif ($original !== null && ! Field::equal($approved[$name], $current, $rule)) {
                $kind = match (true) {
                    $before === 'absent' => 'field_added',
                    $after === 'absent' => 'field_removed',
                    default => 'field_changed',
                };
            } else {
                continue;
            }
            $this->report->add($kind, $original, $position, $name, $before, $after);
        }
    }
}
