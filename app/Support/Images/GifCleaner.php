<?php

namespace App\Support\Images;

/**
 * GIF: a header with the shared colour table, then blocks. The content of a block is cut
 * into pieces of at most 255 bytes, each with its length in front, and ends with a 0.
 */
class GifCleaner implements ImageCleaner
{
    private const IMAGE = 0x2C;

    private const EXTENSION = 0x21;

    private const END = 0x3B;

    private const FRAME_TIMING = 0xF9;

    private const APPLICATION = 0xFF;

    /** The number of loops, under its two names, and the colour profile. */
    private const KEPT_APPLICATIONS = ['NETSCAPE2.0', 'ANIMEXTS1.0', 'ICCRGBG1012'];

    public function recognizes(string $start): bool
    {
        return str_starts_with($start, 'GIF8');
    }

    public function clean(ImageRewrite $image): void
    {
        $header = $image->read(0, 13);

        if (! str_starts_with($header, 'GIF87a') && ! str_starts_with($header, 'GIF89a')) {
            throw new UnreadableImage('The GIF has an unknown version.');
        }

        $offset = 13 + $this->colorTableLength(ord($header[10]));
        $image->keep(0, $offset);
        $hasPicture = false;

        // Some programs leave out the end byte, or write a 0 too many. Browsers accept both.
        while ($offset < $image->size && ($block = $image->readNumber($offset, 1)) !== self::END) {
            if ($block === 0) {
                $offset++;

                continue;
            }

            $end = match ($block) {
                self::IMAGE => $this->endOfImage($image, $offset),
                self::EXTENSION => $this->endOfPieces($image, $offset + 2),
                default => throw new UnreadableImage('The GIF has an unknown block.'),
            };

            if ($block === self::IMAGE || $this->isKeptExtension($image, $offset)) {
                $image->keep($offset, $end - $offset);
            }

            $hasPicture = $hasPicture || $block === self::IMAGE;
            $offset = $end;
        }

        if (! $hasPicture) {
            throw new UnreadableImage('The GIF has no picture.');
        }

        $image->replace($offset, min(1, $image->size - $offset), chr(self::END));
    }

    private function isKeptExtension(ImageRewrite $image, int $offset): bool
    {
        return match ($image->readNumber($offset + 1, 1)) {
            self::FRAME_TIMING => true,
            self::APPLICATION => in_array($image->read($offset + 3, 11), self::KEPT_APPLICATIONS, true),
            default => false,
        };
    }

    private function endOfImage(ImageRewrite $image, int $offset): int
    {
        $colorTable = $this->colorTableLength($image->readNumber($offset + 9, 1));

        // After the descriptor and its colour table comes one byte on the compression.
        return $this->endOfPieces($image, $offset + 10 + $colorTable + 1);
    }

    private function endOfPieces(ImageRewrite $image, int $offset): int
    {
        while (($length = $image->readNumber($offset, 1)) > 0) {
            $offset += $length + 1;
        }

        return $offset + 1;
    }

    private function colorTableLength(int $flags): int
    {
        return ($flags & 0x80) === 0 ? 0 : 3 * 2 ** (($flags & 0x07) + 1);
    }
}
