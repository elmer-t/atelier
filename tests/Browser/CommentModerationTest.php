<?php

use App\Models\Artifact;
use App\Models\Comment;
use App\Models\Project;
use App\Models\User;

/*
 * The highlight a Comment draws in the artifact lives outside the rail's component, so
 * only a browser shows whether it goes when the Comment does (#50).
 */

beforeEach(function () {
    $this->artifact = Artifact::factory()
        ->for(Project::factory()->public()->create())
        ->markdown("# Brief\n\nThe hero section opens with a long sentence about the harbor.\n\nThe footer lists the contact details of the studio.")
        ->create();
    $this->hero = Comment::factory()->for($this->artifact)->create([
        'body' => 'Shorten this',
        'anchor' => ['type' => 'text_range', 'quote' => 'a long sentence'],
    ]);
    $this->footer = Comment::factory()->for($this->artifact)->create([
        'body' => 'Add a map',
        'anchor' => ['type' => 'text_range', 'quote' => 'the contact details'],
    ]);
    $this->url = route('project.artifact', [$this->artifact->project, $this->artifact], absolute: false);
});

it('drops the highlight in the artifact when its Comment is deleted', function () {
    $this->actingAs(User::factory()->create());

    $page = visit($this->url)->assertCount('[data-artifact-stage] mark[data-comment-id]', 2);
    // A reload would lose this, and with it the point of the test.
    $page->script('window.confirm = () => true; window.sameLoad = true;');

    $page->click("[wire\\:click\\.stop=\"deleteComment({$this->hero->id})\"]")
        ->assertDontSee('Shorten this')
        ->assertCount('[data-artifact-stage] mark[data-comment-id]', 1)
        ->assertPresent("[data-artifact-stage] mark[data-comment-id=\"{$this->footer->id}\"]")
        ->assertNoJavaScriptErrors();

    expect($page->script('window.sameLoad'))->toBeTrue();
});

it('edits a Comment in place on the rail', function () {
    $this->actingAs(User::factory()->create(['name' => 'The Operator']));

    visit($this->url)
        ->click("[wire\\:click\\.stop=\"startEditing({$this->hero->id})\"]")
        ->fill('.rail-thread textarea', 'Shorten this to one line')
        ->press('Save')
        ->assertSee('Shorten this to one line')
        ->assertSee('Edited by The Operator')
        ->assertCount('[data-artifact-stage] mark[data-comment-id]', 2)
        ->assertNoJavaScriptErrors();
});
