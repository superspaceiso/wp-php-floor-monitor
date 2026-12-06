<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * Pure functions for the PHP usage data: validation, share maths and core's minimum PHP.
 */
final class Usage
{
    /**
     * Validate a decoded stats/php/1.0 response.
     *
     * @return array<string, float> minor version => percentage, sorted by version
     * @throws InvalidDataException
     */
    public static function validateStats(mixed $data): array
    {
        if (!is_array($data) || $data === [] || array_is_list($data)) {
            throw new InvalidDataException('PHP stats are empty or not a JSON object');
        }
        $dist = [];
        foreach ($data as $version => $percent) {
            $version = (string) $version;
            if (!Version::isMinor($version)) {
                throw new InvalidDataException('PHP stats contain a key that is not a minor version: ' . self::clip($version));
            }
            if (!is_int($percent) && !is_float($percent) && (!is_string($percent) || !is_numeric($percent))) {
                throw new InvalidDataException("PHP stats value for {$version} is not numeric");
            }
            $percent = (float) $percent;
            if ($percent < 0 || $percent > 100 || !is_finite($percent)) {
                throw new InvalidDataException("PHP stats value for {$version} is outside 0–100");
            }
            $dist[$version] = $percent;
        }
        $total = array_sum($dist);
        if ($total < 90 || $total > 110) {
            throw new InvalidDataException(sprintf('PHP stats add up to %.1f%%, outside 90–110%%', $total));
        }
        return self::sortDist($dist);
    }

    /**
     * Share of sites on $floor or older, normalised against the total returned.
     *
     * @param array<string, float> $dist
     */
    public static function shareAtOrBelow(array $dist, string $floor): float
    {
        $older = 0.0;
        $total = 0.0;
        foreach ($dist as $version => $percent) {
            $total += $percent;
            if (Version::compare((string) $version, $floor) <= 0) {
                $older += $percent;
            }
        }
        return $total > 0 ? $older / $total * 100 : 0.0;
    }

    /**
     * Share of sites on $ceiling or newer, normalised against the total returned.
     *
     * @param array<string, float> $dist
     */
    public static function shareAtOrAbove(array $dist, string $ceiling): float
    {
        $newer = 0.0;
        $total = 0.0;
        foreach ($dist as $version => $percent) {
            $total += $percent;
            if (Version::compare((string) $version, $ceiling) >= 0) {
                $newer += $percent;
            }
        }
        return $total > 0 ? $newer / $total * 100 : 0.0;
    }

    /**
     * Core's minimum PHP: the highest php_version across the current offers.
     *
     * Returns null when the response has no usable php_version.
     */
    public static function coreMinimum(mixed $data): ?string
    {
        if (!is_array($data) || !isset($data['offers']) || !is_array($data['offers'])) {
            return null;
        }
        $highest = null;
        foreach ($data['offers'] as $offer) {
            if (!is_array($offer) || !isset($offer['php_version']) || !is_string($offer['php_version'])) {
                continue;
            }
            $minor = Version::toMinor($offer['php_version']);
            if ($minor === null) {
                continue;
            }
            if ($highest === null || Version::compare($minor, $highest) > 0) {
                $highest = $minor;
            }
        }
        return $highest;
    }

    /** Newest version in the distribution, used to suggest the next ceiling. */
    public static function newestVersion(array $dist): ?string
    {
        $versions = Version::sort(array_map(strval(...), array_keys($dist)));
        return $versions === [] ? null : end($versions);
    }

    /**
     * @param array<string, float> $dist
     * @return array<string, float>
     */
    public static function sortDist(array $dist): array
    {
        uksort($dist, fn($a, $b): int => Version::compare((string) $a, (string) $b));
        $out = [];
        foreach ($dist as $k => $v) {
            $out[(string) $k] = $v;
        }
        return $out;
    }

    private static function clip(string $s): string
    {
        return substr(preg_replace('/[^\x20-\x7e]/', '?', $s) ?? '', 0, 20);
    }
}
