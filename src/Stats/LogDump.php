<?php

declare(strict_types=1);

namespace FreifunkKarte\Stats;

/**
 * The rows of the statistics table `log` from a phpMyAdmin SQL export of the old web host's MySQL
 * database. Only that export is read: it states its time zone (UTC), while the CSV export has local
 * times that are ambiguous in the hour that repeats when summer time ends.
 */
final class LogDump
{
    private const string INSERT = 'INSERT INTO `log` (`ID`, `ts`, `count`) VALUES';
    private const string ROW = "/^\\((\\d+), '(\\d{4}-\\d\\d-\\d\\d \\d\\d:\\d\\d:\\d\\d)', (\\d+)\\)([,;])$/";

    /**
     * @return non-empty-list<array{id: int, ts: int, count: int}> in the order of the file
     */
    public static function parseFile(string $file): array
    {
        $sql = @file_get_contents($file);

        if ($sql === false) {
            throw new \RuntimeException('cannot read ' . $file);
        }

        return self::parse($sql);
    }

    /**
     * @return non-empty-list<array{id: int, ts: int, count: int}> in the order of the file
     */
    public static function parse(string $sql): array
    {
        if (!str_contains($sql, 'SET time_zone = "+00:00";')) {
            throw new \RuntimeException('not a phpMyAdmin SQL export in UTC (the line SET time_zone = "+00:00"; is missing); export the table log as SQL');
        }

        $utc = new \DateTimeZone('UTC');
        $rows = [];
        $seen = [];
        $inInsert = false;

        foreach (preg_split('/\r?\n/', $sql) ?: [] as $number => $line) {
            $line = trim($line);

            if (!$inInsert) {
                $inInsert = $line === self::INSERT;

                continue;
            }

            if ($line === '') {
                throw new \RuntimeException('the INSERT before line ' . ($number + 1) . ' ends inside, without its ";" (file cut off?)');
            }

            if (preg_match(self::ROW, $line, $match) !== 1) {
                throw new \RuntimeException('line ' . ($number + 1) . ' is no row of the table log: ' . substr($line, 0, 80));
            }

            $id = (int) $match[1];

            if (isset($seen[$id])) {
                throw new \RuntimeException('ID ' . $id . ' appears twice (line ' . ($number + 1) . ')');
            }

            $seen[$id] = true;
            $time = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $match[2], $utc);

            if ($time === false || $time->format('Y-m-d H:i:s') !== $match[2]) {
                throw new \RuntimeException('line ' . ($number + 1) . ' has no valid time: ' . $match[2]);
            }

            $rows[] = ['id' => $id, 'ts' => $time->getTimestamp(), 'count' => (int) $match[3]];
            $inInsert = $match[4] === ',';
        }

        if ($inInsert) {
            throw new \RuntimeException('the file ends inside an INSERT (cut off?)');
        }

        if ($rows === []) {
            throw new \RuntimeException('no rows of the table log found (expected: ' . self::INSERT . ')');
        }

        return $rows;
    }
}
