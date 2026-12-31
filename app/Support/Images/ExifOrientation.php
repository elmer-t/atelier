<?php

namespace App\Support\Images;

/**
 * The one thing in EXIF data that a browser needs: how to turn the picture. A phone stores
 * a photo as its sensor saw it, and without this value it shows on its side.
 */
class ExifOrientation
{
    private const TAG = 0x0112;

    /** The name of the block in a JPEG. Some programs also write it in other formats. */
    private const PREFIX = "Exif\0\0";

    /** How much of a block to read: enough to reach the value. */
    public const READ_LENGTH = 65536;

    /**
     * EXIF data that says no more than the orientation in the given EXIF data. Empty when
     * that has none, or says that the picture is upright.
     */
    public static function only(string $exif): string
    {
        $orientation = self::read(str_starts_with($exif, self::PREFIX) ? substr($exif, strlen(self::PREFIX)) : $exif);

        return $orientation === null || $orientation < 2 || $orientation > 8
            ? ''
            : "MM\0\x2A".pack('N', 8).pack('n', 1).pack('nnNnn', self::TAG, 3, 1, $orientation, 0).pack('N', 0);
    }

    private static function read(string $exif): ?int
    {
        $lowByteFirst = str_starts_with($exif, "II\x2A\0");

        if (! $lowByteFirst && ! str_starts_with($exif, "MM\0\x2A")) {
            return null;
        }

        $number = fn (int $offset, int $length): int => ImageRewrite::number(substr($exif, $offset, $length), $lowByteFirst);

        // The value is an entry of 12 bytes in the first directory, after its count.
        $directory = $number(4, 4);
        $end = min(strlen($exif), $directory + 2 + 12 * $number($directory, 2));

        for ($entry = $directory + 2; $entry + 12 <= $end; $entry += 12) {
            if ($number($entry, 2) === self::TAG) {
                return $number($entry + 8, 2);
            }
        }

        return null;
    }
}
