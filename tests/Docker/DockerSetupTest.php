<?php

declare(strict_types=1);

namespace FreifunkKarte\Tests\Docker;

use FreifunkKarte\Publish\LocalPublisher;
use FreifunkKarte\Publish\UploadConfig;
use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

/**
 * docker/setup.php (start of the container) and docker/config.php (web/config.php of the image), run
 * as separate PHP processes with the environment Coolify would give them.
 */
final class DockerSetupTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ffk_docker_' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/config', 0777, true);
    }

    protected function tearDown(): void
    {
        $remove = static function (string $path) use (&$remove): void {
            if (is_dir($path) && !is_link($path)) {
                foreach (scandir($path) ?: [] as $entry) {
                    if ($entry !== '.' && $entry !== '..') {
                        $remove($path . '/' . $entry);
                    }
                }

                rmdir($path);
            } else {
                unlink($path);
            }
        };

        $remove($this->directory);
    }

    /**
     * @param array<string, string> $environment
     * @return array{int, string}
     */
    private function php(string $code, array $environment): array
    {
        $process = proc_open(
            [PHP_BINARY, '-n', '-d', 'display_errors=stderr', '-r', $code],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment + ['FFK_DATA_DIR' => $this->directory . '/data', 'FFK_CONFIG_DIR' => $this->directory . '/config', 'PATH' => (string) getenv('PATH')],
        );
        $this->assertIsResource($process);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

        return [proc_close($process), (string) $output];
    }

    /**
     * @param array<string, string> $environment
     * @return array{int, string}
     */
    private function startContainer(array $environment = []): array
    {
        return $this->php('require ' . var_export(dirname(__DIR__, 2) . '/docker/setup.php', true) . ';', $environment);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(string $name): array
    {
        $data = json_decode((string) file_get_contents($this->directory . '/config/' . $name), true);
        $this->assertIsArray($data);

        return $data;
    }

    public function testWithoutAnyVariableTheParserDeliversIntoTheCacheOfTheMap(): void
    {
        [$status, $output] = $this->startContainer();

        $this->assertSame(0, $status, $output);
        $this->assertStringContainsString('admin UI locked', $output);
        $this->assertDirectoryExists($this->directory . '/data/cache');
        $this->assertDirectoryExists($this->directory . '/data/var');
        $upload = $this->json('upload.local.json');
        $this->assertSame([['type' => 'local', 'directory' => $this->directory . '/data/cache', 'required' => true]], $upload['publishers']);
        $this->assertSame('http://127.0.0.1/log_to_db.php?token=' . trim((string) file_get_contents($this->directory . '/data/var/stats-token')), $upload['statsPingUrl'], 'statistics are on by default (SQLite)');
        $this->assertInstanceOf(LocalPublisher::class, UploadConfig::fromJsonFile($this->directory . '/config/upload.local.json')->build(new Client())[0][0]);
        $this->assertSame(['db' => $this->directory . '/data/var/parser.sqlite', 'user' => 'admin'], $this->json('admin.local.json'));
        $this->assertFileDoesNotExist($this->directory . '/config/integrations.local.json');
    }

    public function testStatisticsCanBeSwitchedOff(): void
    {
        [$status, $output] = $this->startContainer(['FFK_STATS' => '0']);

        $this->assertSame(0, $status, $output);
        $this->assertArrayNotHasKey('statsPingUrl', $this->json('upload.local.json'));
        $this->assertSame([], $this->webConfig(['FFK_STATS' => '0'])[2]);
    }

    public function testVariablesReachTheConfigFiles(): void
    {
        [$status, $output] = $this->startContainer([
            'FFK_MAX_SHRINK' => '0',
            'FFK_MIN_ROUTERS' => '500',
            'FFK_ADMIN_PASSWORD_HASH' => password_hash('pw', PASSWORD_DEFAULT),
            'FFK_INTEGRATIONS_JSON' => '{"healthchecks":{"identifier":"abc"}}',
            'FFK_DB_HOST' => 'db',
        ]);

        $this->assertSame(0, $status, $output);
        $upload = $this->json('upload.local.json');
        $this->assertSame(0, $upload['publishers'][0]['maxShrink'], 'JSON writes 0.0 as 0; UploadConfig reads both');
        $this->assertSame(500, $upload['publishers'][0]['minRouters']);
        $token = trim((string) file_get_contents($this->directory . '/data/var/stats-token'));
        $this->assertSame(64, strlen($token));
        $this->assertSame('http://127.0.0.1/log_to_db.php?token=' . $token, $upload['statsPingUrl']);
        $this->assertTrue(password_verify('pw', (string) $this->json('admin.local.json')['passwordHash']));
        $this->assertSame(['healthchecks' => ['identifier' => 'abc']], $this->json('integrations.local.json'));

        $this->startContainer(['FFK_DB_HOST' => 'db']);
        $this->assertSame($token, trim((string) file_get_contents($this->directory . '/data/var/stats-token')), 'the token survives a restart');
        $this->assertFileDoesNotExist($this->directory . '/config/integrations.local.json', 'gone with its variable');
    }

    public function testBrokenValuesStopTheStart(): void
    {
        $this->assertSame(1, $this->startContainer(['FFK_ADMIN_PASSWORD_HASH' => 'plain'])[0]);
        $this->assertSame(1, $this->startContainer(['FFK_INTEGRATIONS_JSON' => '{'])[0]);
        $this->assertSame(1, $this->startContainer(['FFK_MIN_ROUTERS' => 'many'])[0]);
    }

    /**
     * Loads docker/config.php in a child PHP with this environment and returns what it set. The child writes
     * the values into a file, not to stdout, so that nothing the PHP of the host prints gets in the way.
     *
     * @param array<string, string> $environment
     * @return mixed
     */
    private function webConfig(array $environment): mixed
    {
        $file = $this->directory . '/web-config.json';
        @unlink($file);
        $code = 'require ' . var_export(dirname(__DIR__, 2) . '/docker/config.php', true) . ';'
            . ' file_put_contents(' . var_export($file, true) . ', json_encode([$tileServerUrl, $mapInitalView, $dbAccess, $setDataLogPointToken, isset($ffkEnv)]));';

        [$status, $output] = $this->php($code, $environment);
        $this->assertFileExists($file, 'the child PHP stopped (exit ' . $status . '): ' . $output);

        return json_decode((string) file_get_contents($file), true);
    }

    public function testTheWebConfigComesFromTheEnvironment(): void
    {
        $this->assertSame(['https://tile.openstreetmap.de/{z}/{x}/{y}.png', ['latitude' => 51.16, 'longitude' => 10.45, 'zoom' => 6], ['sqlite' => $this->directory . '/data/var/stats.sqlite'], '', false], $this->webConfig([]));

        mkdir($this->directory . '/data/var', 0777, true);
        file_put_contents($this->directory . '/data/var/stats-token', "made-by-setup\n");
        $this->assertSame(
            ['https://t.example/{z}/{x}/{y}.png', ['latitude' => 51.16, 'longitude' => 10.45, 'zoom' => 8], ['host' => 'db', 'db' => 'freifunk_karte', 'user' => 'freifunk_karte', 'pass' => 'pw'], 'made-by-setup', false],
            $this->webConfig(['FFK_TILE_URL' => 'https://t.example/{z}/{x}/{y}.png', 'FFK_MAP_ZOOM' => '8', 'FFK_DB_HOST' => 'db', 'FFK_DB_PASSWORD' => 'pw']),
        );
    }
}
