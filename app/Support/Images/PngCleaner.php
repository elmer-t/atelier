<?php

namespace App\Support\Images;

/**
 * PNG: a signature, then chunks of length, type, data and checksum. Covers animated PNG.
 */
class PngCleaner implements ImageCleaner
{
    /** Size and pixels, transparency, colours, density, and the frames of an animation. */
    private const KEPT = [
        'IHDR', 'PLTE', 'IDAT', 'IEND', 'tRNS', 'bKGD', 'hIST', 'sBIT', 'pHYs',
        'gAMA', 'cHRM', 'sRGB', 'iCCP', 'cICP', 'mDCV', 'cLLI',
        'acTL', 'fcTL', 'fdAT',
    ];

    public function recognizes(string $start): bool
    {
        return str_starts_with($start, "\x89PNG");
    }

    public function clean(ImageRewrite $image): void
    {
        if ($image->read(0, 8) !== "\x89PNG\r\n\x1A\n") {
            throw new UnreadableImage('The PNG has a wrong signature.');
        }

        $image->keep(0, 8);
        $offset = 8;
        $hasPicture = false;

        do {
            $size = $image->readNumber($offset, 4);
            $type = $image->read($offset + 4, 4);
            $length = $size + 12;
            $image->mustContain($offset, $length);

            if (in_array($type, self::KEPT, true)) {
                $image->keep($offset, $length);
            } elseif ($type === 'eXIf') {
                $exif = $image->read($offset + 8, min($size, ExifOrientation::READ_LENGTH));
                $image->replace($offset, $length, $this->orientation($exif));
            }

            $hasPicture = $hasPicture || $type === 'IDAT';
            $offset += $length;
        } while ($type !== 'IEND');

        if (! $hasPicture) {
            throw new UnreadableImage('The PNG has no picture.');
        }
    }

    private function orientation(string $exif): string
    {
        $orientation = ExifOrientation::only($exif);

        return $orientation === ''
            ? ''
            : pack('N', strlen($orientation)).'eXIf'.$orientation.pack('N', crc32('eXIf'.$orientation));
    }
}
