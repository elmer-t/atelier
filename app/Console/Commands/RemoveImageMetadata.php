<?php

namespace App\Console\Commands;

use App\Models\Artifact;
use App\Services\ImageMetadataRemover;
use App\Support\Images\UnreadableImage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Cleans the images that were uploaded before Atelier removed metadata at upload (#57):
 * image files of every placement, and the images in markdown. To run once after that
 * update; a second run has only the files to do that this one could not clean, which are
 * named in the output. Confirms before acting unless --force.
 */
class RemoveImageMetadata extends Command
{
    protected $signature = 'atelier:remove-image-metadata
        {--dry-run : List the images that have metadata without changing them}
        {--force : Skip the confirmation prompt}';

    protected $description = 'Remove metadata, such as the position of a photo, from the images that are already stored.';

    private int $cleaned;

    private bool $complete;

    public function handle(ImageMetadataRemover $remover): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $this->cleaned = 0;
        $this->complete = true;

        if (! $dryRun && ! $this->option('force') && ! $this->confirm(
            'Remove the metadata from all stored images? This cannot be undone.',
        )) {
            $this->info('Aborted.');

            return self::SUCCESS;
        }

        foreach (Artifact::query()->whereNotNull('stored_path')->lazyById() as $artifact) {
            $this->clean($remover, $artifact->stored_path);

            if (! $dryRun) {
                $this->correctSize($artifact);
            }
        }

        foreach (Storage::disk('local')->allFiles('markdown-images') as $path) {
            $this->clean($remover, $path);
        }

        $this->info(match (true) {
            $this->cleaned === 0 && $this->complete => 'No stored image has metadata.',
            $dryRun => "Would remove the metadata from {$this->cleaned} image(s).",
            default => "Removed the metadata from {$this->cleaned} image(s).",
        });

        return $this->complete ? self::SUCCESS : self::FAILURE;
    }

    private function clean(ImageMetadataRemover $remover, string $path): void
    {
        if (! Storage::disk('local')->exists($path)) {
            $this->reportProblem("Not cleaned, the file is missing: {$path}");

            return;
        }

        $file = Storage::disk('local')->path($path);

        try {
            if ($this->option('dry-run')) {
                if ($remover->hasMetadata($file)) {
                    $this->line("[dry-run] would clean {$path}");
                    $this->cleaned++;
                }
            } elseif ($remover->remove($file)) {
                $this->cleaned++;
            }
        } catch (UnreadableImage) {
            $this->reportProblem("Not cleaned, the image is damaged: {$path}");
        } catch (RuntimeException) {
            $this->reportProblem("Not cleaned, no access to the file: {$path}");
        }
    }

    /**
     * Record the size the file now has. The artifact does not count as edited: its picture
     * did not change.
     */
    private function correctSize(Artifact $artifact): void
    {
        if (Storage::disk('local')->exists($artifact->stored_path)) {
            Artifact::query()
                ->whereKey($artifact->id)
                ->where('stored_path', $artifact->stored_path)
                ->toBase()
                ->update(['size_bytes' => Storage::disk('local')->size($artifact->stored_path)]);
        }
    }

    private function reportProblem(string $message): void
    {
        $this->error($message);
        $this->complete = false;
    }
}
