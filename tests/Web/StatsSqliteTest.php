<?php

declare(strict_types=1);

namespace FreifunkKarte\Tests\Web;

use FreifunkKarte\Stats\LogDump;
use FreifunkKarte\Stats\StatsDatabase;
use PHPUnit\Framework\TestCase;

/**
 * The statistics in SQLite (Docker container): filled by stats:import, read by web/lib/log.php, written by
 * log_to_db.php and shown by fetch.php. The reference is the chart of the old web host (MySQL) on the day of
 * the export: tests/fixtures/stats/production-chart.json; log-dump.sql holds the rows that decide it.
 */
final class StatsSqliteTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 2) . '/web/lib/log.php';
        $this->directory = sys_get_temp_dir() . '/ffk_stats_sqlite_' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/lib', 0777, true);
        mkdir($this->directory . '/cache');
        mkdir($this->directory . '/templates');
    }

    protected function tearDown(): void
    {
        foreach (['lib', 'cache', 'templates', ''] as $sub) {
            foreach (glob($this->directory . ($sub !== '' ? '/' . $sub : '') . '/*') ?: [] as $file) {
                is_file($file) ? unlink($file) : null;
            }

            @rmdir($this->directory . ($sub !== '' ? '/' . $sub : ''));
        }
    }

    private function importFixture(): string
    {
        $db = $this->directory . '/stats.sqlite';
        StatsDatabase::open($db)->import(LogDump::parseFile(dirname(__DIR__) . '/fixtures/stats/log-dump.sql'), false);

        return $db;
    }

    /**
     * @return array{dataMin: list<array{int, string}>, dataMax: list<array{int, string}>}
     */
    private function productionChart(): array
    {
        /** @var array{dataMin: list<array{int, string}>, dataMax: list<array{int, string}>} */
        return json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/stats/production-chart.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<int, array<int, int>>
     */
    private function rows(string $db, string $sql): array
    {
        $statement = (new \PDO('sqlite:' . $db))->query($sql);
        $this->assertNotFalse($statement);

        return array_map(static fn (array $row): array => array_map('intval', $row), $statement->fetchAll(\PDO::FETCH_NUM));
    }

    public function testBothSidesCreateTheSameTable(): void
    {
        $this->assertSame(StatsDatabase::SCHEMA, \log::SQLITE_SCHEMA);
    }

    public function testTheWeeksAreThoseOfTheOldWebHost(): void
    {
        $log = \log::connect(['sqlite' => $this->importFixture()]);
        $this->assertNotNull($log);
        $weeks = $log->get();

        $chart = $this->productionChart();
        $this->assertCount(521, $weeks);
        $this->assertSame($chart['dataMin'], array_map(static fn (array $week): array => [$week['ts'], $week['min']], $weeks));
        $this->assertSame($chart['dataMax'], array_map(static fn (array $week): array => [$week['ts'], $week['max']], $weeks));
    }

    /**
     * @param array<string, mixed> $dbAccess
     */
    private function writeWebPart(array $dbAccess): void
    {
        $web = dirname(__DIR__, 2) . '/web';

        foreach (['log_to_db.php', 'fetch.php', 'lib/log.php', 'templates/stats.tpl'] as $file) {
            copy($web . '/' . $file, $this->directory . '/' . $file);
        }

        file_put_contents($this->directory . '/config.php', "<?php\n\$setDataLogPointToken = 'secret-token';\n\$dbAccess = " . var_export($dbAccess, true) . ";\n");
        file_put_contents($this->directory . '/cache/result_routers.json', (string) json_encode(array_fill(0, 1500, ['id' => 'x'])));
    }

    /**
     * Runs a script of the web part like the web server would, with these request parameters.
     *
     * @param array<string, string> $request
     * @return array{string, string} output, error log
     */
    private function request(string $script, array $request): array
    {
        file_put_contents($this->directory . '/request.php', '<?php $_REQUEST = ' . var_export($request, true) . ';');
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . $this->directory . '/error.log', '-d', 'auto_prepend_file=' . $this->directory . '/request.php', $this->directory . '/' . $script],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            $this->directory,
        );
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return [$output, is_file($this->directory . '/error.log') ? (string) file_get_contents($this->directory . '/error.log') : ''];
    }

    public function testLogToDbAddsARowAfterTheImportedOnes(): void
    {
        $db = $this->importFixture();
        $this->writeWebPart(['sqlite' => $db]);

        [$output] = $this->request('log_to_db.php', ['token' => 'secret-token']);
        $this->assertSame('', $output);
        $this->request('log_to_db.php', ['token' => 'wrong']);

        $rows = $this->rows($db, 'SELECT ID, ts, count FROM log WHERE ID > 65704');
        $this->assertCount(1, $rows, 'one row, only with the right token');
        $this->assertSame(65705, $rows[0][0], 'the IDs go on after the imported ones');
        $this->assertEqualsWithDelta(time(), $rows[0][1], 60);
        $this->assertSame(1500, $rows[0][2]);
    }

    public function testLogToDbCreatesTheDatabaseOnTheFirstCount(): void
    {
        $this->writeWebPart(['sqlite' => $this->directory . '/new.sqlite']);

        $this->request('log_to_db.php', ['token' => 'secret-token']);

        $this->assertSame([[1, 1500]], $this->rows($this->directory . '/new.sqlite', 'SELECT ID, count FROM log'));
    }

    public function testADatabaseThatDoesNotOpenIsReportedWithoutThePath(): void
    {
        $this->writeWebPart(['sqlite' => $this->directory . '/missing-dir/stats.sqlite']);

        [$output, $errors] = $this->request('log_to_db.php', ['token' => 'secret-token']);

        $this->assertSame('database not available', $output);
        $this->assertStringContainsString('cannot open the SQLite database ' . $this->directory . '/missing-dir/stats.sqlite', $errors);
    }

    public function testTheStatsTabShowsTheChartFromSqlite(): void
    {
        $this->writeWebPart(['sqlite' => $this->importFixture()]);

        [$output] = $this->request('fetch.php', ['content' => 'stats']);

        $chart = $this->productionChart();
        $this->assertStringContainsString('data: ' . json_encode($chart['dataMin']) . ',', $output);
        $this->assertStringContainsString('data: ' . json_encode($chart['dataMax']) . ',', $output);
    }

    public function testWithoutADatabaseTheStatsTabIsEmptyNotAnError(): void
    {
        $this->writeWebPart([]);

        [$output, $errors] = $this->request('fetch.php', ['content' => 'stats']);

        $this->assertStringContainsString('data: [],', $output, 'an empty chart instead of a broken page');
        $this->assertSame('', $errors);
    }
}
