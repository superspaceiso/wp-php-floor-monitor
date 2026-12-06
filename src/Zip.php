<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * Reads one file out of a zip archive, such as a downloaded workflow artifact.
 *
 * Pure PHP (zlib only), because the zip extension isn't always installed.
 * Handles stored and deflated entries, and archives written with data
 * descriptors, by reading sizes from the central directory.
 */
final class Zip
{
    private const EOCD = "PK\x05\x06";
    private const CENTRAL = "PK\x01\x02";
    private const LOCAL = "PK\x03\x04";

    /** The named file's contents, or null if the archive is unreadable or doesn't hold it. */
    public static function read(string $zip, string $name): ?string
    {
        // The end-of-central-directory record is 22 bytes plus a comment of up to 64 KiB.
        $tail = max(0, strlen($zip) - 22 - 0xFFFF);
        $found = strrpos(substr($zip, $tail), self::EOCD);
        if ($found === false || strlen($zip) < $tail + $found + 22) {
            return null;
        }
        $eocd = $tail + $found;
        $end = unpack('vdisk/vcdDisk/ventriesHere/ventries/Vsize/Voffset', $zip, $eocd + 4);
        if ($end === false) {
            return null;
        }
        $pos = $end['offset'];
        for ($i = 0; $i < $end['entries']; $i++) {
            if (substr($zip, $pos, 4) !== self::CENTRAL || strlen($zip) < $pos + 46) {
                return null;
            }
            $h = unpack('vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vsize/vnameLen/vextraLen/vcommentLen/vdisk/vint/Vext/Vlocal', $zip, $pos + 4);
            if ($h === false) {
                return null;
            }
            $entryName = substr($zip, $pos + 46, $h['nameLen']);
            $pos += 46 + $h['nameLen'] + $h['extraLen'] + $h['commentLen'];
            if ($entryName === $name) {
                return self::entry($zip, $h);
            }
        }
        return null;
    }

    /** @param array<string, int> $h central directory header */
    private static function entry(string $zip, array $h): ?string
    {
        $local = $h['local'];
        if (substr($zip, $local, 4) !== self::LOCAL || strlen($zip) < $local + 30) {
            return null;
        }
        $lh = unpack('vnameLen/vextraLen', $zip, $local + 26);
        if ($lh === false) {
            return null;
        }
        $data = substr($zip, $local + 30 + $lh['nameLen'] + $lh['extraLen'], $h['compressed']);
        $out = match ($h['method']) {
            0 => $data,
            8 => @gzinflate($data),
            default => false,
        };
        if (!is_string($out) || strlen($out) !== $h['size'] || (crc32($out) & 0xFFFFFFFF) !== $h['crc']) {
            return null;
        }
        return $out;
    }
}
