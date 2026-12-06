<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * Serves recorded responses instead of calling the network.
 * Used by tests and by the action's own dry-run workflow.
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

    /** Map the standard endpoints to files in a fixture directory. */
    public static function fromDirectory(string $dir, string $feedUrl): self
    {
        $dir = rtrim($dir, '/');
        return new self([
            WordPressOrg::STATS_URL => $dir . '/stats-php.json',
            WordPressOrg::CORE_URL => $dir . '/version-check.json',
            $feedUrl => is_file($dir . '/history-feed.json') ? $dir . '/history-feed.json' : null,
        ]);
    }
}
