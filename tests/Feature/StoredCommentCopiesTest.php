<?php

use App\Livewire\Admin\Projects\ArtifactsManager;
use App\Livewire\Admin\Users\Show;
use App\Livewire\Settings\DeleteUserForm;
use App\Mcp\AgentAbilities;
use App\Mcp\Servers\AtelierAgentServer;
use App\Mcp\Tools\DeleteMarkdown;
use App\Models\Artifact;
use App\Models\Comment;
use App\Models\Project;
use App\Models\User;
use App\Notifications\ArtifactCommentPosted;
use App\Services\ClientDataEraser;
use App\Services\ProjectDeleter;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;

/*
 * The bell keeps a copy of a Comment's body and author name in the `notifications` table
 * (#53). These tests read that table directly: the copy itself is what must be gone.
 */

beforeEach(function () {
    $this->creator = User::factory()->create(['name' => 'The Operator']);
    $this->project = Project::factory()->public()->for($this->creator, 'owner')->create();
    $this->artifact = Artifact::factory()->for($this->project)->markdown('# Brief')->create();
    $this->client = User::factory()->client()->create(['name' => 'Priya Client', 'email' => 'priya@example.com']);
    $this->other = User::factory()->client()->create(['name' => 'Omar Other']);
});

/** A Comment the Creator has been told about, so a copy of it is in `notifications`. */
function notifiedComment(User $author, string $body, ?Comment $root = null, ?Artifact $artifact = null): Comment
{
    $factory = Comment::factory()->for($author, 'author');
    $factory = $root === null ? $factory->for($artifact ?? test()->artifact) : $factory->replyTo($root);

    $comment = $factory->create(['body' => $body]);
    test()->creator->notify(new ArtifactCommentPosted($comment));

    return $comment;
}

function storedCopies(): string
{
    return DB::table('notifications')->pluck('data')->implode("\n");
}

it('leaves no name, email or comment text in the bell after a Client is erased', function () {
    $root = notifiedComment($this->client, 'Reach me at priya@example.com');
    notifiedComment($this->other, 'I disagree', $root);
    notifiedComment($this->client, 'My own second thought', $root);

    $this->artisan('atelier:forget-client', ['email' => 'priya@example.com', '--force' => true])->assertExitCode(0);

    expect(storedCopies())
        ->not->toContain('Priya Client')
        ->not->toContain('priya@example.com')
        ->not->toContain('My own second thought')
        // Somebody else's Reply in the same Thread is not the Client's to erase.
        ->toContain('I disagree')
        ->toContain('Omar Other');

    // The events stay in the bell, reading as the Comments themselves now do.
    expect($this->creator->notifications()->count())->toBe(3)
        ->and(storedCopies())->toContain(ClientDataEraser::ANONYMISED_NAME);
});

it('keeps an erased copy read or unread, as it was', function () {
    notifiedComment($this->client, 'Too long');
    $this->creator->unreadNotifications->markAsRead();
    notifiedComment($this->client, 'Too short');

    app(ClientDataEraser::class)->erase($this->client);

    expect($this->creator->unreadNotifications()->count())->toBe(1);
});

it('does the same when the scheduled job erases a Client', function () {
    config(['atelier.privacy.retention_days' => 30]);
    $this->travel(-60)->days();
    notifiedComment($this->client, 'The hero is too long');
    $this->travelBack();
    $this->project->forceFill(['expires_at' => now()->subDay()])->save();

    $this->artisan('atelier:prune-client-data')->assertExitCode(0);

    expect(storedCopies())->not->toContain('Priya Client')->not->toContain('The hero is too long');
});

it('removes the copies of every Comment that goes with a deleted User', function () {
    $root = notifiedComment($this->client, 'Client root');
    notifiedComment($this->other, 'Reply by someone else', $root);
    $kept = notifiedComment($this->other, 'Another thread');
    notifiedComment($this->client, 'Client reply elsewhere', $kept);

    Livewire::actingAs($this->creator)->test(Show::class, ['user' => $this->client])->call('delete');

    expect(storedCopies())
        ->not->toContain('Client root')
        ->not->toContain('Reply by someone else')
        ->not->toContain('Client reply elsewhere')
        ->toContain('Another thread');
});

it('removes the copies when a User deletes their own account', function () {
    $colleague = User::factory()->create();
    notifiedComment($colleague, 'A colleague was here');

    Livewire::actingAs($colleague)->test(DeleteUserForm::class)
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertHasNoErrors();

    expect(storedCopies())->not->toContain('A colleague was here');
});

it('removes the copies of the Comments on a deleted artifact', function () {
    $kept = Artifact::factory()->for($this->project)->markdown('# Other')->create();
    $root = notifiedComment($this->client, 'On the deleted artifact');
    notifiedComment($this->other, 'A reply there', $root);
    notifiedComment($this->client, 'On the kept artifact', artifact: $kept);

    Livewire::actingAs($this->creator)->test(ArtifactsManager::class, ['project' => $this->project])
        ->call('deleteArtifact', $this->artifact->id);

    expect(storedCopies())
        ->not->toContain('On the deleted artifact')
        ->not->toContain('A reply there')
        ->toContain('On the kept artifact');
});

it('removes the copies when the Agent deletes the artifact', function () {
    notifiedComment($this->client, 'On the deleted artifact');
    $agent = User::factory()->agent()->create();
    Sanctum::actingAs($agent, AgentAbilities::all());

    AtelierAgentServer::actingAs($agent)
        ->tool(DeleteMarkdown::class, ['artifact' => $this->artifact->id])
        ->assertOk();

    expect(storedCopies())->not->toContain('On the deleted artifact');
});

it('removes the copies of the Comments in a deleted project', function () {
    $otherArtifact = Artifact::factory()->for(Project::factory()->public()->create())->markdown('# Other')->create();
    notifiedComment($this->client, 'In the deleted project');
    notifiedComment($this->client, 'In the kept project', artifact: $otherArtifact);

    app(ProjectDeleter::class)->delete($this->project);

    expect(storedCopies())
        ->not->toContain('In the deleted project')
        ->toContain('In the kept project');
});

it('does not mistake one Comment id for another that starts with the same digits', function () {
    $first = notifiedComment($this->client, 'Comment one');
    $twelfth = Comment::factory()->for($this->artifact)->for($this->other, 'author')
        ->create(['id' => (int) ($first->id.'2'), 'body' => 'Comment with a longer id']);
    $this->creator->notify(new ArtifactCommentPosted($twelfth));
    // A body that quotes the stored form must not match either.
    notifiedComment($this->other, 'Look: "comment_id":'.$first->id.', in the data');

    $this->client->delete();

    expect(storedCopies())
        ->not->toContain('Comment one')
        ->toContain('Comment with a longer id')
        ->toContain('in the data');
});

it('cleans up the copies that earlier erasures and deletions left behind', function () {
    $erased = notifiedComment($this->client, 'Text from before the erasure');
    $deleted = notifiedComment($this->other, 'Text of a deleted comment');
    notifiedComment($this->other, 'Still there');
    // As the app did it until now: the Comments change, the copies do not.
    DB::table('users')->where('id', $this->client->id)
        ->update(['name' => ClientDataEraser::ANONYMISED_NAME, 'email' => 'erased-1@atelier.invalid']);
    DB::table('comments')->where('id', $erased->id)->update(['body' => ClientDataEraser::REDACTED_BODY]);
    DB::table('comments')->where('id', $deleted->id)->delete();

    $migration = require collect(glob(database_path('migrations/*_remove_stale_comment_copies_from_notifications.php')))->sole();
    $migration->up();

    expect(storedCopies())
        ->not->toContain('Priya Client')
        ->not->toContain('Text from before the erasure')
        ->not->toContain('Text of a deleted comment')
        ->toContain('Still there')
        ->toContain('Omar Other')
        ->and($this->creator->notifications()->count())->toBe(2);
});
