<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Tests\Support;

/**
 * Builds zip archives for tests, without the zip extension.
 */
final class ZipWriter
{
    /**
     * @param array<string, string> $files name => content
     * @param bool $descriptor write sizes and CRC in a data descriptor after each entry, as streaming zippers do
     */
    public static function build(array $files, bool $deflate = true, bool $descriptor = false): string
    {
        $out = '';
        $central = '';
        foreach ($files as $name => $content) {
            $data = $deflate ? (string) gzdeflate($content) : $content;
            $method = $deflate ? 8 : 0;
            $crc = crc32($content);
            $flags = $descriptor ? 0x08 : 0;
            $offset = strlen($out);
            [$lcrc, $lc, $ls] = $descriptor ? [0, 0, 0] : [$crc, strlen($data), strlen($content)];
            $out .= pack('VvvvvvVVVvv', 0x04034b50, 20, $flags, $method, 0, 0, $lcrc, $lc, $ls, strlen($name), 0) . $name . $data;
            if ($descriptor) {
                $out .= pack('VVVV', 0x08074b50, $crc, strlen($data), strlen($content));
            }
            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, $flags, $method, 0, 0, $crc, strlen($data), strlen($content), strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
        }
        return $out . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, count($files), count($files), strlen($central), strlen($out), 0);
    }
}
