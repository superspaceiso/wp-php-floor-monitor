<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * Resolves a path from the config against the repository checkout, following
 * symlinks, and refuses anything that ends up outside it.
 */
final class RepoPath
{
    /**
     * @return string the real path of an existing file inside $root
     * @throws ConfigException when the file is missing or outside the repository
     */
    public static function file(string $root, string $relative, string $what): string
    {
        $base = realpath($root);
        $path = realpath(rtrim($root, '/\\') . '/' . ltrim($relative, '/\\'));
        if ($base === false || $path === false || !is_file($path) || !is_readable($path)) {
            throw new ConfigException("{$what} not found: {$relative}");
        }
        $base = rtrim(str_replace('\\', '/', $base), '/') . '/';
        if (!str_starts_with(str_replace('\\', '/', $path), $base)) {
            throw new ConfigException("{$what} must stay inside the repository: {$relative}");
        }
        return $path;
    }
}
