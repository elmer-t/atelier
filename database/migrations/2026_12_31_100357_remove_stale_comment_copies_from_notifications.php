<?php

use App\Notifications\ArtifactCommentPosted;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Until #53, erasing a Client or deleting a User, an artifact or a project left the
     * bell's copy of the Comment behind. Delete the copies whose Comment is gone, and
     * bring those of an erased Client in line with the redacted Comment.
     */
    public function up(): void
    {
        DB::table('notifications')
            ->where('type', ArtifactCommentPosted::class)
            ->select(['id', 'data'])
            ->lazyById(200)
            ->each(function (object $copy): void {
                $data = json_decode($copy->data, associative: true);

                $comment = DB::table('comments')
                    ->join('users', 'users.id', '=', 'comments.user_id')
                    ->where('comments.id', $data['comment_id'] ?? null)
                    ->first(['comments.body', 'users.name', 'users.email']);

                if ($comment === null) {
                    DB::table('notifications')->where('id', $copy->id)->delete();
                } elseif (str_ends_with($comment->email, '@atelier.invalid')) {
                    DB::table('notifications')->where('id', $copy->id)->update([
                        'data' => json_encode([...$data, 'author' => $comment->name, 'body' => $comment->body]),
                    ]);
                }
            });
    }

    /**
     * Irreversible on purpose: the removed text was personal data nobody may restore.
     */
    public function down(): void {}
};
