<?php

namespace App\Support\Images;

/**
 * WebP: a RIFF file, with chunks of type, length and data, filled up to an even length.
 * A frame of an animation is a chunk that has chunks of its own.
 *
 * A part is a range (offset, length) and what comes in its place, null for the range itself.
 *
 * @phpstan-type Chunk array{type: string, offset: int, length: int, size: int}
 * @phpstan-type Part array{int, int, string|null}
 */
class WebpCleaner implements ImageCleaner
{
    private const HEADER_LENGTH = 12;

    private const FEATURES_LENGTH = 10;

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
            array_push($parts, ...match (true) {
                $chunk['type'] === 'VP8X' => [$this->features($image, $chunk, $exif !== '')],
                $chunk['type'] === 'ANMF' => $this->frame($image, $chunk),
                $chunk['type'] === 'EXIF' => [[$chunk['offset'], $chunk['length'], $exif]],
                in_array($chunk['type'], [...self::KEPT, ...self::PICTURE], true) => [[$chunk['offset'], $chunk['length'], null]],
                default => [],
            });

            if ($chunk['type'] === 'EXIF') {
                $exif = '';
            }
        }

        $image->replace(0, self::HEADER_LENGTH, 'RIFF'.pack('V', 4 + $this->size($parts)).'WEBP');

        foreach ($parts as [$offset, $length, $replacement]) {
            $replacement === null
                ? $image->keep($offset, $length)
                : $image->replace($offset, $length, $replacement);
        }
    }

    /**
     * @param  list<Part>  $parts
     */
    private function size(array $parts): int
    {
        return array_sum(array_map(
            fn (array $part): int => $part[2] === null ? $part[1] : strlen($part[2]),
            $parts,
        ));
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
     * @return Part
     */
    private function features(ImageRewrite $image, array $chunk, bool $hasExif): array
    {
        if ($chunk['size'] < self::FEATURES_LENGTH) {
            throw new UnreadableImage('The WebP has a header that is too short.');
        }

        $features = $image->read($chunk['offset'] + 8, self::FEATURES_LENGTH);
        $flags = ord($features[0]) & ~(self::EXIF_FLAG | self::XMP_FLAG);
        $features[0] = chr($flags | ($hasExif ? self::EXIF_FLAG : 0));

        return [$chunk['offset'], $chunk['length'], 'VP8X'.pack('V', self::FEATURES_LENGTH).$features];
    }

    /**
     * A frame without the chunks that are not part of its picture.
     *
     * @param  Chunk  $frame
     * @return list<Part>
     */
    private function frame(ImageRewrite $image, array $frame): array
    {
        $headerLength = 8 + self::FRAME_HEADER_LENGTH;
        $chunks = $this->chunks($image, $frame['offset'] + $headerLength, $frame['offset'] + 8 + $frame['size']);
        $picture = [];

        foreach ($chunks as $chunk) {
            if (in_array($chunk['type'], self::PICTURE, true)) {
                $picture[] = [$chunk['offset'], $chunk['length'], null];
            }
        }

        $header = 'ANMF'.pack('V', self::FRAME_HEADER_LENGTH + $this->size($picture))
            .$image->read($frame['offset'] + 8, self::FRAME_HEADER_LENGTH);

        return [[$frame['offset'], $headerLength, $header], ...$picture];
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
        $orientation = ExifOrientation::only($exif);

        return $orientation === '' ? '' : 'EXIF'.pack('V', strlen($orientation)).$orientation;
    }
}
