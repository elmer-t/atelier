<?php

use App\Models\Artifact;
use App\Models\Project;
use App\Models\User;

it('lists only active public projects on the index', function () {
    $public = Project::factory()->public()->create(['title' => 'Public One']);
    $private = Project::factory()->private()->create(['title' => 'Secret']);
    $archivedPublic = Project::factory()->public()->archived()->create(['title' => 'Old Public']);

    $this->get(route('home'))
        ->assertOk()
        ->assertSee('Public One')
        ->assertDontSee('Secret')
        ->assertDontSee('Old Public');
});

it('opens a public project without a password', function () {
    $project = Project::factory()->public()->create();
    Artifact::factory()->for($project)->markdown('# Hello world')->create(['title' => 'Brief']);

    $this->get(route('project.show', $project))
        ->assertOk()
        ->assertSee('Hello world');
});

it('redirects a private project to the password gate', function () {
    $project = Project::factory()->private()->create();

    $this->get(route('project.show', $project))
        ->assertRedirect(route('project.gate', $project));
});

// The Creator set the password and reads every project from the admin area, so the
// gate would only stand between them and their own content — notably when following
// a comment link out of the Users panel (#30).
it('lets a signed-in creator past the password gate', function () {
    $project = Project::factory()->private()->create();
    $artifact = Artifact::factory()->for($project)->markdown('# Brief')->create(['title' => 'Brief']);

    $this->actingAs(User::factory()->create());

    $this->get(route('project.artifact', ['project' => $project, 'artifact' => $artifact]))
        ->assertOk()
        ->assertSee('Brief');
});

it('still hard-disables an archived project for a signed-in creator', function () {
    $project = Project::factory()->public()->archived()->create();

    $this->actingAs(User::factory()->create());

    $this->get(route('project.show', $project))->assertNotFound();
});

it('does not count a creator reading their own project as a view', function () {
    $project = Project::factory()->public()->create();
    Artifact::factory()->for($project)->markdown('# Brief')->create();

    $this->actingAs(User::factory()->create());

    $this->get(route('project.show', $project))->assertOk();

    expect($project->fresh()->view_count)->toBe(0)
        ->and($project->fresh()->last_viewed_at)->toBeNull();
});

it('rejects an incorrect password', function () {
    $project = Project::factory()->private('letmein')->create();

    $this->from(route('project.gate', $project))
        ->post(route('project.unlock', $project), ['password' => 'wrong'])
        ->assertRedirect(route('project.gate', $project))
        ->assertSessionHasErrors('password');

    $this->get(route('project.show', $project))->assertRedirect(route('project.gate', $project));
});

it('unlocks a private project with the correct password and persists the session', function () {
    $project = Project::factory()->private('letmein')->create();
    Artifact::factory()->for($project)->markdown('# Confidential brief')->create();

    $this->post(route('project.unlock', $project), ['password' => 'letmein'])
        ->assertRedirect(route('project.show', $project));

    $this->get(route('project.show', $project))
        ->assertOk()
        ->assertSee('Confidential brief');
});

it('hard-disables archived projects even by direct link', function () {
    $project = Project::factory()->public()->archived()->create();

    $this->get(route('project.show', $project))->assertNotFound();
    $this->get(route('project.gate', $project))->assertNotFound();
});

it('hard-disables a project past its expiry', function () {
    $project = Project::factory()->public()->expired()->create();

    $this->get(route('project.show', $project))->assertNotFound();
    $this->get(route('project.gate', $project))->assertNotFound();
});

it('keeps a project reachable before its expiry and after clearing it', function () {
    $project = Project::factory()->public()->expiresAt(now()->addDay())->create();
    Artifact::factory()->for($project)->markdown('# Still live')->create();

    $this->get(route('project.show', $project))->assertOk()->assertSee('Still live');

    // Move expiry into the past → 404, then clear it → reachable again.
    $project->forceFill(['expires_at' => now()->subMinute()])->save();
    $this->get(route('project.show', $project))->assertNotFound();

    $project->forceFill(['expires_at' => null])->save();
    $this->get(route('project.show', $project))->assertOk()->assertSee('Still live');
});

it('records first and last viewed timestamps when a project is opened', function () {
    $project = Project::factory()->public()->create();
    Artifact::factory()->for($project)->markdown('# Hi')->create();

    $project->refresh();
    expect($project->last_viewed_at)->toBeNull()
        ->and($project->view_count)->toBe(0);

    $this->get(route('project.show', $project))->assertOk();

    $project->refresh();
    expect($project->first_viewed_at)->not->toBeNull()
        ->and($project->last_viewed_at)->not->toBeNull()
        ->and($project->view_count)->toBe(1);

    $firstViewedAt = $project->first_viewed_at;

    $this->get(route('project.show', $project))->assertOk();

    $project->refresh();
    expect($project->view_count)->toBe(2)
        ->and($project->first_viewed_at->equalTo($firstViewedAt))->toBeTrue();
});

it('does not touch updated_at when a project is merely viewed', function () {
    $project = Project::factory()->public()->create();
    Artifact::factory()->for($project)->markdown('# Hi')->create();

    // Pretend the project was last edited a while ago, reading back the value
    // the database actually stored (column precision may differ from memory).
    $project->forceFill(['updated_at' => now()->subWeek()])->saveQuietly();
    $project->refresh();
    $editedAt = $project->updated_at;

    $this->travel(1)->days();

    $this->get(route('project.show', $project))->assertOk();

    $project->refresh();
    expect($project->view_count)->toBe(1)
        ->and($project->last_viewed_at)->not->toBeNull()
        ->and($project->updated_at->equalTo($editedAt))->toBeTrue();
});

it('invalidates the viewer session when the password is rotated', function () {
    $project = Project::factory()->private('first')->create();

    $this->post(route('project.unlock', $project), ['password' => 'first'])
        ->assertRedirect(route('project.show', $project));
    $this->get(route('project.show', $project))->assertOk();

    // Rotate the password: existing session should no longer be valid.
    $project->setPassword('second');

    $this->get(route('project.show', $project))->assertRedirect(route('project.gate', $project));
});

it('lists only projects whose link still opens on the public index', function (string $view) {
    Project::factory()->public()->expired()->create(['title' => 'Expired Showcase']);
    Project::factory()->public()->expiresAt(now()->addDay())->create(['title' => 'Expiring Showcase']);
    Project::factory()->public()->create(['title' => 'Lasting Showcase']);

    $this->get(route('home', ['view' => $view]))
        ->assertOk()
        ->assertDontSee('Expired Showcase')
        ->assertSee('Expiring Showcase')
        ->assertSee('Lasting Showcase');
})->with(['grid', 'list']);
