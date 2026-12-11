<?php

declare(strict_types=1);

namespace FreifunkKarte\Tests\Stats;

use FreifunkKarte\Stats\LogDump;
use PHPUnit\Framework\TestCase;

final class LogDumpTest extends TestCase
{
    private function dump(string $inserts): string
    {
        return "-- phpMyAdmin SQL Dump\nSET time_zone = \"+00:00\";\n\nCREATE TABLE `log` (\n  `ID` int UNSIGNED NOT NULL\n);\n\n" . $inserts . "\n--\n-- Indizes\nALTER TABLE `log`\n  ADD UNIQUE KEY `ID` (`ID`);\nCOMMIT;\n";
    }

    public function testReadsTheRowsOfAllInsertsAsUtc(): void
    {
        $rows = LogDump::parse($this->dump(
            "INSERT INTO `log` (`ID`, `ts`, `count`) VALUES\n(1, '2015-02-09 21:01:42', 9199),\n(2, '2015-02-09 22:00:36', 0);\n"
            . "INSERT INTO `log` (`ID`, `ts`, `count`) VALUES\r\n(7, '2016-10-30 00:55:02', 37266);\n",
        ));

        $this->assertSame([
            ['id' => 1, 'ts' => 1423515702, 'count' => 9199],
            ['id' => 2, 'ts' => 1423519236, 'count' => 0],
            ['id' => 7, 'ts' => 1477788902, 'count' => 37266],
        ], $rows);
    }

    public function testTheFixtureFromTheWebHostIsReadable(): void
    {
        $rows = LogDump::parseFile(dirname(__DIR__) . '/fixtures/stats/log-dump.sql');

        $this->assertCount(1771, $rows);
        $this->assertSame(['id' => 1, 'ts' => 1423515702, 'count' => 9199], $rows[0]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function brokenDumps(): iterable
    {
        $insert = "INSERT INTO `log` (`ID`, `ts`, `count`) VALUES\n";

        yield 'CSV or other export' => ["ID;ts;count\n1;2015-02-09 22:01:42;9199\n", 'SET time_zone'];
        yield 'no rows' => ["SET time_zone = \"+00:00\";\nCREATE TABLE `log` (`ID` int);\n", 'no rows'];
        yield 'broken row' => ["SET time_zone = \"+00:00\";\n" . $insert . "(1, '2015-02-09 21:01:42', 9199),\n(2, NULL, 5);\n", 'line 4'];
        yield 'same ID twice' => ["SET time_zone = \"+00:00\";\n" . $insert . "(1, '2015-02-09 21:01:42', 9199),\n(1, '2015-02-09 22:01:42', 9199);\n", 'ID 1 appears twice'];
        yield 'cut off' => ["SET time_zone = \"+00:00\";\n" . $insert . "(1, '2015-02-09 21:01:42', 9199),\n", 'ends inside'];
        yield 'no such day' => ["SET time_zone = \"+00:00\";\n" . $insert . "(1, '2015-02-30 21:01:42', 9199);\n", 'no valid time'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('brokenDumps')]
    public function testRefusesWhatIsNoCompleteSqlExport(string $sql, string $reason): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($reason);

        LogDump::parse($sql);
    }
}
