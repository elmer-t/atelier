<?php

namespace App\Support\Images;

/**
 * Knows the blocks of one image format. It goes through the file from start to end and
 * says what stays: the blocks that a browser needs to draw the picture. Everything it does
 * not name is dropped, so a kind of metadata that nobody thought of goes too (#57).
 */
interface ImageCleaner
{
    /**
     * @param  string  $start  The first bytes of a file.
     */
    public function recognizes(string $start): bool;

    /**
     * @throws UnreadableImage
     */
    public function clean(ImageRewrite $image): void;
}
