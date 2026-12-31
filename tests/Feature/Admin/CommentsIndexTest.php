<?php

use App\Livewire\Admin\Comments\Index;
use App\Models\Artifact;
use App\Models\Comment;
use App\Models\Project;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    $this->withoutVite();
    $this->actingAs(User::factory()->create());
});

function commentIn(string $projectTitle, string $body, string $author = 'Casey Client', array $attributes = []): Comment
{
    $project = Project::firstWhere('title', $projectTitle)
        ?? Project::factory()->public()->create(['title' => $projectTitle]);
    $artifact = $project->artifacts()->first()
        ?? Artifact::factory()->for($project)->markdown('# Brief')->create(['title' => $projectTitle.' brief']);

    return Comment::factory()->for($artifact)
        ->for(User::firstWhere('name', $author) ?? User::factory()->client()->create(['name' => $author]), 'author')
        ->create(['body' => $body, ...$attributes]);
}

it('is forbidden to a non-creator', function () {
    $this->actingAs(User::factory()->client()->create(['email_verified_at' => now()]));

    $this->get(route('admin.comments'))->assertForbidden();
});

it('lists the Comments of all projects, newest first, with a link in the sidebar', function () {
    $root = commentIn('Harbor', 'Oldest remark', attributes: ['created_at' => now()->subDays(3)]);
    commentIn('Quarry', 'Newest remark', attributes: ['created_at' => now()->subDay()]);
    Comment::factory()->replyTo($root)->create(['body' => 'Middle reply', 'created_at' => now()->subDays(2)]);

    $this->get(route('admin.comments'))
        ->assertOk()
        ->assertSeeInOrder(['Newest remark', 'Middle reply', 'Oldest remark'])
        ->assertSee('Harbor brief')
        ->assertSee('Quarry')
        ->assertSee(route('admin.users.show', $root->author), escape: false)
        ->assertSee(route('project.artifact', [$root->artifact->project, $root->artifact]), escape: false);

    $this->get(route('dashboard'))->assertSee(route('admin.comments'), escape: false);
});

it('searches the body and the author name and email', function (string $term) {
    commentIn('Harbor', 'The footer wraps', 'Robin Reader')->author->update(['email' => 'robin@studio.example']);
    commentIn('Harbor', 'Something else', 'Casey Client');

    Livewire::test(Index::class)->set('search', $term)
        ->assertSee('The footer wraps')
        ->assertDontSee('Something else');
})->with(['footer', 'Robin', 'studio.example']);

it('filters on project', function () {
    $kept = commentIn('Harbor', 'About the harbor');
    commentIn('Quarry', 'About the quarry');

    Livewire::test(Index::class)->set('project', (string) $kept->artifact->project_id)
        ->assertSee('About the harbor')
        ->assertDontSee('About the quarry');
});

it('counts a Reply as resolved when its Thread is', function () {
    $resolved = commentIn('Harbor', 'Resolved root', attributes: ['resolved_at' => now()]);
    Comment::factory()->replyTo($resolved)->create(['body' => 'Reply in the resolved thread']);
    $open = commentIn('Harbor', 'Open root');
    Comment::factory()->replyTo($open)->create(['body' => 'Reply in the open thread']);

    Livewire::test(Index::class)->set('state', 'resolved')
        ->assertSee('Resolved root')->assertSee('Reply in the resolved thread')
        ->assertDontSee('Open root')->assertDontSee('Reply in the open thread')
        ->set('state', 'open')
        ->assertSee('Open root')->assertSee('Reply in the open thread')
        ->assertDontSee('Resolved root')->assertDontSee('Reply in the resolved thread');
});

it('sorts by author, project and artifact', function (string $column) {
    commentIn('Alpha', 'First by name', 'Ada', ['created_at' => now()->subDay()]);
    commentIn('Zulu', 'Last by name', 'Zoe');

    Livewire::test(Index::class)
        ->assertSeeInOrder(['Last by name', 'First by name'])
        ->call('sort', $column)
        ->assertSeeInOrder(['First by name', 'Last by name'])
        ->call('sort', $column)
        ->assertSeeInOrder(['Last by name', 'First by name']);
})->with(['author_name', 'project_title', 'artifact_title']);

it('ignores a column in the URL that the table does not sort by', function () {
    commentIn('Harbor', 'Zebra crossing', attributes: ['created_at' => now()->subDay()]);
    commentIn('Harbor', 'Aardvark');

    Livewire::withQueryParams(['sortBy' => 'body', 'sortDirection' => 'asc'])->test(Index::class)
        ->assertOk()
        ->assertSeeInOrder(['Zebra crossing', 'Aardvark']);
});

it('moderates Comments on archived and expired projects, without a link to the project page', function (string $state) {
    $artifact = Artifact::factory()->for(Project::factory()->public()->{$state}()->create())->markdown('# Brief')->create();
    $comment = Comment::factory()->for($artifact)->create(['body' => 'Left before it closed']);

    Livewire::test(Index::class)
        ->assertSee('Project unavailable')
        ->assertDontSee(route('project.artifact', [$artifact->project, $artifact]), escape: false)
        ->call('startEditing', $comment->id)
        ->set('editedBody', 'Tidied up afterwards')
        ->call('saveEdit')
        ->assertSee('Tidied up afterwards')
        ->call('deleteComment', $comment->id)
        ->assertDontSee('Tidied up afterwards');
})->with(['archived', 'expired']);

it('links a Comment on a Download file to a page that opens', function () {
    $file = Artifact::factory()->for(Project::factory()->public()->create())->download()->create();
    Comment::factory()->for($file)->create();

    $target = route('admin.projects.manage', $file->project);

    $this->get(route('admin.comments'))
        ->assertSee($target, escape: false)
        ->assertDontSee(route('project.artifact', [$file->project, $file]), escape: false);
    $this->get($target)->assertOk();
});

it('steps back a page when the last Comment on it is deleted', function () {
    $artifact = Artifact::factory()->for(Project::factory()->public()->create())->markdown('# Brief')->create();
    $oldest = Comment::factory()->for($artifact)->create(['body' => 'All alone here', 'created_at' => now()->subYear()]);
    Comment::factory()->for($artifact)->count(20)->create();

    Livewire::withQueryParams(['page' => 2])->test(Index::class)
        ->assertSee('All alone here')
        ->call('deleteComment', $oldest->id)
        ->assertDontSee('No comments')
        ->assertSet('paginators.page', 1);
});
