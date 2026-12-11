<?php

declare(strict_types=1);

namespace FreifunkKarte\Tests\Command;

use FreifunkKarte\Command\StatsImportCommand;
use FreifunkKarte\Stats\StatsDatabase;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class StatsImportCommandTest extends TestCase
{
    private const string FIXTURE = __DIR__ . '/../fixtures/stats/log-dump.sql';

    private string $directory;
    private string $db;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ffk_stats_import_' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        $this->db = $this->directory . '/stats.sqlite';
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->directory);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function import(array $input): CommandTester
    {
        $tester = new CommandTester(new StatsImportCommand());
        $tester->execute($input + ['--db' => $this->db]);

        return $tester;
    }

    public function testImportsTheExportWithItsIds(): void
    {
        $tester = $this->import(['--from' => self::FIXTURE]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('Imported 1771 rows (2015-02-09 21:01 to 2026-12-11 16:00 UTC)', $tester->getDisplay());
        $statement = (new \PDO('sqlite:' . $this->db))->query('SELECT ID, ts, count FROM log ORDER BY ID DESC LIMIT 1');
        $this->assertNotFalse($statement);
        $this->assertSame([65704, 1797004837, 25282], array_map('intval', (array) $statement->fetch(\PDO::FETCH_NUM)), 'the last row of the export, as UTC');
    }

    public function testRefusesATableWithRowsUnlessReplace(): void
    {
        StatsDatabase::open($this->db)->import([['id' => 1, 'ts' => 1, 'count' => 6000], ['id' => 99999, 'ts' => 2, 'count' => 6000]], false);

        $refused = $this->import(['--from' => self::FIXTURE]);
        $this->assertSame(Command::FAILURE, $refused->getStatusCode());
        $this->assertStringContainsString('already has 2 rows', $refused->getDisplay());
        $this->assertSame(2, StatsDatabase::open($this->db)->count(), 'nothing changed');

        $this->assertSame(Command::SUCCESS, $this->import(['--from' => self::FIXTURE, '--replace' => true])->getStatusCode());
        $this->assertSame(1771, StatsDatabase::open($this->db)->count(), 'the old rows are gone');
    }

    public function testABrokenExportChangesNothing(): void
    {
        file_put_contents($this->directory . '/broken.sql', "SET time_zone = \"+00:00\";\nINSERT INTO `log` (`ID`, `ts`, `count`) VALUES\n(1, '2015-02-09 21:01:42', 9199),\n");
        StatsDatabase::open($this->db)->import([['id' => 5, 'ts' => 1, 'count' => 6000]], false);

        $tester = $this->import(['--from' => $this->directory . '/broken.sql', '--replace' => true]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('ends inside', $tester->getDisplay());
        $this->assertSame(1, StatsDatabase::open($this->db)->count());
    }

    public function testNeedsAFile(): void
    {
        $this->assertSame(Command::INVALID, $this->import([])->getStatusCode());
        $missing = $this->import(['--from' => $this->directory . '/nope.sql']);
        $this->assertSame(Command::FAILURE, $missing->getStatusCode());
        $this->assertStringContainsString('cannot read', $missing->getDisplay());
    }
}
