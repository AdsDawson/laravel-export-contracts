<?php

declare(strict_types=1);

namespace DawsonyWeb\ExportContracts;

use PDO;
use PDOStatement;

/** @internal Local, temporary SQLite database. No application DB connection. */
final class RowIndex
{
    private readonly PDO $db;

    private readonly PDOStatement $put;

    private readonly PDOStatement $get;

    private readonly PDOStatement $mark;

    public function __construct()
    {
        // An empty SQLite filename creates a private, automatically deleted DB.
        $this->db = new PDO('sqlite:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA cache_size = -2048');
        $this->db->exec('PRAGMA journal_mode = OFF');
        $this->db->exec('CREATE TABLE records (pos INTEGER PRIMARY KEY, id TEXT UNIQUE, payload TEXT, seen INTEGER DEFAULT 0)');
        $this->put = $this->db->prepare('INSERT OR IGNORE INTO records (pos, id, payload, seen) VALUES (?, ?, ?, ?)');
        $this->get = $this->db->prepare('SELECT pos, payload, seen FROM records WHERE id = ?');
        $this->mark = $this->db->prepare('UPDATE records SET seen = 1 WHERE pos = ?');
    }

    public function approveRow(int $position, #[\SensitiveParameter] string $id, #[\SensitiveParameter] array $cells): void
    {
        $this->put->execute([$position, $id, json_encode($cells, JSON_THROW_ON_ERROR), 0]);
        if (! $this->put->rowCount()) {
            throw new InvalidExport("Duplicate identity in baseline record $position.");
        }
    }

    /** @return array{int, array}|null */
    public function matchRow(int $position, #[\SensitiveParameter] string $id): ?array
    {
        $this->get->execute([$id]);
        $record = $this->get->fetch(PDO::FETCH_ASSOC);
        $this->get->closeCursor();
        if (! $record) {
            // Negative positions reserve identities of additions for duplicate detection.
            $this->put->execute([-$position, $id, null, 1]);

            return null;
        }
        if ($record['seen']) {
            throw new InvalidExport("Duplicate identity in actual record $position.");
        }
        $this->mark->execute([$record['pos']]);

        return [(int) $record['pos'], json_decode($record['payload'], true, flags: JSON_THROW_ON_ERROR)];
    }

    public function missing(): iterable
    {
        $query = $this->db->query('SELECT pos FROM records WHERE seen = 0 ORDER BY pos');
        while (($position = $query->fetchColumn()) !== false) {
            yield (int) $position;
        }
    }
}
