<?php

namespace App\Services;

use App\Models\Comment;
use App\Notifications\ArtifactCommentPosted;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;

/**
 * The copies of Comments that the bell keeps. {@see ArtifactCommentPosted} writes a
 * Comment's body and author name into the `notifications` table, and that copy knows
 * nothing of what happens to the Comment afterwards. Whoever changes, redacts or deletes
 * Comments brings the copies along through here (#53).
 */
class StoredCommentCopies
{
    /** Comment ids matched per query, which keeps the `or` list well inside SQLite's limit. */
    private const CHUNK = 100;

    /**
     * Rewrite the copies of these Comments to the body and author name the Comments have
     * now. The event itself stays in the bell, read or unread as it was.
     *
     * @param  Collection<int, int>  $commentIds
     */
    public function refresh(Collection $commentIds): void
    {
        foreach ($commentIds->chunk(self::CHUNK) as $chunk) {
            $comments = Comment::query()->with('author')->findMany($chunk)->keyBy('id');

            foreach ($this->copiesOf($chunk)->get() as $copy) {
                $comment = $comments->get($copy->data['comment_id']);

                if ($comment !== null) {
                    $copy->update(['data' => [
                        ...$copy->data,
                        'author' => $comment->author->name,
                        'body' => $comment->body,
                    ]]);
                }
            }
        }
    }

    /**
     * Take the copies of these Comments out of the bell.
     *
     * @param  Collection<int, int>  $commentIds
     */
    public function delete(Collection $commentIds): void
    {
        foreach ($commentIds->chunk(self::CHUNK) as $chunk) {
            $this->copiesOf($chunk)->delete();
        }
    }

    /**
     * `data` is a text column, and a JSON path query on one fails on PostgreSQL, so the
     * id is matched as the text it was encoded to. The trailing comma ends the number;
     * a body cannot fake the match, because its own quotes are stored escaped.
     *
     * @param  Collection<int, int>  $commentIds
     * @return Builder<DatabaseNotification>
     */
    private function copiesOf(Collection $commentIds): Builder
    {
        return DatabaseNotification::query()
            ->where('type', ArtifactCommentPosted::class)
            ->where(function (Builder $query) use ($commentIds): void {
                foreach ($commentIds as $id) {
                    $query->orWhere('data', 'like', '%"comment_id":'.$id.',%');
                }
            });
    }
}
