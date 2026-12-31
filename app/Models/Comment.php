<?php

namespace App\Models;

use App\Concerns\DeletesStoredCommentCopies;
use App\Services\StoredCommentCopies;
use Database\Factories\CommentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;

/**
 * A piece of feedback on an Artifact. A root Comment (parent_id null) carries an Anchor
 * and resolution state and heads a Thread; a Reply (parent_id set) carries neither and is
 * never itself replied to — Threads are one level deep.
 *
 * @property int $id
 * @property int $artifact_id
 * @property int $user_id
 * @property int|null $parent_id
 * @property string $body
 * @property array<string, mixed>|null $anchor
 * @property Carbon|null $resolved_at
 * @property int|null $resolved_by
 * @property Carbon|null $edited_at
 * @property int|null $edited_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Artifact $artifact
 * @property-read User $author
 * @property-read Comment|null $parent
 * @property-read User|null $resolver
 * @property-read User|null $editor
 * @property-read Collection<int, Comment> $replies
 * @property-read int|null $replies_count
 */
#[Fillable(['artifact_id', 'user_id', 'parent_id', 'body', 'anchor'])]
class Comment extends Model
{
    /** @use HasFactory<CommentFactory> */
    use DeletesStoredCommentCopies, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'anchor' => 'array',
            'resolved_at' => 'datetime',
            'edited_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Artifact, $this>
     */
    public function artifact(): BelongsTo
    {
        return $this->belongsTo(Artifact::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<Comment, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<Comment, $this>
     */
    public function replies(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->oldest();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    /**
     * Whoever last changed the body. Null when nobody did, or when that User is gone.
     *
     * @return BelongsTo<User, $this>
     */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'edited_by');
    }

    /**
     * @param  Builder<Comment>  $query
     */
    public function scopeRoots(Builder $query): void
    {
        $query->whereNull('parent_id');
    }

    /**
     * Comments in a Resolved Thread, or in an open one. Only the root carries the state,
     * so a Reply is matched on its root's.
     *
     * @param  Builder<Comment>  $query
     */
    public function scopeThreadResolved(Builder $query, bool $resolved = true): void
    {
        $query->where(fn (Builder $query) => $query
            ->where(fn (Builder $root) => $root->whereNull('parent_id')->whereNull('resolved_at', not: $resolved))
            ->orWhereHas('parent', fn (Builder $parent) => $parent->whereNull('resolved_at', not: $resolved)));
    }

    /**
     * Comments on artifacts that Clients and Agents may know about.
     *
     * @param  Builder<Comment>  $query
     */
    public function scopeOnSharedArtifacts(Builder $query): void
    {
        $query->whereIn('artifact_id', Artifact::query()->shared()->select('id'));
    }

    public function isRoot(): bool
    {
        return $this->parent_id === null;
    }

    public function isReply(): bool
    {
        return $this->parent_id !== null;
    }

    public function isResolved(): bool
    {
        return $this->resolved_at !== null;
    }

    /**
     * Whether the Thread this Comment is in is Resolved, for a Reply as well as a root.
     */
    public function threadIsResolved(): bool
    {
        return ($this->parent ?? $this)->isResolved();
    }

    public function isEdited(): bool
    {
        return $this->edited_at !== null;
    }

    /**
     * How an edited Comment is marked. It names the editor when that is not the author:
     * without it, the author's name would stand above words they did not write. Once the
     * editor's User is deleted, there is no name left to give.
     */
    public function editedLabel(): string
    {
        return $this->editor === null || $this->editor->id === $this->user_id
            ? __('Edited')
            : __('Edited by :name', ['name' => $this->editor->name]);
    }

    /**
     * Replace the body, recording who did it. The previous text is not kept: a common
     * reason to edit is to take personal data out (#50).
     */
    public function revise(string $body, User $editor): void
    {
        if ($body === $this->body) {
            return;
        }

        DB::transaction(function () use ($body, $editor): void {
            $this->forceFill([
                'body' => $body,
                'edited_at' => now(),
                'edited_by' => $editor->id,
            ])->save();

            app(StoredCommentCopies::class)->refresh(collect([$this->id]));
        });
    }

    /**
     * The question to answer before deleting this Comment, which for a root names what
     * else goes: Replies by other people included.
     */
    public function deletionPrompt(): string
    {
        $replies = $this->replies_count ?? $this->replies->count();

        return $replies === 0
            ? __('Delete this comment? You cannot undo this.')
            : trans_choice('{1}Delete this comment and its :count reply? You cannot undo this.|[2,*]Delete this comment and its :count replies? You cannot undo this.', $replies);
    }

    /**
     * @return SupportCollection<int, int>
     */
    protected function commentIdsDeletedWithThis(): SupportCollection
    {
        return $this->replies()->pluck('id')->push($this->id);
    }
}
