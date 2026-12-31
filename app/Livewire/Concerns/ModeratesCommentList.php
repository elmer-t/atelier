<?php

namespace App\Livewire\Concerns;

use App\Models\Comment;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Livewire\WithPagination;

/**
 * {@see ModeratesComments} for the admin area's paginated lists: the editor is the
 * `<x-admin.edit-comment-modal>` dialog, and the outcome is a toast.
 *
 * Implementers name their `#[Computed]` rows `comments`.
 *
 * @property-read LengthAwarePaginator<int, Comment> $comments
 */
trait ModeratesCommentList
{
    use ModeratesComments {
        startEditing as private openEditor;
    }
    use WithPagination;

    /**
     * @return LengthAwarePaginator<int, Comment>
     */
    abstract public function comments(): LengthAwarePaginator;

    public function startEditing(int $commentId): void
    {
        $this->openEditor($commentId);
        $this->modal('edit-comment')->show();
    }

    protected function commentsChanged(string $message): void
    {
        unset($this->comments);

        // Deleting the last Comment on the last page would leave an empty page behind.
        if ($this->getPage() > $this->comments->lastPage()) {
            $this->setPage($this->comments->lastPage());
            unset($this->comments);
        }

        $this->modal('edit-comment')->close();
        Flux::toast(variant: 'success', text: $message);
    }
}
