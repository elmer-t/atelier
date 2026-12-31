<?php

namespace App\Http\Controllers;

use App\Enums\ProjectVisibility;
use App\Models\Project;
use Illuminate\View\View;

class PublicIndexController extends Controller
{
    /**
     * The public index lists the public projects whose link works. Private, archived
     * and expired projects never appear here. See docs/atelier.specs.md §7.3.
     */
    public function __invoke(): View
    {
        $projects = Project::query()
            ->reachable()
            ->where('visibility', ProjectVisibility::Public)
            ->withCount('sharedArtifacts as artifacts_count')
            ->with('headerArtifact')
            ->latest()
            ->get();

        return view('public.index', ['projects' => $projects]);
    }
}
