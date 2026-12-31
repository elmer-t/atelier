<?php

namespace App\Support\Images;

/**
 * JPEG: segments that each start with a marker, 0xFF and one more byte. The compressed
 * picture follows a "start of scan" segment and runs until the next marker.
 */
class JpegCleaner implements ImageCleaner
{
    private const END_OF_IMAGE = 0xD9;

    private const START_OF_SCAN = 0xDA;

    /** Frame, compression tables, scan, number of lines and restart interval. */
    private const PICTURE = [
        0xC0, 0xC1, 0xC2, 0xC3, 0xC4, 0xC5, 0xC6, 0xC7, 0xC9, 0xCA, 0xCB, 0xCC, 0xCD, 0xCE, 0xCF,
        self::START_OF_SCAN, 0xDB, 0xDC, 0xDD,
    ];

    private const JFIF = 0xE0;

    private const EXIF = 0xE1;

    private const COLOR_PROFILE = 0xE2;

    private const ADOBE = 0xEE;

    public function recognizes(string $start): bool
    {
        return str_starts_with($start, "\xFF\xD8\xFF");
    }

    public function clean(ImageRewrite $image): void
    {
        $image->keep(0, 2);
        $offset = 2;
        $hasPicture = false;

        while (true) {
            $marker = $this->markerAt($image, $offset);

            if ($marker === self::END_OF_IMAGE) {
                // The rest is not part of this picture: a second image, or a video.
                $image->keep($offset, 2);

                break;
            }

            $length = 2 + $image->readNumber($offset + 2, 2);
            $this->cleanSegment($image, $marker, $offset, $length);
            $offset += $length;

            if ($marker === self::START_OF_SCAN) {
                // In the picture, 0xFF is followed by 0 or by a restart marker. A repeated
                // 0xFF is filling in front of the next marker.
                $end = $image->find('/\xFF[^\x00\xD0-\xD7\xFF]/', $offset);
                $image->keep($offset, $end - $offset);
                $offset = $end;
                $hasPicture = true;
            }
        }

        if (! $hasPicture) {
            throw new UnreadableImage('The JPEG has no picture.');
        }
    }

    /**
     * The marker at this offset, which is moved past any filling in front of it.
     */
    private function markerAt(ImageRewrite $image, int &$offset): int
    {
        while (true) {
            $first = $image->readNumber($offset, 1);
            $second = $image->readNumber($offset + 1, 1);

            if ($first !== 0xFF || $second < 0xC0) {
                throw new UnreadableImage('The JPEG has a segment without a marker.');
            }

            if ($second !== 0xFF) {
                return $second;
            }

            $offset++;
        }
    }

    private function cleanSegment(ImageRewrite $image, int $marker, int $offset, int $length): void
    {
        $image->mustContain($offset, $length);

        if ($length < 4) {
            throw new UnreadableImage('The JPEG has a segment that is too short.');
        }

        if (in_array($marker, self::PICTURE, true)) {
            $image->keep($offset, $length);

            return;
        }

        $content = $image->read($offset + 4, $length - 4);

        $kept = match (true) {
            // Version and density. A preview image can follow; its size becomes 0 x 0.
            $marker === self::JFIF && $length >= 18 && str_starts_with($content, "JFIF\0") => substr($content, 0, 12)."\0\0",
            $marker === self::EXIF && str_starts_with($content, "Exif\0\0") => $this->orientation($content),
            $marker === self::COLOR_PROFILE && str_starts_with($content, "ICC_PROFILE\0") => $content,
            // How the colours are stored. Without it, some pictures show in wrong colours.
            $marker === self::ADOBE && str_starts_with($content, 'Adobe') => substr($content, 0, 12),
            default => '',
        };

        $image->replace($offset, $length, $kept === '' ? '' : pack('CCn', 0xFF, $marker, strlen($kept) + 2).$kept);
    }

    private function orientation(string $content): string
    {
        $orientation = ExifOrientation::only($content);

        return $orientation === '' ? '' : "Exif\0\0".$orientation;
    }
}
