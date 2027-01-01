<?php

namespace App\Livewire\Admin\Projects;

use App\Enums\ArtifactPlacement;
use App\Enums\ArtifactType;
use App\Models\Artifact;
use App\Models\ArtifactRevision;
use App\Models\Project;
use App\Services\BundleUnpacker;
use App\Services\ImageMetadataRemover;
use App\Support\Artifacts\MarkdownRevisionWriter;
use App\Support\Images\UnreadableImage;
use App\Support\RevisionDiff;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use RuntimeException;

/**
 * @phpstan-import-type DiffSection from RevisionDiff
 *
 * @property-read Collection<int, ArtifactRevision> $revisions
 * @property-read ArtifactRevision|null $compareFrom
 * @property-read ArtifactRevision|null $compareTo
 * @property-read ArtifactRevision|null $viewedRevision
 */
class ArtifactsManager extends Component
{
    use WithFileUploads;

    public Project $project;

    public bool $showForm = false;

    public ?int $editingArtifactId = null;

    public string $formType = 'markdown';

    public string $artifactTitle = '';

    public string $body = '';

    public string $entryFile = '';

    public string $placement = 'stage';

    /** The placement the edit form opened with, to tell a change from a leftover. */
    #[Locked]
    public string $openedPlacement = 'stage';

    public ?TemporaryUploadedFile $mdFile = null;

    public ?TemporaryUploadedFile $bundleUpload = null;

    public ?TemporaryUploadedFile $image = null;

    public ?TemporaryUploadedFile $file = null;

    /**
     * The Revisions picked in the history rail, oldest first. One on its own is
     * opened for reading; a second turns the panel into a comparison of the two.
     */
    public ?int $compareFromId = null;

    public ?int $compareToId = null;

    /**
     * @return Collection<int, Artifact>
     */
    #[Computed]
    public function artifacts(): Collection
    {
        return $this->project->artifacts()->with('currentRevision')->get();
    }

    /**
     * The settings dialog, a component of its own, may have chosen another cover. Hearing
     * of it is the whole handler: the re-render reads the project again.
     */
    #[On('project-settings-saved')]
    public function refreshCover(): void {}

    /**
     * The Revision history of the markdown Artifact being edited, newest first.
     *
     * @return Collection<int, ArtifactRevision>
     */
    #[Computed]
    public function revisions(): Collection
    {
        if ($this->editingArtifactId === null) {
            return collect();
        }

        return $this->project->artifacts()
            ->findOrFail($this->editingArtifactId)
            ->revisions()
            ->with('author')
            ->get()
            ->sortByDesc('id')
            ->values();
    }

    /**
     * Revision number as a Creator counts them — 1 is the oldest — keyed by id, so
     * the rail can name a Revision without knowing its position in the collection.
     *
     * @return array<int, int>
     */
    #[Computed]
    public function revisionOrdinals(): array
    {
        $total = $this->revisions->count();

        return $this->revisions
            ->values()
            ->mapWithKeys(fn (ArtifactRevision $revision, int $index) => [
                $revision->id => $total - $index,
            ])
            ->all();
    }

    /**
     * How the rail should draw each Revision, keyed by id: whether it is one of the
     * picked ends, whether it lies between them, and the word for the part it plays.
     * Derived here rather than in the view because it rests on the invariant that
     * Revision ids ascend with time (ADR-0005 — the log is only ever appended to).
     *
     * @return array<int, array{picked: bool, between: bool, part: string|null}>
     */
    #[Computed]
    public function railStates(): array
    {
        $from = $this->compareFromId;
        $to = $this->compareToId;

        return $this->revisions
            ->mapWithKeys(function (ArtifactRevision $revision) use ($from, $to): array {
                $picked = $revision->id === $from || $revision->id === $to;

                return [$revision->id => [
                    'picked' => $picked,
                    'between' => $from !== null && $to !== null
                        && $revision->id > $from && $revision->id < $to,
                    'part' => match (true) {
                        ! $picked => null,
                        $to === null => 'reading',
                        $revision->id === $from => 'from',
                        default => 'to',
                    },
                ]];
            })
            ->all();
    }

    #[Computed]
    public function compareFrom(): ?ArtifactRevision
    {
        return $this->revisions->firstWhere('id', $this->compareFromId);
    }

    #[Computed]
    public function compareTo(): ?ArtifactRevision
    {
        return $this->revisions->firstWhere('id', $this->compareToId);
    }

    /**
     * The past Revision the Creator has opened to read in full, which is the single
     * picked one before a second is chosen. Read-only — opening a Revision never
     * changes the document (User Story 4).
     */
    #[Computed]
    public function viewedRevision(): ?ArtifactRevision
    {
        return $this->compareTo === null ? $this->compareFrom : null;
    }

    /**
     * The diff between the two picked Revisions as collapsible sections, plus the
     * added/removed counts (User Story 5). Null until two are picked.
     *
     * @return array{sections: list<DiffSection>, added: int, removed: int}|null
     */
    #[Computed]
    public function comparison(): ?array
    {
        $from = $this->compareFrom;
        $to = $this->compareTo;

        if ($from === null || $to === null) {
            return null;
        }

        return app(RevisionDiff::class)->compare((string) $from->body, (string) $to->body);
    }

    public function startCreate(string $type): void
    {
        $this->resetForm();
        $this->formType = (ArtifactType::tryFrom($type) ?? ArtifactType::Markdown)->value;
        $this->showForm = true;
    }

    public function startEdit(int $artifactId): void
    {
        $artifact = $this->project->artifacts()->findOrFail($artifactId);

        $this->resetForm();
        $this->editingArtifactId = $artifact->id;
        $this->formType = $artifact->type->value;
        $this->artifactTitle = $artifact->title;
        $this->body = (string) $artifact->body;
        $this->entryFile = (string) $artifact->entry_file;
        $this->placement = ($artifact->placement ?? ArtifactPlacement::Stage)->value;
        $this->openedPlacement = $this->placement;
        $this->showForm = true;
    }

    /**
     * Tell the browser the form now matches what is stored, so the unsaved-work
     * guard stands down. Announced whenever the server settles the form — opened,
     * saved, or closed — because the body is bound deferred and only the browser
     * can see an edit before it is sent.
     */
    protected function announceFormSettled(): void
    {
        $this->dispatch('artifact-form-settled');
    }

    /**
     * Default a new upload's placement from its MIME type. The Creator can still override
     * the toggle afterwards. A replacement keeps the placement of the file it replaces, and
     * Creator only is never undone here: either would publish a file unasked (#52).
     */
    public function updatedFile(): void
    {
        if ($this->file !== null
            && $this->editingArtifactId === null
            && $this->placement !== ArtifactPlacement::CreatorOnly->value) {
            $this->placement = ArtifactPlacement::defaultForMime($this->file->getMimeType())->value;
        }
    }

    public function save(BundleUnpacker $unpacker, MarkdownRevisionWriter $writer, ImageMetadataRemover $remover): void
    {
        match ($this->formType) {
            ArtifactType::Html->value => $this->saveHtml($unpacker),
            ArtifactType::File->value => $this->saveFile($remover),
            default => $this->saveMarkdown($writer),
        };
    }

    protected function saveMarkdown(MarkdownRevisionWriter $writer): void
    {
        $this->validate([
            'artifactTitle' => ['required', 'string', 'max:255'],
            'mdFile' => ['nullable', 'file', 'mimes:md,txt,markdown', 'max:2048'],
            'body' => ['nullable', 'string'],
        ]);

        // An uploaded .md file wins over the textarea when creating.
        $body = (string) ($this->mdFile
            ? file_get_contents($this->mdFile->getRealPath())
            : $this->body);

        if ($this->editingArtifactId) {
            $artifact = $this->project->artifacts()->findOrFail($this->editingArtifactId);

            // Renaming is metadata churn, not a content change — no Revision.
            if ($artifact->title !== $this->artifactTitle) {
                $artifact->update(['title' => $this->artifactTitle]);
            }

            $writer->update($artifact, $body, auth()->user());
        } else {
            $artifact = $writer->create($this->project, $this->artifactTitle, $body, auth()->user(), $this->nextSortOrder());
        }

        // An uploaded .md file put its content past the textarea, so show what was saved.
        $this->body = $body;

        $this->finish($artifact, __('Markdown page saved.'));
    }

    /**
     * Pick a Revision in the history rail. The first pick opens that Revision to
     * read (User Story 4); a second picks the other end of a comparison (User
     * Story 5), ordered oldest first however they were clicked; a third starts a
     * new selection from the Revision just clicked. Clicking the one Revision
     * being read puts it back down.
     */
    public function pickRevision(int $revisionId): void
    {
        if ($this->compareFromId === null || $this->compareToId !== null) {
            $this->compareFromId = $revisionId;
            $this->compareToId = null;
        } elseif ($revisionId === $this->compareFromId) {
            $this->compareFromId = null;
        } else {
            [$this->compareFromId, $this->compareToId] = $revisionId < $this->compareFromId
                ? [$revisionId, $this->compareFromId]
                : [$this->compareFromId, $revisionId];
        }

        $this->forgetComparison();
    }

    /**
     * Close the history panel and hand the editor its room back.
     */
    public function clearRevisionSelection(): void
    {
        $this->compareFromId = null;
        $this->compareToId = null;

        $this->forgetComparison();
    }

    /**
     * Roll a markdown Artifact back to an older Revision by appending a copy of it
     * as the new current Revision — history is never rewritten (ADR-0005).
     */
    public function restoreRevision(int $revisionId, MarkdownRevisionWriter $writer): void
    {
        $artifact = $this->project->artifacts()->findOrFail($this->editingArtifactId);
        $revision = $artifact->revisions()->findOrFail($revisionId);

        $writer->restore($artifact, $revision, auth()->user());

        // The editor now holds exactly what was written, so nothing is unsaved.
        $this->body = (string) $artifact->body;
        $this->clearRevisionSelection();
        unset($this->revisions, $this->artifacts);
        $this->announceFormSettled();

        Flux::toast(variant: 'success', text: __('Revision restored.'));
    }

    protected function forgetComparison(): void
    {
        unset($this->compareFrom, $this->compareTo, $this->viewedRevision, $this->comparison, $this->railStates);
    }

    protected function saveHtml(BundleUnpacker $unpacker): void
    {
        $creating = ! $this->editingArtifactId;

        $this->validate([
            'artifactTitle' => ['required', 'string', 'max:255'],
            'bundleUpload' => [
                $creating ? 'required' : 'nullable',
                'file',
                'extensions:zip,html,htm',
                // A page's type cannot be sniffed reliably (a fragment reads as plain
                // text), and it only ever reaches the sandbox, so only zips are checked.
                Rule::when(! $this->uploadedPlainHtml(), ['mimes:zip']),
                'max:51200',
            ],
            'entryFile' => ['nullable', 'string', 'max:255'],
        ], [
            'bundleUpload.required' => __('Select an HTML file or a zip archive.'),
            'bundleUpload.extensions' => __('You cannot upload this type of file. Upload an HTML file or a zip archive.'),
            'bundleUpload.mimes' => __('The file that you uploaded is not a correct zip archive.'),
        ]);

        $artifact = $this->editingArtifactId
            ? $this->project->artifacts()->findOrFail($this->editingArtifactId)
            : $this->project->artifacts()->make(['type' => ArtifactType::Html, 'sort_order' => $this->nextSortOrder()]);

        $artifact->fill(['title' => $this->artifactTitle, 'type' => ArtifactType::Html]);
        $artifact->save();

        if ($this->bundleUpload) {
            try {
                $result = $this->uploadedPlainHtml()
                    ? $unpacker->storePage($this->bundleUpload->getRealPath(), $this->project, $artifact)
                    : $unpacker->unpack(
                        $this->bundleUpload->getRealPath(),
                        $this->project,
                        $artifact,
                        filled($this->entryFile) ? $this->entryFile : null,
                    );
            } catch (RuntimeException $e) {
                if ($creating) {
                    $artifact->delete();
                }

                $this->addError('bundleUpload', $e->getMessage());

                return;
            }

            $artifact->update($result);

            // A plain page has no entry file to choose; drop one left from an earlier zip.
            if ($this->uploadedPlainHtml()) {
                $this->entryFile = '';
            }
        }

        $this->finish($artifact, __('HTML page saved.'));
    }

    /**
     * Whether the chosen upload is a single HTML page rather than a zipped bundle.
     */
    protected function uploadedPlainHtml(): bool
    {
        return $this->bundleUpload !== null
            && in_array(strtolower($this->bundleUpload->getClientOriginalExtension()), ['html', 'htm'], true);
    }

    /**
     * Take the metadata out of an uploaded image before it is stored, so that the original
     * never is (#57). Any other file passes unchanged. False when the image is damaged: its
     * metadata cannot be found then, so it is refused and not kept.
     */
    protected function cleanUpload(ImageMetadataRemover $remover, string $field): bool
    {
        try {
            $remover->remove($this->{$field}->getRealPath());
        } catch (UnreadableImage) {
            $this->{$field}->delete();
            $this->reset($field);
            $this->addError($field, __('The system cannot read this image. Open it in an image editor, save it again, and upload the new file.'));

            return false;
        } catch (RuntimeException $exception) {
            report($exception);
            $this->addError($field, __('The system cannot store the file. Try again.'));

            return false;
        }

        return true;
    }

    protected function saveFile(ImageMetadataRemover $remover): void
    {
        $creating = ! $this->editingArtifactId;

        $this->validate([
            'artifactTitle' => ['required', 'string', 'max:255'],
            'file' => [
                $creating ? 'required' : 'nullable',
                'file',
                'max:102400',
                // Allowlist the extension and the content-sniffed type so a file that
                // the browser would run as HTML/SVG on the app origin never lands here
                // (ADR-0002 / specs §10). Executable types are deliberately excluded.
                'extensions:'.implode(',', config('atelier.uploads.file_extensions')),
                'mimetypes:'.implode(',', config('atelier.uploads.file_mimetypes')),
            ],
            'placement' => ['required', Rule::enum(ArtifactPlacement::class)],
        ], [
            'file.extensions' => __('You cannot upload this type of file. Upload a document or an image, for example a PDF file or an Office file.'),
            'file.mimetypes' => __('You cannot upload this type of file. Upload a document or an image, for example a PDF file or an Office file.'),
        ]);

        $artifact = $this->editingArtifactId
            ? $this->project->artifacts()->findOrFail($this->editingArtifactId)
            : $this->project->artifacts()->make(['type' => ArtifactType::File, 'sort_order' => $this->nextSortOrder()]);

        $artifact->fill([
            'title' => $this->artifactTitle,
            'type' => ArtifactType::File,
        ]);

        // A form left open since before the file became Creator only must not publish it
        // again with an edit of the title (#52).
        if ($creating || $this->placement !== $this->openedPlacement) {
            $artifact->placement = ArtifactPlacement::from($this->placement);
        }

        if ($this->file) {
            if (! $this->cleanUpload($remover, 'file')) {
                return;
            }

            // Read the type before storing: storeAs() moves the temporary file when the
            // target and temp disks match, so getMimeType() would fail afterwards.
            $original = $this->file->getClientOriginalName();
            $mimeType = $this->file->getMimeType();

            $stored = $this->file->storeAs(
                "artifacts/{$this->project->id}",
                Str::uuid().'-'.$original,
                'local',
            );

            if ($stored === false) {
                $this->addError('file', __('The system cannot store the file. Try again.'));

                return;
            }

            // Replace the previous file only once the new one is safely stored.
            if (filled($artifact->stored_path)) {
                $artifact->type->handler()->purge($artifact);
            }

            $artifact->stored_path = $stored;
            $artifact->original_filename = $original;
            $artifact->mime_type = $mimeType;
            $artifact->size_bytes = Storage::disk('local')->size($stored);
        }

        $artifact->save();

        $this->finish($artifact, __('File saved.'));
    }

    public function uploadImage(ImageMetadataRemover $remover): void
    {
        $this->validate([
            'image' => ['required', 'image', 'max:8192'],
        ]);

        if (! $this->cleanUpload($remover, 'image')) {
            return;
        }

        $extension = $this->image->getClientOriginalExtension() ?: 'png';
        $filename = Str::uuid().'.'.$extension;

        $this->image->storeAs("markdown-images/{$this->project->id}", $filename, 'local');

        $url = route('project.image', [$this->project, $filename]);
        $this->body = trim($this->body."\n\n![]({$url})")."\n";

        $this->reset('image');

        Flux::toast(text: __('Image uploaded and inserted.'));
    }

    public function deleteArtifact(int $artifactId): void
    {
        $artifact = $this->project->artifacts()->findOrFail($artifactId);

        $artifact->type->handler()->purge($artifact);
        $artifact->delete();

        unset($this->artifacts);
        Flux::toast(variant: 'success', text: __('Artifact deleted.'));
    }

    public function moveUp(int $artifactId): void
    {
        $this->swap($artifactId, -1);
    }

    public function moveDown(int $artifactId): void
    {
        $this->swap($artifactId, 1);
    }

    protected function swap(int $artifactId, int $direction): void
    {
        $artifacts = $this->project->artifacts()->get()->values();
        $index = $artifacts->search(fn (Artifact $a) => $a->id === $artifactId);

        if ($index === false) {
            return;
        }

        $target = $index + $direction;

        if ($target < 0 || $target >= $artifacts->count()) {
            return;
        }

        $current = $artifacts[$index];
        $neighbor = $artifacts[$target];

        [$current->sort_order, $neighbor->sort_order] = [$neighbor->sort_order, $current->sort_order];
        $current->save();
        $neighbor->save();

        unset($this->artifacts);
    }

    protected function nextSortOrder(): int
    {
        return (int) $this->project->artifacts()->max('sort_order') + 1;
    }

    /**
     * Settle the form after a successful save. The Artifact stays open so several
     * edits can be made in one sitting — only Close leaves it — and a save that
     * created the Artifact switches the form to editing it, so the next save
     * appends to it rather than making a second one.
     */
    protected function finish(Artifact $artifact, string $message): void
    {
        $this->editingArtifactId = $artifact->id;

        // Uploads are consumed by the save; leaving them set would re-apply the
        // same file on the next one.
        $this->reset(['mdFile', 'bundleUpload', 'image', 'file']);
        $this->resetErrorBag();

        // The history gained a Revision and the list may have gained a row.
        unset($this->artifacts, $this->revisions, $this->revisionOrdinals);
        $this->forgetComparison();

        $this->announceFormSettled();

        Flux::toast(variant: 'success', text: $message);
    }

    /**
     * Close the form, discarding anything unsaved in it.
     */
    public function resetForm(): void
    {
        $this->reset(['showForm', 'editingArtifactId', 'formType', 'artifactTitle', 'body', 'entryFile', 'placement', 'openedPlacement', 'mdFile', 'bundleUpload', 'image', 'file', 'compareFromId', 'compareToId']);
        $this->resetErrorBag();
        $this->forgetComparison();
        $this->announceFormSettled();
    }

    public function render(): View
    {
        return view('livewire.admin.projects.artifacts-manager');
    }
}
