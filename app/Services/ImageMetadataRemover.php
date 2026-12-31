<?php

namespace App\Services;

use App\Support\Images\GifCleaner;
use App\Support\Images\ImageCleaner;
use App\Support\Images\ImageRewrite;
use App\Support\Images\JpegCleaner;
use App\Support\Images\PngCleaner;
use App\Support\Images\UnreadableImage;
use App\Support\Images\WebpCleaner;

/**
 * Takes the metadata out of a JPEG, PNG, WebP or GIF: the position and time of a photo, its
 * maker, previews, comments (#57). The picture data is copied as it is, not decoded and
 * saved again, so the picture does not change. The orientation of a photo stays, because
 * it would show on its side without it.
 *
 * What a file is, is read from its content. A file of any other type is left alone.
 */
class ImageMetadataRemover
{
    /** @var list<class-string<ImageCleaner>> */
    private const CLEANERS = [JpegCleaner::class, PngCleaner::class, WebpCleaner::class, GifCleaner::class];

    /**
     * Clean the file in place.
     *
     * @return bool Whether there was something to remove.
     *
     * @throws UnreadableImage When the image is damaged. The file is left as it is.
     */
    public function remove(string $path): bool
    {
        $image = $this->clean($path);

        if (! $image->isChanged()) {
            return false;
        }

        $image->save();

        return true;
    }

    /**
     * Whether remove() would change the file.
     *
     * @throws UnreadableImage
     */
    public function hasMetadata(string $path): bool
    {
        return $this->clean($path)->isChanged();
    }

    private function clean(string $path): ImageRewrite
    {
        $image = new ImageRewrite($path);
        $start = $image->read(0, min(12, $image->size));

        foreach (self::CLEANERS as $cleaner) {
            $cleaner = new $cleaner;

            if ($cleaner->recognizes($start)) {
                $cleaner->clean($image);

                return $image;
            }
        }

        $image->keep(0, $image->size);

        return $image;
    }
}
