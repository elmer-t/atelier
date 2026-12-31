<?php

use App\Models\Artifact;
use App\Models\Comment;
use App\Models\Project;

/**
 * A ```mermaid fence is drawn in the browser (#49): the server only ever sends the
 * sanitized code block, so nothing about the drawing is reachable from a feature test.
 *
 * `html[data-diagrams=ready]` is set once every diagram on the page has been drawn or
 * given up on. `assertPresent()` waits for it, so each test asks for it first.
 */
beforeEach(function () {
    $this->project = Project::factory()->public()->create();
});

function stagePage(Project $project, string $markdown): array
{
    $artifact = Artifact::factory()->for($project)->markdown($markdown)->create();

    // Relative, so the visit reaches the test server and not a configured APP_URL.
    return [$artifact, route('project.artifact', [$project, $artifact], absolute: false)];
}

const FLOWCHART = <<<'MD'
```mermaid
flowchart LR
    Brief --> Concept --> Feedback
```
MD;

it('draws a mermaid block as a diagram and leaves other code blocks alone', function () {
    [, $url] = stagePage($this->project, "# Flow\n\n".FLOWCHART."\n\n```php\necho 'still code';\n```\n");

    visit($url)
        ->assertPresent('html[data-diagrams="ready"]')
        ->assertCount('[data-artifact-stage] figure[data-diagram="drawn"] svg', 1)
        // The source is gone from the page; the other block is still a code block.
        ->assertMissing('[data-artifact-stage] code.language-mermaid')
        ->assertCount('[data-artifact-stage] pre', 1)
        ->assertSee("echo 'still code';")
        ->assertNoJavaScriptErrors();
});

it('downloads no mermaid code for a page without a diagram', function () {
    [, $plainUrl] = stagePage($this->project, "# Plain\n\n```php\necho 'code';\n```\n");
    [, $diagramUrl] = stagePage($this->project, FLOWCHART);

    $scripts = "performance.getEntriesByType('resource').filter((entry) => entry.name.endsWith('.js') && entry.name.includes('/build/')).length";

    $plain = visit($plainUrl)->assertSee('Plain')->assertMissing('figure[data-diagram]');
    $plain->script('new Promise((resolve) => setTimeout(resolve, 500))');
    $plainCount = $plain->script($scripts);

    $diagram = visit($diagramUrl)->assertPresent('html[data-diagrams="ready"]');
    $diagramCount = $diagram->script($scripts);

    // The entry script alone on a plain page; the mermaid chunks only with a diagram.
    expect($plainCount)->toBe(1)
        ->and($diagramCount)->toBeGreaterThan(1);
});

it('shows the source and a message for a diagram that will not draw', function () {
    [, $url] = stagePage($this->project, "```mermaid\nflowchart LR\n    A --> --> ]]\n```\n\n".FLOWCHART);

    visit($url)
        ->assertPresent('html[data-diagrams="ready"]')
        ->assertCount('figure[data-diagram="drawn"] svg', 1)
        ->assertCount('pre[data-diagram-failed] code.language-mermaid', 1)
        ->assertSee('A --> --> ]]')
        ->assertSee('This diagram could not be drawn.')
        ->assertNoJavaScriptErrors();
});

it('keeps a wide diagram inside the article column', function () {
    $steps = implode(' --> ', array_map(fn (int $n): string => "S{$n}[Step number {$n}]", range(1, 14)));
    [, $url] = stagePage($this->project, "```mermaid\nflowchart LR\n    {$steps}\n```\n");

    $page = visit($url)->resize(390, 844)->assertPresent('html[data-diagrams="ready"]');

    $overflow = $page->script("document.querySelector('figure[data-diagram] svg').getBoundingClientRect().width - document.querySelector('[data-artifact-stage]').getBoundingClientRect().width");

    expect($overflow)->toBeLessThanOrEqual(0);
});

it('draws the diagram again when the appearance changes', function () {
    [, $url] = stagePage($this->project, FLOWCHART);

    $page = visit($url)->assertPresent('html[data-diagrams="ready"]');

    $svg = "document.querySelector('figure[data-diagram] svg').outerHTML";
    $light = $page->script($svg);

    $page->script("(() => { delete document.documentElement.dataset.diagrams; document.documentElement.classList.add('dark'); })()");
    $page->assertPresent('html[data-diagrams="ready"]');

    expect($page->script($svg))->not->toBe($light);
});

it('keeps comment anchors on the prose and off the diagram', function () {
    $paragraph = 'Concept is where the client first sees the direction we propose.';
    [$artifact, $url] = stagePage($this->project, FLOWCHART."\n\n".$paragraph."\n");

    // "Concept" is a label in the diagram and a word in the paragraph below it. The
    // anchor search reads the stage top down, so it meets the diagram first.
    $thread = Comment::factory()->for($artifact)->create([
        'anchor' => ['type' => 'text_range', 'quote' => 'Concept'],
    ]);

    $page = visit($url)->assertPresent('html[data-diagrams="ready"]');

    // The first anchor pass can run before the diagram is drawn. Every later one (a
    // new Thread, a reply) runs on this event and meets the drawn labels, so the
    // search is run once more here before anything is asserted.
    $page->script("new Promise((resolve) => { window.dispatchEvent(new CustomEvent('threads-updated')); setTimeout(resolve, 300); })");

    $page->assertCount('[data-artifact-stage] p mark[data-comment-id="'.$thread->id.'"]', 1)
        ->assertMissing('figure[data-diagram] mark')
        ->assertMissing('figure[data-diagram] .comment-gutter-pin')
        ->assertNoJavaScriptErrors();
});
