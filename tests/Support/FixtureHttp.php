<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Tests\Support;

use WpPhpFloorMonitor\Http;

/**
 * Serves recorded responses instead of calling the network, for tests.
 */
final class FixtureHttp extends Http
{
    /** @param array<string, string|null> $responses URL => file path (null = unreachable) */
    public function __construct(private array $responses)
    {
        parent::__construct('fixture', 1, 0, 0);
    }

    protected function once(string $url): array
    {
        $file = $this->responses[$url] ?? null;
        if ($file === null || !is_file($file)) {
            return ['status' => 0, 'body' => '', 'error' => 'fixture: unreachable'];
        }
        return ['status' => 200, 'body' => (string) file_get_contents($file), 'error' => null];
    }
}
