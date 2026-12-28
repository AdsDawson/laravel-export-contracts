<?php

declare(strict_types=1);

namespace DawsonyWeb\ExportContracts;

use JsonSerializable;

/** Contains only logical field names, one-based record numbers, states and totals. */
final class Report implements JsonSerializable
{
    private array $counts = [];

    private array $issues = [];

    /** @internal */
    public function __construct(private readonly int $limit) {}

    /** @internal */
    public function add(string $kind, ?int $baseline = null, ?int $actual = null, ?string $field = null, ?string $before = null, ?string $after = null): void
    {
        $this->counts[$kind] = ($this->counts[$kind] ?? 0) + 1;
        if (count($this->issues) < $this->limit) {
            $this->issues[] = array_filter(
                compact('kind', 'baseline', 'actual', 'field', 'before', 'after'),
                static fn ($value) => $value !== null,
            );
        }
    }

    public function passed(): bool
    {
        return $this->counts === [];
    }

    public function toArray(): array
    {
        return [
            'version' => 1,
            'status' => $this->passed() ? 'pass' : 'diff',
            'counts' => $this->counts,
            'issues' => $this->issues,
            'omitted' => array_sum($this->counts) - count($this->issues),
        ];
    }

    public function jsonSerialize(): array
    {
        $result = $this->toArray();
        $result['counts'] = (object) $this->counts;

        return $result;
    }

    public function summary(): string
    {
        if ($this->passed()) {
            return 'Export matches the approved baseline.';
        }
        $count = array_sum($this->counts);
        $lines = [sprintf('Export differs (%d %s)', $count, $count === 1 ? 'issue' : 'issues')];
        foreach ($this->issues as $issue) {
            $line = '  '.$issue['kind'];
            foreach (['field', 'baseline', 'actual'] as $key) {
                if (isset($issue[$key])) {
                    $line .= ' '.$key.'='.$issue[$key];
                }
            }
            if (isset($issue['before'], $issue['after']) && $issue['before'] !== $issue['after']) {
                $line .= ' ('.$issue['before'].' -> '.$issue['after'].')';
            }
            $lines[] = $line;
        }
        if ($omitted = $this->toArray()['omitted']) {
            $lines[] = '  ... '.$omitted.' more';
        }

        return implode("\n", $lines);
    }
}
