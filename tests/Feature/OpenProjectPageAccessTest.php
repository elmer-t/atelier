<?php

use App\Livewire\Public\ArtifactComments;
use App\Livewire\Public\ProjectPages;
use App\Livewire\Public\ReplyBanner;
use App\Models\Artifact;
use App\Models\Comment;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

/*
 * A Livewire action goes to Livewire's own address, not to the project page's (#54).
 * `Livewire::test()` skips that address and its middleware, so these tests load the page,
 * take the component's snapshot out of the HTML and post it back as the browser does.
 */

beforeEach(function () {
    $this->client = User::factory()->client()->create();
});

function openProject(Project $project): Artifact
{
    $artifact = Artifact::factory()->for($project)->markdown('# Brief')->create();
    Comment::factory()->for($artifact)->create(['body' => 'An earlier remark']);

    return $artifact;
}

/** The snapshot of one component, as the open page holds it. */
function openPageSnapshot(Artifact $artifact, string $component): string
{
    $html = test()->get(route('project.artifact', [$artifact->project, $artifact]))->assertOk()->getContent();

    preg_match_all('/wire:snapshot="([^"]+)"/', $html, $matches);

    return collect($matches[1])
        ->map(fn (string $snapshot): string => html_entity_decode($snapshot, ENT_QUOTES))
        ->sole(fn (string $snapshot): bool => json_decode($snapshot)->memo->name === app('livewire.factory')->resolveComponentName($component));
}

/**
 * @param  array<string, mixed>  $updates
 * @param  array<int, mixed>  $params
 */
function livewireRequest(string $snapshot, string $method, array $params = [], array $updates = []): TestResponse
{
    // Livewire remembers which routes it has checked for the length of one PHP request;
    // the browser's requests each get their own.
    Livewire::flushState();

    return test()->withHeaders(['X-Livewire' => '1'])->postJson(Livewire::getUpdateUri(), ['components' => [[
        'snapshot' => $snapshot,
        'updates' => $updates,
        'calls' => [['path' => '', 'method' => $method, 'params' => $params]],
    ]]]);
}

/**
 * Every request the feedback rail makes, tried from a page that was already open.
 *
 * @return list<TestResponse>
 */
function tryTheRail(string $rail): array
{
    return [
        livewireRequest($rail, 'postComment', updates: [
            'draft' => 'Posted too late',
            'draftAnchor' => ['type' => 'text_range', 'quote' => 'Brief'],
        ]),
        livewireRequest($rail, 'reply', [Comment::firstOrFail()->id], ['replyDraft' => 'A late reply']),
        livewireRequest($rail, '$refresh'),
    ];
}

dataset('hard-disabled', [
    'archived' => [fn (Project $project) => $project->forceFill(['status' => 'archived'])->save()],
    'expired' => [fn (Project $project) => $project->forceFill(['expires_at' => now()->subMinute()])->save()],
]);

dataset('locked again', [
    'made private' => [
        fn () => Project::factory()->public()->create(),
        fn (Project $project) => $project->forceFill(['visibility' => 'private', 'password_hash' => Hash::make('secret')])->save(),
    ],
    'password changed' => [
        fn () => Project::factory()->private()->create(),
        fn (Project $project) => $project->setPassword('another-secret'),
    ],
]);

it('accepts a comment, a reply and a refresh while the project is open', function () {
    $artifact = openProject(Project::factory()->public()->create());
    $this->withSession(['atelier.commenter' => $this->client->id]);

    foreach (tryTheRail(openPageSnapshot($artifact, ArtifactComments::class)) as $response) {
        $response->assertOk();
    }

    expect(Comment::count())->toBe(3);
});

it('refuses a post, a reply and a refresh once the project is hard-disabled', function (Closure $disable) {
    $artifact = openProject(Project::factory()->public()->create());
    $this->withSession(['atelier.commenter' => $this->client->id]);
    $rail = openPageSnapshot($artifact, ArtifactComments::class);

    $disable($artifact->project);

    foreach (tryTheRail($rail) as $response) {
        $response->assertNotFound()->assertDontSee('An earlier remark');
    }

    expect(Comment::count())->toBe(1);
})->with('hard-disabled');

it('sends a visitor without a valid project session to the password gate', function (Closure $project, Closure $lock) {
    $project = $project();
    $artifact = openProject($project);
    $this->withSession(['atelier.commenter' => $this->client->id, $project->sessionKey() => true]);
    $rail = openPageSnapshot($artifact, ArtifactComments::class);
    // A public project hands out no project session, so there is none to carry over.
    if ($project->isPublic()) {
        session()->forget($project->sessionKey());
    }

    $lock($project);

    foreach (tryTheRail($rail) as $response) {
        $response->assertRedirect(route('project.gate', $project));
    }

    expect(Comment::count())->toBe(1);
})->with('locked again');

it('lets a signed-in Creator post on a private project', function () {
    $artifact = openProject(Project::factory()->private()->create());
    $this->actingAs(User::factory()->create());

    foreach (tryTheRail(openPageSnapshot($artifact, ArtifactComments::class)) as $response) {
        $response->assertOk();
    }

    expect(Comment::count())->toBe(3);
});

it('holds the pages panel and the reply banner to the same rule', function (string $component, string $method) {
    $artifact = openProject(Project::factory()->public()->create());
    $snapshot = openPageSnapshot($artifact, $component);
    livewireRequest($snapshot, $method)->assertOk();

    $artifact->project->forceFill(['status' => 'archived'])->save();

    livewireRequest($snapshot, $method)->assertNotFound();
})->with([
    'pages panel' => [ProjectPages::class, 'refreshAttention'],
    'reply banner' => [ReplyBanner::class, 'dismiss'],
]);
