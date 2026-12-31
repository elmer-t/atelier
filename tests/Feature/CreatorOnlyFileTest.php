<?php

use App\Enums\ArtifactPlacement;
use App\Livewire\Admin\Comments\Index as CommentsIndex;
use App\Livewire\Admin\Projects\ArtifactsManager;
use App\Livewire\Admin\Projects\Manage;
use App\Livewire\Admin\Users\Show;
use App\Livewire\Dashboard;
use App\Livewire\NotificationBell;
use App\Livewire\Public\ArtifactComments;
use App\Livewire\Public\ReplyBanner;
use App\Mcp\Servers\AtelierAgentServer;
use App\Mcp\Tools\FeedbackDigestTool;
use App\Mcp\Tools\ListArtifacts;
use App\Mcp\Tools\ListProjects;
use App\Mcp\Tools\ProjectThreads;
use App\Mcp\Tools\ReadArtifact;
use App\Mcp\Tools\ReorderArtifacts;
use App\Mcp\Tools\ReplyToThread;
use App\Models\Artifact;
use App\Models\Comment;
use App\Models\Project;
use App\Models\User;
use App\Notifications\ArtifactCommentPosted;
use App\Notifications\ReplyOnYourThread;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use NotificationChannels\WebPush\WebPushChannel;

/*
 * A Creator only file is seen by Creators alone (#52). The one way out is deliberate: as
 * the project's cover, at the cover's own address.
 */

beforeEach(function () {
    $this->withoutVite();
    Storage::fake('local');
    $this->creator = User::factory()->create();
    $this->project = Project::factory()->public()->for($this->creator, 'owner')->create();
});

/** An image whose bytes are its title, so a response says which file it served. */
function storedImage(Project $project, string $title, ArtifactPlacement $placement): Artifact
{
    $name = str($title)->slug().'-by-jan-jansen.png';
    Storage::disk('local')->put($path = "artifacts/{$project->id}/uuid-{$name}", $title);

    return Artifact::factory()->for($project)->file($placement)->create([
        'title' => $title,
        'stored_path' => $path,
        'original_filename' => $name,
        'sort_order' => (int) $project->artifacts()->max('sort_order') + 1,
    ]);
}

function chooseCover(Artifact $artifact): Project
{
    $artifact->project->forceFill(['header_artifact_id' => $artifact->id])->save();

    return $artifact->project->refresh();
}

it('uploads a file as Creator only', function () {
    Livewire::actingAs($this->creator)->test(ArtifactsManager::class, ['project' => $this->project])
        ->call('startCreate', 'file')
        ->assertSee('Creator only')
        ->set('artifactTitle', 'Cover photo')
        ->set('file', UploadedFile::fake()->image('cover.png'))
        ->assertSet('placement', 'stage')
        ->set('placement', 'creator_only')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('creator only');

    expect($this->project->artifacts()->sole()->placement)->toBe(ArtifactPlacement::CreatorOnly);
});

it('does not publish a new upload that was set to Creator only before the file was chosen', function () {
    Livewire::actingAs($this->creator)->test(ArtifactsManager::class, ['project' => $this->project])
        ->call('startCreate', 'file')
        ->set('placement', 'creator_only')
        ->set('file', UploadedFile::fake()->image('cover.png'))
        ->assertSet('placement', 'creator_only');
});

it('changes the placement of an existing file in every direction', function (ArtifactPlacement $from, ArtifactPlacement $to) {
    $file = storedImage($this->project, 'Photo', $from);

    Livewire::actingAs($this->creator)->test(ArtifactsManager::class, ['project' => $this->project])
        ->call('startEdit', $file->id)
        ->assertSet('placement', $from->value)
        ->set('placement', $to->value)
        ->call('save')
        ->assertHasNoErrors();

    expect($file->fresh()->placement)->toBe($to);
})->with(ArtifactPlacement::cases())->with(ArtifactPlacement::cases());

it('keeps the placement when the file is replaced', function (ArtifactPlacement $placement, string $newFile) {
    $file = storedImage($this->project, 'Photo', $placement);

    Livewire::actingAs($this->creator)->test(ArtifactsManager::class, ['project' => $this->project])
        ->call('startEdit', $file->id)
        ->set('file', str_ends_with($newFile, '.png')
            ? UploadedFile::fake()->image($newFile)
            : UploadedFile::fake()->create($newFile, 10, 'application/zip'))
        ->call('save')
        ->assertHasNoErrors();

    expect($file->fresh()->placement)->toBe($placement)
        ->and($file->fresh()->original_filename)->toBe($newFile);
})->with(ArtifactPlacement::cases())->with(['new.png', 'new.zip']);

it('rejects a placement that does not exist', function () {
    $file = storedImage($this->project, 'Photo', ArtifactPlacement::Stage);

    Livewire::actingAs($this->creator)->test(ArtifactsManager::class, ['project' => $this->project])
        ->call('startEdit', $file->id)
        ->set('placement', 'everywhere')
        ->call('save')
        ->assertHasErrors('placement');
});

it('leaves the file off the project page, for a visitor and for a signed-in Creator', function () {
    storedImage($this->project, 'Homepage mockup', ArtifactPlacement::Stage);
    storedImage($this->project, 'Hidden photo', ArtifactPlacement::CreatorOnly);
    $url = route('project.show', $this->project);

    $this->get($url)->assertOk()->assertSee('Homepage mockup')->assertDontSee('Hidden photo')->assertDontSee('hidden-photo');
    $this->actingAs($this->creator)->get($url)->assertOk()->assertDontSee('Hidden photo')->assertDontSee('hidden-photo');
});

it('opens a project that has nothing else like an empty project', function () {
    storedImage($this->project, 'Hidden photo', ArtifactPlacement::CreatorOnly);

    $this->get(route('project.show', $this->project))->assertOk()->assertSee('This project has no pages yet.');
});

it('gives a 404 at the stage, file and download addresses', function (string $state, bool $asCreator) {
    $project = Project::factory()->{$state}()->create();
    $file = storedImage($project, 'Hidden photo', ArtifactPlacement::CreatorOnly);
    $this->withSession([$project->sessionKey() => true]);

    if ($asCreator) {
        $this->actingAs($this->creator);
    }

    foreach (['project.artifact', 'project.artifact.file', 'project.artifact.download'] as $route) {
        $this->get(route($route, [$project, $file]))->assertNotFound();
    }
})->with(['public', 'private'])->with(['visitor' => false, 'creator' => true]);

it('opens for a Creator from the admin list, and for nobody else', function () {
    $file = storedImage($this->project, 'Hidden photo', ArtifactPlacement::CreatorOnly);
    $preview = route('admin.projects.artifact-preview', [$this->project, $file]);

    $this->get($preview)->assertRedirect(route('login'));
    $this->actingAs(User::factory()->client()->create(['email_verified_at' => now()]))->get($preview)->assertForbidden();

    $this->actingAs($this->creator);
    expect($this->get($preview)->assertOk()->streamedContent())->toBe('Hidden photo');
    Livewire::test(ArtifactsManager::class, ['project' => $this->project])->assertSee($preview, escape: false);
});

it('marks the file in use as the cover, also right after it was chosen', function () {
    $file = storedImage($this->project, 'Hidden photo', ArtifactPlacement::CreatorOnly);
    $list = Livewire::actingAs($this->creator)->test(ArtifactsManager::class, ['project' => $this->project])
        ->assertDontSeeHtml('data-test="cover-artifact"');

    Livewire::test(Manage::class, ['project' => $this->project])
        ->assertSee('Visitors can see this image, also when the file is Creator only.')
        ->set('headerArtifactId', (string) $file->id)
        ->call('saveSettings')
        ->assertHasNoErrors()
        ->assertDispatched('project-settings-saved');

    $list->dispatch('project-settings-saved')->assertSeeHtml('data-test="cover-artifact"');
});

it('shows a Creator only cover on the public index, at the address of the cover', function (string $view) {
    $file = storedImage($this->project, 'Hidden photo', ArtifactPlacement::CreatorOnly);
    storedImage($this->project, 'Homepage mockup', ArtifactPlacement::Stage);
    $project = chooseCover($file);

    $this->get(route('home', ['view' => $view]))
        ->assertSee(route('project.cover', $project), escape: false)
        ->assertDontSee('/a/'.$file->id, escape: false)
        // The Creator only file is not one of the documents a visitor will find.
        ->assertSee($view === 'grid' ? '1 doc' : '1 document');

    $cover = $this->get(route('project.cover', $project))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($cover->streamedContent())->toBe('Hidden photo')
        ->and($cover->headers->get('Content-Disposition'))->not->toContain('jansen')
        ->and($cover->headers->get('Cache-Control'))->toContain('no-cache')->toContain('private');
})->with(['grid', 'list']);

it('serves the new cover, and the previous Creator only image nowhere', function () {
    $previous = storedImage($this->project, 'Hidden photo', ArtifactPlacement::CreatorOnly);
    $next = storedImage($this->project, 'Homepage mockup', ArtifactPlacement::Stage);
    chooseCover($previous);
    $project = chooseCover($next);

    expect($this->get(route('project.cover', $project))->streamedContent())->toBe('Homepage mockup');
    $this->get(route('project.artifact.file', [$project, $previous]))->assertNotFound();

    $project->forceFill(['header_artifact_id' => null])->save();
    $this->get(route('project.cover', $project))->assertNotFound();
});

it('holds the cover to the access rules of the project', function () {
    foreach (['archived', 'expired'] as $state) {
        $project = chooseCover(storedImage(Project::factory()->public()->{$state}()->create(), 'Photo', ArtifactPlacement::Stage));
        $this->get(route('project.cover', $project))->assertNotFound();
    }

    $private = chooseCover(storedImage(Project::factory()->private()->create(), 'Photo', ArtifactPlacement::CreatorOnly));
    $this->get(route('project.cover', $private))->assertRedirect(route('project.gate', $private));
});

it('has no cover to serve when the chosen artifact is not an image', function () {
    $project = chooseCover(Artifact::factory()->for($this->project)->download()->create());

    $this->get(route('project.cover', $project))->assertNotFound();
});

it('keeps the file from the Agent', function () {
    Sanctum::actingAs(User::factory()->agent()->create(), ['*']);
    $hidden = storedImage($this->project, 'Hidden photo', ArtifactPlacement::CreatorOnly);
    $shown = storedImage($this->project, 'Homepage mockup', ArtifactPlacement::Stage);
    $thread = Comment::factory()->for($hidden)->create(['body' => 'About the hidden photo']);
    Comment::factory()->for($shown)->create(['body' => 'About the mockup']);
    $project = ['project' => $this->project->id];

    AtelierAgentServer::tool(ListArtifacts::class, $project)->assertSee('Homepage mockup')->assertDontSee('Hidden photo');
    AtelierAgentServer::tool(ListProjects::class)->assertSee('"artifacts":1');
    foreach ([ProjectThreads::class, FeedbackDigestTool::class] as $tool) {
        AtelierAgentServer::tool($tool, $project)
            ->assertSee('About the mockup')
            ->assertDontSee('About the hidden photo')
            ->assertDontSee('Hidden photo');
    }
    AtelierAgentServer::tool(ReadArtifact::class, ['artifact' => $hidden->id])->assertHasErrors(['Artifact not found.']);
    AtelierAgentServer::tool(ReplyToThread::class, ['thread' => $thread->id, 'body' => 'Hi'])->assertHasErrors(['Thread not found.']);
});

it('leaves every artifact with a place of its own after the Agent reorders', function () {
    Sanctum::actingAs(User::factory()->agent()->create(), ['*']);
    $a = storedImage($this->project, 'A', ArtifactPlacement::Stage);
    $hidden = storedImage($this->project, 'Hidden photo', ArtifactPlacement::CreatorOnly);
    $b = storedImage($this->project, 'B', ArtifactPlacement::Stage);
    $c = storedImage($this->project, 'C', ArtifactPlacement::Download);
    $reorder = fn (array $order) => AtelierAgentServer::tool(ReorderArtifacts::class, ['project' => $this->project->id, 'order' => $order]);
    $places = fn (): array => $this->project->artifacts()->pluck('sort_order', 'title')->all();

    $reorder([$c->id, $a->id, $b->id])->assertHasNoErrors()->assertSee(json_encode([$c->id, $a->id, $b->id]));
    expect($places())->toBe(['C' => 1, 'Hidden photo' => 2, 'A' => 3, 'B' => 4]);

    // A partial order moves what it names to the front; the rest follows as it stood.
    $reorder([$b->id])->assertHasNoErrors();
    expect($places())->toBe(['B' => 1, 'Hidden photo' => 2, 'C' => 3, 'A' => 4]);

    $reorder([$a->id, $hidden->id])->assertHasErrors(['The order must reference only artifacts in this project.']);
});

it('closes a rail that was open when the file became Creator only, and keeps its Comments', function () {
    $file = storedImage($this->project, 'Photo', ArtifactPlacement::Stage);
    $root = Comment::factory()->for($file)->create(['body' => 'An earlier remark']);
    $draft = ['draft' => 'Too late', 'draftAnchor' => ['type' => 'image_region', 'x' => 50, 'y' => 50]];
    $this->actingAs($this->creator);
    $openRail = fn () => Livewire::test(ArtifactComments::class, ['artifact' => $file->refresh()])->assertSee('An earlier remark');
    $rails = collect(range(1, 5))->map($openRail);

    $file->update(['placement' => ArtifactPlacement::CreatorOnly]);

    $rails[0]->set('draft', 'Too late')->assertNotFound();
    $rails[1]->call('reply', $root->id)->assertNotFound();
    $rails[2]->call('$refresh')->assertNotFound();
    $rails[3]->call('resolve', $root->id)->assertNotFound();
    $rails[4]->call('markThreadSeen', $root->id)->assertNotFound();
    expect(Comment::count())->toBe(1)
        ->and($root->fresh()->isResolved())->toBeFalse();
    $this->assertDatabaseEmpty('comment_reads');

    $file->update(['placement' => ArtifactPlacement::Stage]);
    $openRail()->set($draft)->call('postComment')->assertHasNoErrors()->assertSee('Too late');
});

it('does not raise the reply banner for a file that does not open on the stage', function (ArtifactPlacement $placement) {
    $client = User::factory()->client()->create();
    foreach (['Mockup' => ArtifactPlacement::Stage, 'Photo' => $placement] as $title => $place) {
        $thread = Comment::factory()->for(storedImage($this->project, $title, $place))->for($client, 'author')->create();
        Comment::factory()->replyTo($thread)->for($this->creator, 'author')->create();
    }
    session(['atelier.commenter' => $client->id]);

    Livewire::test(ReplyBanner::class, ['project' => $this->project])->assertSee('You have 1 new reply');

    $this->project->artifacts()->firstWhere('title', 'Mockup')->delete();
    Livewire::test(ReplyBanner::class, ['project' => $this->project->fresh()])->assertDontSee('new repl');
})->with([ArtifactPlacement::CreatorOnly, ArtifactPlacement::Download]);

it('links a Comment on the file to a page that opens', function (ArtifactPlacement $placement) {
    $file = storedImage($this->project, 'Photo', $placement);
    $comment = Comment::factory()->for($file)->create();
    $this->creator->notify(new ArtifactCommentPosted($comment));
    $this->actingAs($this->creator);
    $dead = route('project.artifact', [$this->project, $file]);
    $target = route('admin.projects.manage', $this->project);

    foreach ([
        Livewire::test(Dashboard::class),
        Livewire::test(Show::class, ['user' => $comment->author]),
        Livewire::test(CommentsIndex::class),
    ] as $page) {
        $page->assertSeeHtml('href="'.$target.'"')->assertDontSeeHtml($dead);
    }

    Livewire::test(NotificationBell::class)
        ->call('markRead', $this->creator->notifications()->sole()->id)
        ->assertRedirect($target);
    $this->get($target)->assertOk();
})->with([ArtifactPlacement::CreatorOnly, ArtifactPlacement::Download]);

it('puts a project with only Creator only files under needs content', function () {
    storedImage($this->project, 'Hidden photo', ArtifactPlacement::CreatorOnly);
    $dashboard = Livewire::actingAs($this->creator)->test(Dashboard::class);

    expect($dashboard->get('needsContent')->pluck('id')->all())->toBe([$this->project->id])
        ->and($dashboard->get('readyToShare'))->toBeEmpty();
    $dashboard->assertDontSee('No artifacts yet');

    storedImage($this->project, 'Price list', ArtifactPlacement::Download);
    $dashboard = Livewire::test(Dashboard::class);
    expect($dashboard->get('needsContent'))->toBeEmpty()
        ->and($dashboard->get('readyToShare')->pluck('id')->all())->toBe([$this->project->id]);
});

it('does not publish the file from an edit form that was opened before the change', function () {
    $file = storedImage($this->project, 'Photo', ArtifactPlacement::Stage);
    $form = Livewire::actingAs($this->creator)->test(ArtifactsManager::class, ['project' => $this->project])
        ->call('startEdit', $file->id);

    $file->update(['placement' => ArtifactPlacement::CreatorOnly]);
    $form->set('artifactTitle', 'New title')->call('save')->assertHasNoErrors();

    expect($file->fresh())
        ->title->toBe('New title')
        ->placement->toBe(ArtifactPlacement::CreatorOnly);
});

it('does not push a Reply that was still in the queue when the file left the stage', function () {
    $client = User::factory()->client()->create();
    $file = storedImage($this->project, 'Photo', ArtifactPlacement::Stage);
    $thread = Comment::factory()->for($file)->for($client, 'author')->create();
    $push = new ReplyOnYourThread(Comment::factory()->replyTo($thread)->create());

    expect($push->shouldSend($client, WebPushChannel::class))->toBeTrue();

    $file->update(['placement' => ArtifactPlacement::CreatorOnly]);
    $queued = unserialize(serialize($push));

    expect($queued->shouldSend($client, WebPushChannel::class))->toBeFalse();
});

it('links the email and the push to a Creator to a page that opens', function () {
    $file = storedImage($this->project, 'Photo', ArtifactPlacement::CreatorOnly);
    $notification = new ArtifactCommentPosted(Comment::factory()->for($file)->create());
    $target = route('admin.projects.manage', $this->project);

    expect($notification->toMail($this->creator)->actionUrl)->toBe($target)
        ->and($notification->toWebPush($this->creator, $notification)->toArray()['data']['url'])->toBe($target);
});
