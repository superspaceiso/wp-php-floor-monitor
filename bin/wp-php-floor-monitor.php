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

spl_autoload_register(function (string $class): void {
    $prefix = 'WpPhpFloorMonitor\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

$env = fn(string $name, ?string $default = null): ?string => ($v = getenv($name)) === false || $v === '' ? $default : $v;
$bool = fn(?string $v): bool => in_array(strtolower((string) $v), ['1', 'true', 'yes'], true);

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
        new GitHub($repo, $dryRun),
        $now,
        [
            'dry_run' => $dryRun,
            'keepalive' => $bool($env('INPUT_KEEPALIVE', 'true')),
            'workflow_ref' => $env('GITHUB_WORKFLOW_REF'),
            'artifact_dir' => (string) $env('WP_PHP_FLOOR_MONITOR_ARTIFACTS', rtrim((string) $env('RUNNER_TEMP', sys_get_temp_dir()), '/') . '/wp-php-floor-monitor'),
            'data_artifact_dir' => (string) $env('WP_PHP_FLOOR_MONITOR_DATA_ARTIFACTS', rtrim((string) $env('RUNNER_TEMP', sys_get_temp_dir()), '/') . '/wp-php-floor-monitor-data'),
            'server_url' => (string) $env('GITHUB_SERVER_URL', 'https://github.com'),
        ],
    );
    $result = $monitor->run();

    foreach ($monitor->warnings() as $warning) {
        fwrite(STDOUT, '::warning::' . str_replace(["\r", "\n"], ' ', $warning) . "\n");
    }
    $setOutputs($result['outputs']);
    $writeFile($env('GITHUB_STEP_SUMMARY'), $result['summary']);
    fwrite(STDOUT, $result['summary']);
    if ($result['exit'] !== 0) {
        fwrite(STDOUT, "::error::No valid WordPress.org data for 3 runs in a row.\n");
    }
    exit($result['exit']);
} catch (ConfigException $e) {
    fwrite(STDOUT, '::error title=Config error::' . str_replace(["\r", "\n"], ' ', $e->getMessage()) . "\n");
    $setOutputs(['state' => 'invalid', 'share' => '', 'tickets-opened' => '[]', 'chart-url' => '']);
    exit(1);
} catch (GitHubException $e) {
    fwrite(STDOUT, '::error title=GitHub call failed::' . str_replace(["\r", "\n"], ' ', $e->getMessage()) . "\n");
    exit(1);
}
