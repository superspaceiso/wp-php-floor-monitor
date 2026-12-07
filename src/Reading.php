<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * One week's reading, from the shared feed or WordPress.org directly.
 */
final class Reading
{
    /**
     * @param string $week the week the reading is for (a Monday)
     * @param ?array<string, float> $dist PHP version => share of sites, or null when there's no data
     * @param string $source where it came from: "shared-feed" or the stats URL
     * @param ?string $error why there's no data, when there isn't
     * @param ?History $feed the shared feed, when the reading came from it
     */
    public function __construct(
        public readonly string $week,
        public readonly ?array $dist,
        public readonly ?string $coreMin,
        public readonly string $source,
        public readonly ?string $error = null,
        public readonly ?History $feed = null,
    ) {}
}
