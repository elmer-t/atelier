<?php

namespace App\Support\Images;

/**
 * WebP: a RIFF file, with chunks of type, length and data, filled up to an even length.
 * A frame of an animation is a chunk that has chunks of its own.
 *
 * @phpstan-type Chunk array{type: string, offset: int, length: int, size: int}
 */
class WebpCleaner implements ImageCleaner
{
    private const HEADER_LENGTH = 12;

    private const FRAME_HEADER_LENGTH = 16;

    /** Features, animation and colour profile. */
    private const KEPT = ['VP8X', 'ANIM', 'ICCP'];

    /** Pixels and transparency, which a still picture and a frame both have. */
    private const PICTURE = ['VP8 ', 'VP8L', 'ALPH'];

    private const EXIF_FLAG = 0x08;

    private const XMP_FLAG = 0x04;

    public function recognizes(string $start): bool
    {
        return str_starts_with($start, 'RIFF') && substr($start, 8, 4) === 'WEBP';
    }

    public function clean(ImageRewrite $image): void
    {
        $end = 8 + $image->readNumber(4, 4, lowByteFirst: true);
        $chunks = $this->chunks($image, self::HEADER_LENGTH, $end);
        $types = array_column($chunks, 'type');

        if (array_intersect(['VP8 ', 'VP8L', 'ANMF'], $types) === []) {
            throw new UnreadableImage('The WebP has no picture.');
        }

        // Only the extended format, which starts with VP8X, can have an orientation.
        $exif = $types[0] === 'VP8X' ? $this->orientation($image, $chunks) : '';
        $parts = [];

        foreach ($chunks as $chunk) {
            $parts[] = match (true) {
                $chunk['type'] === 'VP8X' => [$chunk, $this->features($image, $chunk, $exif !== '')],
                $chunk['type'] === 'ANMF' => [$chunk, $this->frame($image, $chunk)],
                $chunk['type'] === 'EXIF' => [$chunk, $exif],
                in_array($chunk['type'], [...self::KEPT, ...self::PICTURE], true) => [$chunk, null],
                default => [$chunk, ''],
            };

            if ($chunk['type'] === 'EXIF') {
                $exif = '';
            }
        }

        $size = array_sum(array_map(
            fn (array $part): int => $part[1] === null ? $part[0]['length'] : strlen($part[1]),
            $parts,
        ));

        $image->replace(0, self::HEADER_LENGTH, 'RIFF'.pack('V', $size + 4).'WEBP');

        foreach ($parts as [$chunk, $replacement]) {
            $replacement === null
                ? $image->keep($chunk['offset'], $chunk['length'])
                : $image->replace($chunk['offset'], $chunk['length'], $replacement);
        }
    }

    /**
     * @return list<Chunk>
     */
    private function chunks(ImageRewrite $image, int $offset, int $end): array
    {
        $image->mustContain(0, $end);
        $chunks = [];

        while ($offset < $end) {
            $type = $image->read($offset, 4);
            $size = $image->readNumber($offset + 4, 4, lowByteFirst: true);
            $length = 8 + $size + $size % 2;

            if ($offset + $length > $end) {
                throw new UnreadableImage('The WebP has a chunk that is too long.');
            }

            $chunks[] = ['type' => $type, 'offset' => $offset, 'length' => $length, 'size' => $size];
            $offset += $length;
        }

        return $chunks;
    }

    /**
     * The first chunk, which announces what the file holds.
     *
     * @param  Chunk  $chunk
     */
    private function features(ImageRewrite $image, array $chunk, bool $hasExif): string
    {
        $bytes = $image->read($chunk['offset'], $chunk['length']);

        if ($chunk['size'] < 10) {
            throw new UnreadableImage('The WebP has a header that is too short.');
        }

        $flags = ord($bytes[8]) & ~(self::EXIF_FLAG | self::XMP_FLAG);
        $bytes[8] = chr($flags | ($hasExif ? self::EXIF_FLAG : 0));

        return $bytes;
    }

    /**
     * A frame without the chunks that are not part of its picture. Null when it has none,
     * so that the frame can be copied without reading it.
     *
     * @param  Chunk  $frame
     */
    private function frame(ImageRewrite $image, array $frame): ?string
    {
        $header = $image->read($frame['offset'] + 8, self::FRAME_HEADER_LENGTH);
        $start = $frame['offset'] + 8 + self::FRAME_HEADER_LENGTH;
        $chunks = $this->chunks($image, $start, $frame['offset'] + 8 + $frame['size']);
        $picture = array_filter($chunks, fn (array $chunk): bool => in_array($chunk['type'], self::PICTURE, true));

        if (count($picture) === count($chunks)) {
            return null;
        }

        $content = $header.implode('', array_map(
            fn (array $chunk): string => $image->read($chunk['offset'], $chunk['length']),
            $picture,
        ));

        return 'ANMF'.pack('V', strlen($content)).$content;
    }

    /**
     * @param  list<Chunk>  $chunks
     */
    private function orientation(ImageRewrite $image, array $chunks): string
    {
        $chunk = array_find($chunks, fn (array $chunk): bool => $chunk['type'] === 'EXIF');

        if ($chunk === null) {
            return '';
        }

        $exif = $image->read($chunk['offset'] + 8, min($chunk['size'], ExifOrientation::READ_LENGTH));
        // Some programs put the name of the JPEG segment in front.
        $orientation = ExifOrientation::only(str_starts_with($exif, "Exif\0\0") ? substr($exif, 6) : $exif);

        return $orientation === '' ? '' : 'EXIF'.pack('V', strlen($orientation)).$orientation;
    }
}
