#!/usr/bin/env php
<?php

/**
 * Entry point for the WordPress PHP floor monitor action.
 *
 * Inputs and context arrive only through environment variables (set with env:
 * in action.yml), never through ${{ }} expressions inside the script.
 */

declare(strict_types=1);

use WpPhpFloorMonitor\Config;
use WpPhpFloorMonitor\ConfigException;
use WpPhpFloorMonitor\FixtureHttp;
use WpPhpFloorMonitor\FloorSources;
use WpPhpFloorMonitor\GitHub;
use WpPhpFloorMonitor\GitHubException;
use WpPhpFloorMonitor\Http;
use WpPhpFloorMonitor\Monitor;
use WpPhpFloorMonitor\Tickets;
use WpPhpFloorMonitor\WordPressOrg;

require __DIR__ . '/autoload.php';

$env = fn(string $name, ?string $default = null): ?string => ($v = getenv($name)) === false || $v === '' ? $default : $v;
$bool = fn(?string $v): bool => in_array(strtolower((string) $v), ['1', 'true', 'yes'], true);
$oneLine = fn(string $s): string => str_replace(["\r", "\n"], ' ', $s);

// WP_PHP_FLOOR_MONITOR_ROOT lets the action's own tests point at a fixture project.
$workspace = $env('WP_PHP_FLOOR_MONITOR_ROOT') ?? $env('GITHUB_WORKSPACE') ?? (getcwd() ?: '.');
$actionRoot = dirname(__DIR__);
$repo = (string) $env('GITHUB_REPOSITORY', '');
$dryRun = $bool($env('INPUT_DRY_RUN', 'false'));

$writeFile = function (?string $path, string $content): void {
    if ($path !== null) {
        file_put_contents($path, $content, FILE_APPEND);
    }
};
$setOutputs = function (array $outputs) use ($env, $writeFile): void {
    foreach ($outputs as $k => $v) {
        $writeFile($env('GITHUB_OUTPUT'), "{$k}={$v}\n");
    }
};
$failed = function (string $title, string $message) use ($setOutputs, $oneLine): never {
    fwrite(STDOUT, "::error title={$title}::" . $oneLine($message) . "\n");
    $setOutputs(['state' => 'invalid', 'share' => '', 'tickets-opened' => '[]', 'chart-url' => '']);
    exit(1);
};

try {
    $configPath = rtrim($workspace, '/') . '/' . ltrim((string) $env('INPUT_CONFIG', '.github/wp-php-floor-monitor.json'), '/');
    $config = Config::fromFile($configPath);
    $tickets = new Tickets($config, $workspace, $actionRoot);

    $fixtures = $env('WP_PHP_FLOOR_MONITOR_FIXTURES');
    $http = $fixtures !== null
        ? FixtureHttp::fromDirectory($fixtures, $config->historyFeedUrl())
        : new Http("wp-php-floor-monitor/1 (+https://github.com/{$repo})");

    $now = new DateTimeImmutable($env('WP_PHP_FLOOR_MONITOR_NOW') ?? 'now', new DateTimeZone('UTC'));

    $monitor = new Monitor(
        $config,
        $tickets,
        new FloorSources($workspace),
        new WordPressOrg($http),
        new GitHub($repo, $dryRun, (string) $env('GH_TOKEN', ''), (string) $env('GITHUB_API_URL', 'https://api.github.com')),
        $now,
        [
            'dry_run' => $dryRun,
            'keepalive' => $bool($env('INPUT_KEEPALIVE', 'true')),
            'workflow_ref' => $env('GITHUB_WORKFLOW_REF'),
            'artifact_dir' => (string) $env('WP_PHP_FLOOR_MONITOR_ARTIFACTS', rtrim((string) $env('RUNNER_TEMP', sys_get_temp_dir()), '/') . '/wp-php-floor-monitor'),
            'server_url' => (string) $env('GITHUB_SERVER_URL', 'https://github.com'),
        ],
    );
    $result = $monitor->run();

    foreach ($monitor->warnings() as $warning) {
        fwrite(STDOUT, '::warning::' . $oneLine($warning) . "\n");
    }
    foreach ($result['errors'] as $error) {
        fwrite(STDOUT, '::error::' . $oneLine($error) . "\n");
    }
    $setOutputs($result['outputs']);
    $writeFile($env('GITHUB_STEP_SUMMARY'), $result['summary']);
    fwrite(STDOUT, $result['summary']);
    exit($result['exit']);
} catch (ConfigException $e) {
    $failed('Config error', $e->getMessage());
} catch (GitHubException $e) {
    $failed('GitHub call failed', $e->getMessage());
} catch (Throwable $e) {
    $failed('Unexpected error', $e::class . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
}
