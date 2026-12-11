<?php

declare(strict_types=1);

namespace FreifunkKarte\Publish;

use RuntimeException;
use Throwable;

/**
 * For a parser that runs next to the map (one Docker container): puts the result files straight into
 * the directory the map reads, with the checks web/upload.php makes before it installs an upload.
 * Every file is written next to its place first and then renamed over the old one.
 */
final class LocalPublisher implements Publisher
{
    /**
     * @param string $directory the cache/ directory of the web part
     * @param float $maxShrink refuse fewer nodes than this share of the nodes there are now (0 = no check)
     */
    public function __construct(
        private readonly string $directory,
        private readonly int $minCommunities = 10,
        private readonly int $minRouters = 1000,
        private readonly float $maxShrink = 0.5,
    ) {
    }

    public function name(): string
    {
        return 'local ' . $this->directory;
    }

    public function publish(ResultFiles $files): PublishResult
    {
        $started = microtime(true);
        $staged = [];

        try {
            $counts = $this->check($files);
            $directory = rtrim($this->directory, '/');

            foreach ($files->files as $name => $content) {
                $staging = $directory . '/' . $name . '.' . bin2hex(random_bytes(4)) . '.staging';

                if (@file_put_contents($staging, $content, LOCK_EX) === false) {
                    @unlink($staging);

                    throw new RuntimeException('cannot write ' . $staging);
                }

                $staged[$name] = $staging;
            }

            foreach ($staged as $name => $staging) {
                if (!@rename($staging, $directory . '/' . $name)) {
                    throw new RuntimeException('cannot replace ' . $name);
                }

                unset($staged[$name]);
            }
        } catch (Throwable $e) {
            foreach ($staged as $staging) {
                @unlink($staging);
            }

            return new PublishResult($this->name(), false, $e->getMessage(), microtime(true) - $started);
        }

        return new PublishResult(
            $this->name(),
            true,
            sprintf('%d files, %d nodes, %d communities', count($files->files), $counts[0], $counts[1]),
            microtime(true) - $started,
            $files->size(),
        );
    }

    /**
     * @return array{int, int} nodes and communities
     */
    private function check(ResultFiles $files): array
    {
        if (!is_dir($this->directory) || !is_writable($this->directory)) {
            throw new RuntimeException($this->directory . ' is no writable directory');
        }

        $counts = [];

        foreach ($files->files as $name => $content) {
            $data = json_decode($content, true);

            if (!is_array($data)) {
                throw new RuntimeException($name . ' is not valid JSON');
            }

            $counts[$name] = count($data);
        }

        foreach (ResultFiles::REQUIRED as $name) {
            if (!isset($counts[$name])) {
                throw new RuntimeException($name . ' is missing');
            }
        }

        $routers = $counts['result_routers.json'];
        $communities = $counts['result_communities.json'];

        if ($routers < $this->minRouters || $communities < $this->minCommunities) {
            throw new RuntimeException(sprintf('implausibly small (%d nodes, %d communities)', $routers, $communities));
        }

        $before = $this->currentRouters();

        if ($before > 0 && $this->maxShrink > 0 && $routers < $before * $this->maxShrink) {
            throw new RuntimeException(sprintf('%d nodes where there are %d now: refused', $routers, $before));
        }

        return [$routers, $communities];
    }

    private function currentRouters(): int
    {
        $file = rtrim($this->directory, '/') . '/result_routers.json';

        if (!is_file($file)) {
            return 0;
        }

        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data) ? count($data) : 0;
    }
}
