<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * ISO week keys. History and counts are keyed by the Monday that starts the
 * ISO week (e.g. 2026-12-07 for 2026-W50), so reruns in a week share one key.
 */
final class Week
{
    public static function key(\DateTimeImmutable $now): string
    {
        $utc = $now->setTimezone(new \DateTimeZone('UTC'));
        return $utc->setISODate((int) $utc->format('o'), (int) $utc->format('W'), 1)->format('Y-m-d');
    }

    public static function label(string $mondayKey): string
    {
        return (new \DateTimeImmutable($mondayKey, new \DateTimeZone('UTC')))->format('o-\WW');
    }

    public static function addWeeks(string $date, int $weeks): string
    {
        return (new \DateTimeImmutable($date, new \DateTimeZone('UTC')))->modify("+{$weeks} weeks")->format('Y-m-d');
    }
}
