<?php

namespace App\Livewire\Concerns;

use App\Models\Artifact;
use App\Models\Comment;
use App\Models\User;
use App\Policies\CommentPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * Editing and deleting Comments (#50), shared by every surface that offers it. Each
 * action asks {@see CommentPolicy} rather than trusting that only a Creator was shown
 * the buttons.
 */
trait ModeratesComments
{
    public ?int $editingCommentId = null;

    public string $editedBody = '';

    /**
     * The Comments this surface shows, and so the only ones it acts on.
     *
     * @return Builder<Comment>|HasMany<Comment, Artifact>|HasMany<Comment, User>
     */
    abstract protected function moderatedComments(): Builder|HasMany;

    /**
     * Redraw after a Comment was edited or deleted.
     */
    abstract protected function commentsChanged(string $message): void;

    protected function moderator(): ?User
    {
        return Auth::user();
    }

    public function startEditing(int $commentId): void
    {
        $comment = $this->authorizedComment('update', $commentId);

        $this->resetErrorBag('editedBody');
        $this->editingCommentId = $comment->id;
        $this->editedBody = $comment->body;
    }

    public function cancelEdit(): void
    {
        $this->reset('editingCommentId', 'editedBody');
        $this->resetErrorBag('editedBody');
    }

    public function saveEdit(): void
    {
        $comment = $this->authorizedComment('update', (int) $this->editingCommentId);

        $this->validate(['editedBody' => $this->commentBodyRules()], attributes: ['editedBody' => __('comment')]);

        $comment->revise($this->editedBody, $this->moderator());

        $this->cancelEdit();
        $this->commentsChanged(__('Comment saved.'));
    }

    public function deleteComment(int $commentId): void
    {
        $this->authorizedComment('delete', $commentId)->delete();

        $this->commentsChanged(__('Comment deleted.'));
    }

    /**
     * What a Comment's text must satisfy on a page, whether it is being written or edited.
     *
     * @return list<string>
     */
    protected function commentBodyRules(): array
    {
        return ['required', 'string', 'max:'.config('atelier.comments.max_body_length')];
    }

    private function authorizedComment(string $ability, int $commentId): Comment
    {
        $comment = $this->moderatedComments()->findOrFail($commentId);

        abort_if(Gate::forUser($this->moderator())->denies($ability, $comment), 403);

        return $comment;
    }
}
