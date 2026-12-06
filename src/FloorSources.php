<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * Reads the minimum PHP version a project actually declares.
 *
 * Sources: composer (require.php), plugin_header:<file>, readme (readme.txt), theme (style.css).
 */
final class FloorSources
{
    /** WordPress reads plugin and theme headers from the first 8 KB of a file. */
    private const HEADER_BYTES = 8192;

    public function __construct(private string $root)
    {
    }

    /**
     * @param list<string> $sources
     * @return array<string, string> file => declared minor version
     * @throws ConfigException when a source is missing or unreadable
     */
    public function read(array $sources): array
    {
        $declared = [];
        foreach ($sources as $source) {
            [$file, $version] = $this->readOne($source);
            $declared[$file] = $version;
        }
        return $declared;
    }

    /**
     * Check every declared value agrees with the others and with the configured floor.
     *
     * @param array<string, string> $declared
     * @return string the agreed floor
     * @throws ConfigException naming each file and its version on a mismatch
     */
    public static function agree(array $declared, ?string $configured): string
    {
        $all = $declared;
        if ($configured !== null) {
            $all = ['config floor' => $configured] + $all;
        }
        if ($all === []) {
            throw new ConfigException('No floor configured and no floor_sources to read it from');
        }
        $distinct = array_unique(array_values($all));
        if (count($distinct) > 1) {
            $parts = [];
            foreach ($all as $where => $version) {
                $parts[] = "{$where} declares {$version}";
            }
            throw new ConfigException('Declared PHP floors disagree: ' . implode('; ', $parts));
        }
        return reset($distinct);
    }

    /** @return array{0: string, 1: string} */
    private function readOne(string $source): array
    {
        if ($source === 'composer') {
            $file = 'composer.json';
            $json = json_decode($this->contents($file), true);
            $constraint = is_array($json) ? ($json['require']['php'] ?? null) : null;
            if (!is_string($constraint)) {
                throw new ConfigException('composer.json has no require.php');
            }
            return [$file, self::lowestFromComposer($constraint)];
        }
        if ($source === 'readme') {
            return ['readme.txt', $this->header('readme.txt')];
        }
        if ($source === 'theme') {
            return ['style.css', $this->header('style.css')];
        }
        if (str_starts_with($source, 'plugin_header:')) {
            $file = substr($source, strlen('plugin_header:'));
            return [$file, $this->header($file)];
        }
        throw new ConfigException("Unknown floor source: {$source}");
    }

    private function header(string $file): string
    {
        $head = substr($this->contents($file), 0, self::HEADER_BYTES);
        if (!preg_match('/^[ \t\/*#@]*Requires PHP:[ \t]*([^\r\n]+)/mi', $head, $m)) {
            throw new ConfigException("{$file} has no \"Requires PHP:\" header");
        }
        $minor = Version::toMinor(trim($m[1]));
        if ($minor === null) {
            throw new ConfigException("{$file} has an unreadable \"Requires PHP:\" value");
        }
        return $minor;
    }

    private function contents(string $file): string
    {
        if (str_contains($file, '..')) {
            throw new ConfigException("Floor source path must stay inside the repository: {$file}");
        }
        $path = rtrim($this->root, '/') . '/' . ltrim($file, '/');
        if (!is_file($path) || !is_readable($path)) {
            throw new ConfigException("Floor source file not found: {$file}");
        }
        return (string) file_get_contents($path);
    }

    /**
     * The lowest minor version a Composer constraint allows.
     *
     * "^7.4 || ^8.0" gives 7.4; ">=7.2 <8.0" gives 7.2; "7.4.*" gives 7.4.
     *
     * @throws ConfigException when the constraint has no lower bound
     */
    public static function lowestFromComposer(string $constraint): string
    {
        $lowest = null;
        foreach (preg_split('/\s*\|\|?\s*/', trim($constraint)) ?: [] as $alternative) {
            $bound = self::lowerBoundOfAnd($alternative);
            if ($bound === null) {
                throw new ConfigException("composer.json require.php \"{$constraint}\" has no lower bound");
            }
            if ($lowest === null || Version::compare($bound, $lowest) < 0) {
                $lowest = $bound;
            }
        }
        if ($lowest === null) {
            throw new ConfigException("composer.json require.php \"{$constraint}\" could not be read");
        }
        return $lowest;
    }

    private static function lowerBoundOfAnd(string $alternative): ?string
    {
        $alternative = trim($alternative);
        // Hyphen range: "7.4 - 8.2"
        if (preg_match('/^(\S+)\s+-\s+\S+$/', $alternative, $m)) {
            return Version::toMinor(ltrim($m[1], 'v'));
        }
        $bound = null;
        foreach (preg_split('/\s*,\s*|\s+/', $alternative) ?: [] as $part) {
            if ($part === '') {
                continue;
            }
            $candidate = self::lowerBoundOfPart($part);
            if ($candidate !== null && ($bound === null || Version::compare($candidate, $bound) > 0)) {
                $bound = $candidate;
            }
        }
        return $bound;
    }

    private static function lowerBoundOfPart(string $part): ?string
    {
        if (preg_match('/^(<|<=|!=)/', $part)) {
            return null; // upper bounds and exclusions don't raise the floor
        }
        if (!preg_match('/^(\^|~|>=|>|==|=)?v?(\d+(?:\.(?:\d+|\*|x))*)(?:@\w+)?$/i', $part, $m)) {
            return null;
        }
        $version = preg_replace('/\.(\*|x)$/i', '', $m[2]) ?? $m[2];
        if ($version === '*' || $version === '') {
            return null;
        }
        // ">7.4" still allows 7.4.1, so the minor floor is 7.4.
        return Version::toMinor($version);
    }
}
