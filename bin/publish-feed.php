#!/usr/bin/env php
<?php

/**
 * Publishes the shared history feed (history.json on the feed branch).
 * Run weekly by .github/workflows/publish-feed.yml.
 *
 * Environment: GH_TOKEN, GITHUB_REPOSITORY, optional FEED_BRANCH (default monitor-data),
 * optional FEED_APP ("true" when GH_TOKEN is the feed app's token, "false" when it's
 * the workflow's own; only used to explain a refused push).
 */

declare(strict_types=1);

use WpPhpFloorMonitor\FeedPublisher;
use WpPhpFloorMonitor\GitHub;
use WpPhpFloorMonitor\Http;
use WpPhpFloorMonitor\WordPressOrg;

require __DIR__ . '/autoload.php';

$env = fn(string $name, string $default = ''): string => ($v = getenv($name)) === false || $v === '' ? $default : $v;
$repo = $env('GITHUB_REPOSITORY');

try {
    $publisher = new FeedPublisher(
        new WordPressOrg(new Http("wp-php-floor-monitor-feed/1 (+https://github.com/{$repo})")),
        new GitHub($repo, false, $env('GH_TOKEN'), $env('GITHUB_API_URL', 'https://api.github.com')),
        $env('FEED_BRANCH', 'monitor-data'),
        match ($env('FEED_APP')) {
            'true' => true,
            'false' => false,
            default => null,
        },
    );
    $result = $publisher->run(new DateTimeImmutable('now', new DateTimeZone('UTC')));
} catch (Throwable $e) {
    $result = ['exit' => 1, 'message' => $e::class . ': ' . $e->getMessage()];
}
fwrite(STDOUT, ($result['exit'] === 0 ? '' : '::error::') . str_replace(["\r", "\n"], ' ', $result['message']) . "\n");
exit($result['exit']);
