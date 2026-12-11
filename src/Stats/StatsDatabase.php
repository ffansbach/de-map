<?php

declare(strict_types=1);

namespace FreifunkKarte\Stats;

/**
 * The SQLite file behind the "Statistik" tab in the Docker container. web/lib/log.php reads and adds
 * to it; this class only fills it from an export of the old MySQL table (bin/parser stats:import).
 */
final class StatsDatabase
{
    /** the same table as log::SQLITE_SCHEMA in web/lib/log.php (tests/Web/StatsSqliteTest reads one with the other) */
    public const string SCHEMA = 'CREATE TABLE IF NOT EXISTS log (ID INTEGER PRIMARY KEY AUTOINCREMENT, ts INTEGER NOT NULL, count INTEGER NOT NULL)';

    private function __construct(private readonly \PDO $pdo)
    {
    }

    public static function open(string $file): self
    {
        $directory = dirname($file);

        if (!is_dir($directory)) {
            throw new \RuntimeException('the directory ' . $directory . ' does not exist');
        }

        $pdo = new \PDO('sqlite:' . $file, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 10]);
        $pdo->exec(self::SCHEMA);

        return new self($pdo);
    }

    public function count(): int
    {
        $statement = $this->pdo->query('SELECT COUNT(*) FROM log');

        return $statement === false ? 0 : (int) $statement->fetchColumn();
    }

    /**
     * Writes the rows with their original IDs, all or nothing. Rows already in the table are removed
     * first when $replace is set; without it a table that has rows is left alone.
     *
     * @param list<array{id: int, ts: int, count: int}> $rows
     */
    public function import(array $rows, bool $replace): void
    {
        $this->pdo->beginTransaction();

        try {
            $existing = $this->count();

            if ($existing > 0 && !$replace) {
                throw new \RuntimeException('the table already has ' . $existing . ' rows; --replace removes them first');
            }

            $this->pdo->exec('DELETE FROM log');
            $insert = $this->pdo->prepare('INSERT INTO log (ID, ts, count) VALUES (?, ?, ?)');

            foreach ($rows as $row) {
                $insert->execute([$row['id'], $row['ts'], $row['count']]);
            }

            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();

            throw $e;
        }
    }
}
