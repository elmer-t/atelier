<?php

namespace App\Support\Images;

use RuntimeException;

/**
 * An image file that is read block by block, and the new version of it that is put
 * together on the way. The new version is a list of ranges of the file plus some short
 * new pieces, so an image of any size is handled without having it in memory.
 */
class ImageRewrite
{
    public readonly int $size;

    /** @var resource */
    private $source;

    /** @var list<array{int, int}|string> Ranges (offset, length) to copy, and new bytes. */
    private array $parts = [];

    private readonly string $path;

    public function __construct(string $path)
    {
        // Without symbolic links: a storage folder is often one, and save() has to put its
        // temporary file next to the real file.
        $realPath = realpath($path);
        $source = $realPath === false ? false : @fopen($realPath, 'rb');
        $size = $realPath === false ? false : @filesize($realPath);

        if ($realPath === false || $source === false || $size === false) {
            throw new RuntimeException("Cannot open {$path}.");
        }

        $this->path = $realPath;
        $this->source = $source;
        $this->size = $size;
    }

    public function __destruct()
    {
        fclose($this->source);
    }

    /**
     * Read exactly this many bytes.
     *
     * @throws UnreadableImage
     */
    public function read(int $offset, int $length): string
    {
        $this->mustContain($offset, $length);

        if ($length === 0) {
            return '';
        }

        fseek($this->source, $offset);

        return (string) stream_get_contents($this->source, $length);
    }

    /**
     * Read a whole number, by default with the high byte first.
     *
     * @throws UnreadableImage
     */
    public function readNumber(int $offset, int $length, bool $lowByteFirst = false): int
    {
        return self::number($this->read($offset, $length), $lowByteFirst);
    }

    public static function number(string $bytes, bool $lowByteFirst = false): int
    {
        return (int) hexdec(bin2hex($lowByteFirst ? strrev($bytes) : $bytes));
    }

    /**
     * @throws UnreadableImage
     */
    public function mustContain(int $offset, int $length): void
    {
        if ($offset + $length > $this->size) {
            throw new UnreadableImage('The image stops too early.');
        }
    }

    /**
     * The offset of the first match at or after this offset. The pattern matches two bytes.
     *
     * @throws UnreadableImage
     */
    public function find(string $twoBytePattern, int $offset): int
    {
        $chunk = 65536;

        while ($offset < $this->size) {
            $bytes = $this->read($offset, min($chunk, $this->size - $offset));

            if (preg_match($twoBytePattern, $bytes, $match, PREG_OFFSET_CAPTURE) === 1) {
                return $offset + $match[0][1];
            }

            // One byte back: the match can lie across the border of two chunks.
            $offset += max(1, strlen($bytes) - 1);
        }

        throw new UnreadableImage('The image stops too early.');
    }

    /**
     * Take this range of the file over as it is.
     *
     * @throws UnreadableImage
     */
    public function keep(int $offset, int $length): void
    {
        $this->mustContain($offset, $length);

        $last = array_pop($this->parts);

        if (is_array($last) && array_sum($last) === $offset) {
            $this->parts[] = [$last[0], $last[1] + $length];

            return;
        }

        if ($last !== null) {
            $this->parts[] = $last;
        }

        $this->parts[] = [$offset, $length];
    }

    /**
     * Put these bytes in the place of a range of the file. A range that already reads so
     * is kept, which is how a cleaned image is known to be clean.
     *
     * @throws UnreadableImage
     */
    public function replace(int $offset, int $length, string $bytes): void
    {
        if ($length === strlen($bytes) && $this->read($offset, $length) === $bytes) {
            $this->keep($offset, $length);
        } elseif ($bytes !== '') {
            $this->parts[] = $bytes;
        }
    }

    public function isChanged(): bool
    {
        return $this->parts !== [[0, $this->size]];
    }

    /**
     * Put the new version in the place of the file, in one step: a reader sees the old
     * file or the new one, also when this is interrupted.
     */
    public function save(): void
    {
        $directory = dirname($this->path);

        // Checked first, because tempnam() falls back to another folder.
        $temporary = is_writable($directory) ? tempnam($directory, '.clean') : false;

        if ($temporary === false) {
            throw new RuntimeException("Cannot write in {$directory}.");
        }

        try {
            $this->write($temporary);
            $this->copyAccess($temporary);

            if (! rename($temporary, $this->path)) {
                throw new RuntimeException("Cannot replace {$this->path}.");
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }

        clearstatcache(true, $this->path);
    }

    /**
     * Give the new file the permissions of the old one, and its owner when a command runs
     * as root: the web server still has to read it.
     */
    private function copyAccess(string $path): void
    {
        chmod($path, (int) fileperms($this->path) & 0777);

        if (fileowner($path) !== fileowner($this->path)) {
            @chown($path, (int) fileowner($this->path));
        }

        if (filegroup($path) !== filegroup($this->path)) {
            @chgrp($path, (int) filegroup($this->path));
        }
    }

    private function write(string $path): void
    {
        $target = fopen($path, 'wb');

        if ($target === false) {
            throw new RuntimeException("Cannot write {$path}.");
        }

        $written = 0;

        foreach ($this->parts as $part) {
            if (is_array($part)) {
                fseek($this->source, $part[0]);
            }

            $written += (int) (is_array($part)
                ? stream_copy_to_stream($this->source, $target, $part[1])
                : fwrite($target, $part));
        }

        // A full disk shows in the count, or only when the last bytes go out at the end.
        if (! fclose($target) || $written !== $this->length()) {
            throw new RuntimeException("Cannot write {$path}.");
        }
    }

    private function length(): int
    {
        return array_sum(array_map(
            fn (array|string $part): int => is_array($part) ? $part[1] : strlen($part),
            $this->parts,
        ));
    }
}
