<?php

use App\Livewire\Admin\Comments\Index;
use App\Livewire\Admin\Users\Show;
use App\Livewire\Public\ArtifactComments;
use App\Models\Artifact;
use App\Models\Comment;
use App\Models\CommentRead;
use App\Models\Project;
use App\Models\User;
use App\Notifications\ArtifactCommentPosted;
use App\Notifications\ReplyOnYourThread;
use App\Support\Artifacts\FeedbackAttention;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The Creator edits and deletes any Comment (#50), from three places: the Comments page,
 * a User's page and the feedback rail.
 */

beforeEach(function () {
    $this->withoutVite();
    $this->creator = User::factory()->create(['name' => 'The Operator']);
    $this->client = User::factory()->client()->create(['name' => 'Casey Client']);
    $this->project = Project::factory()->public()->for($this->creator, 'owner')->create();
    $this->artifact = Artifact::factory()->for($this->project)->markdown('# Brief')->create();
    $this->root = Comment::factory()->for($this->artifact)->for($this->client, 'author')
        ->create(['body' => 'The hero is too long', 'created_at' => now()->subDay()]);
    $this->reply = Comment::factory()->replyTo($this->root)->for($this->client, 'author')
        ->create(['body' => 'And too loud', 'created_at' => now()->subHour()]);
});

dataset('places', [
    'Comments page' => [fn (): Testable => Livewire::test(Index::class)],
    'user page' => [fn (): Testable => Livewire::test(Show::class, ['user' => test()->client])],
    'feedback rail' => [fn (): Testable => Livewire::test(ArtifactComments::class, ['artifact' => test()->artifact])],
]);

it('lets a Creator edit a root Comment and a Reply', function (Closure $place) {
    $this->actingAs($this->creator);
    $page = $place();

    foreach ([$this->root, $this->reply] as $comment) {
        $page->call('startEditing', $comment->id)
            ->assertSet('editedBody', $comment->body)
            ->set('editedBody', 'Corrected '.$comment->id)
            ->call('saveEdit')
            ->assertHasNoErrors()
            ->assertSet('editingCommentId', null)
            ->assertSee('Corrected '.$comment->id);

        expect($comment->fresh()->body)->toBe('Corrected '.$comment->id);
    }
})->with('places');

it('lets a Creator delete a Reply on its own and a root with its Replies', function (Closure $place) {
    $this->actingAs($this->creator);
    $page = $place();
    $page->assertSee('Delete this comment and its 1 reply? You cannot undo this.')
        ->call('deleteComment', $this->reply->id)
        ->assertDontSee('And too loud');

    expect(Comment::pluck('id')->all())->toBe([$this->root->id]);

    Comment::factory()->count(2)->replyTo($this->root)->create();
    $place()->assertSee('Delete this comment and its 2 replies? You cannot undo this.')
        ->call('deleteComment', $this->root->id)
        ->assertDontSee('The hero is too long');

    expect(Comment::count())->toBe(0);
})->with('places');

it('refuses a call on a Comment by someone else', function () {
    session(['atelier.commenter' => User::factory()->client()->create()->id]);
    $rail = fn (): Testable => Livewire::test(ArtifactComments::class, ['artifact' => $this->artifact]);

    $rail()->call('startEditing', $this->root->id)->assertForbidden();
    $rail()->set('editingCommentId', $this->root->id)->set('editedBody', 'Not mine')->call('saveEdit')->assertForbidden();
    $rail()->call('deleteComment', $this->root->id)->assertForbidden();

    session()->forget('atelier.commenter');
    $rail()->call('startEditing', $this->root->id)->assertForbidden();
    $rail()->call('deleteComment', $this->root->id)->assertForbidden();

    expect($this->root->fresh()->body)->toBe('The hero is too long');
});

it('shows Edit and Delete on the rail to a signed-in Creator only', function () {
    $rail = fn (): Testable => Livewire::test(ArtifactComments::class, ['artifact' => $this->artifact]);

    $rail()->assertDontSeeHtml('wire:click.stop="startEditing')->assertDontSeeHtml('wire:click.stop="deleteComment');

    session(['atelier.commenter' => $this->client->id]);
    $rail()->assertDontSeeHtml('wire:click.stop="startEditing')->assertDontSeeHtml('wire:click.stop="deleteComment');

    $this->actingAs($this->creator);
    $rail()
        ->assertSeeHtml('wire:click.stop="startEditing('.$this->root->id.')"')
        ->assertSeeHtml('wire:click.stop="startEditing('.$this->reply->id.')"')
        ->assertSeeHtml('wire:click.stop="deleteComment('.$this->root->id.')"')
        ->assertSeeHtml('wire:click.stop="deleteComment('.$this->reply->id.')"');
});

function editAs(User $editor, Comment $comment, string $body): void
{
    test()->actingAs($editor);

    Livewire::test(ArtifactComments::class, ['artifact' => $comment->artifact])
        ->call('startEditing', $comment->id)
        ->set('editedBody', $body)
        ->call('saveEdit')
        ->assertHasNoErrors();

    auth()->logout();
}

it('says who edited a Comment, and changes nothing else about it', function () {
    $this->root->forceFill(['resolved_at' => now()->subMinute(), 'resolved_by' => $this->creator->id])->save();
    $before = $this->root->fresh();

    editAs($this->creator, $this->root, 'The hero is long');

    Livewire::test(ArtifactComments::class, ['artifact' => $this->artifact])
        ->assertSee('Casey Client')
        ->assertSee('Edited by The Operator');

    $after = $this->root->fresh();
    expect($after->only(['user_id', 'created_at', 'anchor', 'resolved_at', 'resolved_by']))
        ->toEqual($before->only(['user_id', 'created_at', 'anchor', 'resolved_at', 'resolved_by']));
});

it('names no editor when the author edited their own Comment or the editor is gone', function () {
    $own = Comment::factory()->for($this->artifact)->for($this->creator, 'author')->create();
    editAs($this->creator, $own, 'Said better');
    $rail = fn (): Testable => Livewire::test(ArtifactComments::class, ['artifact' => $this->artifact]);

    $rail()->assertSee('Edited')->assertDontSee('Edited by');

    $colleague = User::factory()->create(['name' => 'Short Stay']);
    editAs($colleague, $this->root, 'Tidied');
    $rail()->assertSee('Edited by Short Stay');

    $colleague->delete();
    $rail()->assertSee('Tidied')->assertSee('Edited')->assertDontSee('Edited by');
});

it('does not mark a Comment as edited when nothing about its text changed', function () {
    editAs($this->creator, $this->root, 'The hero is too long');
    $this->actingAs($this->creator);

    Livewire::test(ArtifactComments::class, ['artifact' => $this->artifact])
        ->call('resolve', $this->root->id)
        ->assertDontSee('Edited');
});

it('holds an edit to the rules for a new Comment', function (string $body, Closure $place) {
    config(['atelier.comments.max_body_length' => 10]);
    $this->actingAs($this->creator);

    $place()->call('startEditing', $this->root->id)
        ->set('editedBody', $body)
        ->call('saveEdit')
        ->assertHasErrors('editedBody');

    expect($this->root->fresh()->body)->toBe('The hero is too long');
})->with(['empty' => '', 'spaces' => '   ', 'too long' => 'Eleven char'])->with('places');

it('sends nothing on an edit and leaves a read Thread read', function () {
    CommentRead::record($this->creator, $this->root);
    Notification::fake();

    editAs($this->creator, $this->root, 'Reworded');

    Notification::assertNothingSent();
    expect(app(FeedbackAttention::class)->unreadThreads(collect([$this->root->fresh('replies')]), $this->creator))->toBe([]);
});

it('brings the copies in the bell along', function () {
    foreach ([$this->root, $this->reply] as $comment) {
        $this->creator->notify(new ArtifactCommentPosted($comment));
    }
    $copies = fn (): string => DB::table('notifications')->pluck('data')->implode("\n");

    editAs($this->creator, $this->root, 'Reworded');
    expect($copies())->toContain('Reworded')->not->toContain('The hero is too long')->toContain('And too loud');

    $this->actingAs($this->creator);
    Livewire::test(Index::class)->call('deleteComment', $this->root->id);
    expect($copies())->toBe('');
});

it('drops a queued notification whose Comment is gone, without a failed job', function () {
    config(['queue.default' => 'database']);
    $this->creator->updatePushSubscription('https://push.example/device', 'key', 'token');
    $this->creator->notify(new ArtifactCommentPosted($this->reply));
    $this->creator->notify(new ReplyOnYourThread($this->reply));
    expect(DB::table('jobs')->count())->toBeGreaterThan(1);

    $this->reply->delete();
    $this->artisan('queue:work', ['--stop-when-empty' => true]);

    expect(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('notifications')->count())->toBe(0);
});
