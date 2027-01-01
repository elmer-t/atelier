<?php

use App\Enums\ArtifactPlacement;
use App\Livewire\Admin\Projects\ArtifactsManager;
use App\Models\Artifact;
use App\Models\Project;
use App\Models\User;
use App\Services\ImageMetadataRemover;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');
    $this->project = Project::factory()->public()->create();
    $this->actingAs(User::factory()->create());
});

function artifactForm(Project $project): Testable
{
    return Livewire::test(ArtifactsManager::class, ['project' => $project]);
}

/** A file artifact as it was stored before Atelier removed metadata. */
function storedWithMetadata(Project $project, string $name): Artifact
{
    $path = "artifacts/{$project->id}/{$name}";
    Storage::disk('local')->put($path, imageFixture($name));

    return Artifact::factory()->for($project)->file()->create([
        'original_filename' => $name,
        'stored_path' => $path,
        'mime_type' => 'image/'.str_replace('jpg', 'jpeg', pathinfo($name, PATHINFO_EXTENSION)),
        'size_bytes' => strlen(imageFixture($name)),
        'updated_at' => now()->subMonth(),
    ]);
}

it('sends an uploaded photo without its metadata from every address', function (ArtifactPlacement $placement) {
    artifactForm($this->project)
        ->call('startCreate', 'file')
        ->set('artifactTitle', 'Photo')
        ->set('file', UploadedFile::fake()->createWithContent('photo.jpg', imageFixture('photo.jpg')))
        ->set('placement', $placement->value)
        ->call('save')
        ->assertHasNoErrors();

    $artifact = $this->project->artifacts()->sole();
    $this->project->forceFill(['header_artifact_id' => $artifact->id])->save();
    $addresses = [
        route('project.cover', $this->project),
        route('admin.projects.artifact-preview', [$this->project, $artifact]),
    ];

    if ($placement !== ArtifactPlacement::CreatorOnly) {
        $addresses[] = route('project.artifact.file', [$this->project, $artifact]);
        $addresses[] = route('project.artifact.download', [$this->project, $artifact]);
    }

    foreach ($addresses as $address) {
        $image = $this->get($address)->assertOk()->streamedContent();

        expect($image)->toStartWith("\xFF\xD8\xFF")
            ->and($image)->not->toContain('SECRET')
            ->and($artifact->size_bytes)->toBe(strlen($image));
    }
})->with(ArtifactPlacement::cases());

it('goes by the content of the file, not by its extension', function () {
    artifactForm($this->project)
        ->call('startCreate', 'file')
        ->set('artifactTitle', 'Photo')
        ->set('file', UploadedFile::fake()->createWithContent('photo.png', imageFixture('photo.webp')))
        ->call('save')
        ->assertHasNoErrors();

    expect(Storage::disk('local')->get($this->project->artifacts()->sole()->stored_path))->not->toContain('SECRET');
});

it('cleans the image that replaces another file', function () {
    $artifact = storedWithMetadata($this->project, 'photo.png');

    artifactForm($this->project)
        ->call('startEdit', $artifact->id)
        ->set('file', UploadedFile::fake()->createWithContent('new.jpg', imageFixture('photo.jpg')))
        ->call('save')
        ->assertHasNoErrors();

    expect(Storage::disk('local')->get($artifact->fresh()->stored_path))
        ->toStartWith("\xFF\xD8\xFF")
        ->not->toContain('SECRET');
});

it('sends an image in markdown without its metadata', function () {
    $form = artifactForm($this->project)
        ->call('startCreate', 'markdown')
        ->set('image', UploadedFile::fake()->createWithContent('photo.jpg', imageFixture('photo.jpg')))
        ->call('uploadImage')
        ->assertHasNoErrors();

    preg_match('/!\[\]\((.+)\)/', $form->get('body'), $match);

    expect($this->get($match[1])->assertOk()->streamedContent())
        ->toStartWith("\xFF\xD8\xFF")
        ->not->toContain('SECRET');
});

it('refuses a damaged image and keeps the existing file', function () {
    $artifact = storedWithMetadata($this->project, 'photo.png');
    $damaged = UploadedFile::fake()->createWithContent('new.jpg', substr(imageFixture('photo.jpg'), 0, 600));

    $form = artifactForm($this->project)
        ->call('startEdit', $artifact->id)
        ->set('artifactTitle', 'New title')
        ->set('file', $damaged)
        ->call('save')
        ->assertHasErrors('file')
        ->assertSee('The system cannot read this image.')
        ->assertSet('file', null);

    expect(substr_count($form->html(), 'The system cannot read this image.'))->toBe(1);

    expect($artifact->fresh())
        ->title->toBe($artifact->title)
        ->original_filename->toBe('photo.png')
        ->and(Storage::disk('local')->allFiles('artifacts'))->toBe([$artifact->stored_path]);
});

it('refuses a damaged image for markdown', function () {
    artifactForm($this->project)
        ->call('startCreate', 'markdown')
        ->set('image', UploadedFile::fake()->createWithContent('new.jpg', substr(imageFixture('photo.jpg'), 0, 600)))
        ->call('uploadImage')
        ->assertHasErrors('image')
        ->assertSet('body', '');

    expect(Storage::disk('local')->allFiles('markdown-images'))->toBe([]);
});

it('stores a file of another type as it is', function () {
    $pdf = "%PDF-1.7\n1 0 obj << /Author (Someone) >> endobj\n%%EOF\n";

    artifactForm($this->project)
        ->call('startCreate', 'file')
        ->set('artifactTitle', 'Offer')
        ->set('file', UploadedFile::fake()->createWithContent('offer.pdf', $pdf))
        ->call('save')
        ->assertHasNoErrors();

    expect(Storage::disk('local')->get($this->project->artifacts()->sole()->stored_path))->toBe($pdf);
});

describe('atelier:remove-image-metadata', function () {
    beforeEach(function () {
        $this->photo = storedWithMetadata($this->project, 'photo.jpg');
        $this->markdownImage = "markdown-images/{$this->project->id}/drawing.gif";
        Storage::disk('local')->put($this->markdownImage, imageFixture('animated.gif'));
    });

    it('cleans the stored files and markdown images, once', function () {
        $changedAt = $this->photo->fresh()->updated_at;

        $this->artisan('atelier:remove-image-metadata --force')
            ->expectsOutput('Removed the metadata from 2 image(s).')
            ->assertSuccessful();

        $photo = Storage::disk('local')->get($this->photo->stored_path);
        expect($photo)->not->toContain('SECRET')
            ->and(Storage::disk('local')->get($this->markdownImage))->not->toContain('SECRET')
            ->and($this->photo->fresh())
            ->size_bytes->toBe(strlen($photo))
            ->updated_at->toEqual($changedAt);

        $this->artisan('atelier:remove-image-metadata --force')
            ->expectsOutput('No stored image has metadata.')
            ->assertSuccessful();
        expect(Storage::disk('local')->get($this->photo->stored_path))->toBe($photo);
    });

    it('changes nothing in a dry run', function () {
        $this->artisan('atelier:remove-image-metadata --dry-run')
            ->expectsOutput("[dry-run] would clean {$this->photo->stored_path}")
            ->expectsOutput("[dry-run] would clean {$this->markdownImage}")
            ->expectsOutput('Would remove the metadata from 2 image(s).')
            ->assertSuccessful();

        expect(Storage::disk('local')->get($this->photo->stored_path))->toBe(imageFixture('photo.jpg'))
            ->and(Storage::disk('local')->get($this->markdownImage))->toBe(imageFixture('animated.gif'))
            ->and($this->photo->fresh()->size_bytes)->toBe(strlen(imageFixture('photo.jpg')));
    });

    it('asks first, because it cannot be undone', function () {
        $this->artisan('atelier:remove-image-metadata')
            ->expectsConfirmation('Remove the metadata from all stored images? This cannot be undone.', 'no')
            ->expectsOutput('Aborted.')
            ->assertSuccessful();

        expect(Storage::disk('local')->get($this->photo->stored_path))->toBe(imageFixture('photo.jpg'));
    });

    it('names a damaged and a missing file, and does the others', function () {
        $damaged = storedWithMetadata($this->project, 'photo.png');
        Storage::disk('local')->put($damaged->stored_path, $content = substr(imageFixture('photo.png'), 0, 900));
        $missing = storedWithMetadata($this->project, 'photo.webp');
        Storage::disk('local')->delete($missing->stored_path);

        $this->artisan('atelier:remove-image-metadata --force')
            ->expectsOutput("Not cleaned, the image is damaged: {$damaged->stored_path}")
            ->expectsOutput("Not cleaned, the file is missing: {$missing->stored_path}")
            ->expectsOutput('Removed the metadata from 2 image(s).')
            ->assertFailed();

        expect(Storage::disk('local')->get($damaged->stored_path))->toBe($content)
            ->and(Storage::disk('local')->get($this->photo->stored_path))->not->toContain('SECRET');
    });

    it('names a file that it cannot open, and does the others', function () {
        $this->mock(ImageMetadataRemover::class)
            ->shouldReceive('remove')->with(Storage::disk('local')->path($this->photo->stored_path))->andThrow(new RuntimeException)
            ->shouldReceive('remove')->with(Storage::disk('local')->path($this->markdownImage))->andReturnTrue();

        $this->artisan('atelier:remove-image-metadata --force')
            ->expectsOutput("Not cleaned, no access to the file: {$this->photo->stored_path}")
            ->expectsOutput('Removed the metadata from 1 image(s).')
            ->assertFailed();
    });

    it('leaves other files alone', function () {
        Storage::disk('local')->put("artifacts/{$this->project->id}/offer.pdf", '%PDF-1.7 /Author (Someone)');
        Artifact::factory()->for($this->project)->file(ArtifactPlacement::Download)
            ->create(['stored_path' => $path = "artifacts/{$this->project->id}/offer.pdf"]);

        $this->artisan('atelier:remove-image-metadata --force')
            ->expectsOutput('Removed the metadata from 2 image(s).')
            ->assertSuccessful();

        expect(Storage::disk('local')->get($path))->toBe('%PDF-1.7 /Author (Someone)');
    });
});
