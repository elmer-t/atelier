<?php

namespace App\Concerns;

use App\Services\StoredCommentCopies;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * For a model whose deletion takes Comments with it. Those go through a database cascade,
 * which fires no model events, so their ids are read before the delete and the copies the
 * bell holds of them are removed in the same transaction (#53).
 */
trait DeletesStoredCommentCopies
{
    /**
     * The ids of every Comment the database deletes along with this model.
     *
     * @return Collection<int, int>
     */
    abstract protected function commentIdsDeletedWithThis(): Collection;

    public function delete(): ?bool
    {
        return DB::transaction(function (): ?bool {
            $commentIds = $this->commentIdsDeletedWithThis();
            $deleted = parent::delete();

            app(StoredCommentCopies::class)->delete($commentIds);

            return $deleted;
        });
    }
}
