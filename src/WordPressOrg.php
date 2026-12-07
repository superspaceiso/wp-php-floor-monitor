<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * Reads the two public WordPress.org endpoints.
 */
final readonly class WordPressOrg
{
    public const string STATS_URL = 'https://api.wordpress.org/stats/php/1.0/';
    public const string CORE_URL = 'https://api.wordpress.org/core/version-check/1.7/';

    public function __construct(private Http $http) {}

    /**
     * @return array{dist: ?array<string, float>, raw: string, error: ?string}
     */
    public function stats(): array
    {
        $res = $this->http->get(self::STATS_URL);
        if ($res['error'] !== null) {
            return ['dist' => null, 'raw' => $res['body'], 'error' => "PHP stats endpoint: {$res['error']}"];
        }
        try {
            $dist = Usage::validateStats(json_decode($res['body'], true));
            return ['dist' => $dist, 'raw' => $res['body'], 'error' => null];
        } catch (InvalidDataException $e) {
            return ['dist' => null, 'raw' => $res['body'], 'error' => $e->getMessage()];
        }
    }

    /**
     * @return array{core_min: ?string, error: ?string}
     */
    public function coreMinimum(): array
    {
        $res = $this->http->get(self::CORE_URL);
        if ($res['error'] !== null) {
            return ['core_min' => null, 'error' => "Core version-check endpoint: {$res['error']}"];
        }
        $min = Usage::coreMinimum(json_decode($res['body'], true));
        return ['core_min' => $min, 'error' => $min === null ? 'Core version-check response has no php_version' : null];
    }

    /**
     * Read the shared history feed. Returns null if it's unreachable, unreadable or stale.
     */
    public function feed(string $url, \DateTimeImmutable $now, int $maxAgeDays = 10): ?History
    {
        $res = $this->http->get($url);
        if ($res['error'] !== null) {
            return null;
        }
        // Weeks after this one can't be real readings; dropping them means a bad
        // feed can't make a future week the "latest".
        $history = History::fromJson($res['body'], Week::key($now));
        $latest = $history->latest();
        if ($latest === null || $latest['dist'] === null || $latest['fetched_at'] === null) {
            return null;
        }
        try {
            $fetched = new \DateTimeImmutable($latest['fetched_at']);
        } catch (\Exception) {
            return null;
        }
        $age = $now->getTimestamp() - $fetched->getTimestamp();
        if ($age > $maxAgeDays * 86400 || $age < -86400) {
            return null;
        }
        return $history;
    }
}
