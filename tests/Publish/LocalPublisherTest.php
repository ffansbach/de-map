<?php

declare(strict_types=1);

namespace FreifunkKarte\Tests\Publish;

use FreifunkKarte\Publish\LocalPublisher;
use FreifunkKarte\Publish\ResultFiles;
use PHPUnit\Framework\TestCase;

final class LocalPublisherTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ffk_local_' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->directory);
    }

    private static function files(int $routers, int $communities = 2): ResultFiles
    {
        return new ResultFiles([
            'result_routers.json' => (string) json_encode(array_fill(0, $routers, ['id' => 'a'])),
            'result_communities.json' => (string) json_encode(array_fill_keys(array_map(static fn (int $i): string => 'c' . $i, range(1, $communities)), ['name' => 'C'])),
            'result_metacommunities.json' => '{}',
        ]);
    }

    private function publisher(float $maxShrink = 0.5): LocalPublisher
    {
        return new LocalPublisher($this->directory, 2, 3, $maxShrink);
    }

    public function testTheFilesArePutInPlaceWithoutLeftovers(): void
    {
        $result = $this->publisher()->publish(self::files(4));

        $this->assertTrue($result->ok, $result->message);
        $this->assertSame('3 files, 4 nodes, 2 communities', $result->message);
        $this->assertCount(4, (array) json_decode((string) file_get_contents($this->directory . '/result_routers.json')));
        $this->assertSame('{}', file_get_contents($this->directory . '/result_metacommunities.json'));
        $this->assertSame([], glob($this->directory . '/*.staging'));
    }

    public function testAnImplausiblySmallResultIsRefusedAndTheOldFilesStay(): void
    {
        file_put_contents($this->directory . '/result_routers.json', 'old');

        $result = $this->publisher()->publish(self::files(2));

        $this->assertFalse($result->ok);
        $this->assertSame('implausibly small (2 nodes, 2 communities)', $result->message);
        $this->assertSame('old', file_get_contents($this->directory . '/result_routers.json'));
    }

    public function testAResultThatLostMoreThanHalfOfTheNodesIsRefused(): void
    {
        $this->assertTrue($this->publisher()->publish(self::files(10))->ok);

        $result = $this->publisher()->publish(self::files(4));

        $this->assertFalse($result->ok);
        $this->assertSame('4 nodes where there are 10 now: refused', $result->message);
        $this->assertTrue($this->publisher(maxShrink: 0)->publish(self::files(4))->ok, 'maxShrink 0 switches the check off');
    }

    public function testBrokenJsonIsRefused(): void
    {
        $files = new ResultFiles(['result_routers.json' => '[', 'result_communities.json' => '{}']);

        $this->assertSame('result_routers.json is not valid JSON', $this->publisher()->publish($files)->message);
    }

    public function testAMissingDirectoryIsAFailureNotAnException(): void
    {
        $result = (new LocalPublisher($this->directory . '/nope'))->publish(self::files(4));

        $this->assertFalse($result->ok);
        $this->assertStringContainsString('is no writable directory', $result->message);
    }
}
