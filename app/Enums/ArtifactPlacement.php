<?php

namespace App\Enums;

/**
 * Where a File artifact appears in the project view. Markdown and HTML artifacts are
 * always staged; only File artifacts carry an explicit placement.
 *
 * - Stage: shown in the sidebar and rendered in the main stage (browser-native),
 *   with a download button. Default for browser-renderable files (images, PDFs).
 * - Download: shown only in the downloads list; never opens in the stage.
 * - CreatorOnly: shown in the admin area and nowhere else, for a file that is only there
 *   to be the project's cover, say. As the cover it is served from the cover's address (#52).
 *
 * See docs/atelier.specs.md §7.1.
 */
enum ArtifactPlacement: string
{
    case Stage = 'stage';
    case Download = 'download';
    case CreatorOnly = 'creator_only';

    /**
     * How the admin list says where a file is.
     */
    public function label(): string
    {
        return match ($this) {
            self::Stage => 'in stage',
            self::Download => 'download',
            self::CreatorOnly => 'creator only',
        };
    }

    /**
     * The sensible default placement for a freshly uploaded file, inferred from
     * its MIME type: things browsers render inline go to the stage, the rest are
     * download-only. The operator can override this.
     */
    public static function defaultForMime(?string $mimeType): self
    {
        if ($mimeType === null) {
            return self::Download;
        }

        $renderable = str_starts_with($mimeType, 'image/')
            || $mimeType === 'application/pdf'
            || str_starts_with($mimeType, 'text/');

        return $renderable ? self::Stage : self::Download;
    }
}
