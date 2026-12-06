<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * Helpers for PHP minor versions such as "7.4" and "8.1".
 *
 * Versions are always compared with version_compare(), never as strings,
 * so "7.10" sorts after "7.9".
 */
final class Version
{
    public const PATTERN = '/^\d+\.\d+$/';

    public static function isMinor(mixed $value): bool
    {
        return is_string($value) && preg_match(self::PATTERN, $value) === 1;
    }

    public static function compare(string $a, string $b): int
    {
        return version_compare($a, $b);
    }

    /** Reduce "7.4.3" or "7" to the minor version "7.4" / "7.0". */
    public static function toMinor(string $version): ?string
    {
        if (!preg_match('/^(\d+)(?:\.(\d+))?/', trim($version), $m)) {
            return null;
        }
        return $m[1] . '.' . ($m[2] ?? '0');
    }

    /**
     * Sort minor versions in ascending order.
     *
     * @param list<string> $versions
     * @return list<string>
     */
    public static function sort(array $versions): array
    {
        usort($versions, [self::class, 'compare']);
        return array_values($versions);
    }
}
