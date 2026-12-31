<div class="mx-auto w-full max-w-6xl px-6 py-8">
    <div class="mb-6">
        <flux:heading size="xl">Comments</flux:heading>
    </div>

    {{-- Search takes whatever the intrinsically-sized selects leave behind. --}}
    <div class="mb-4 flex flex-wrap items-center gap-2">
        <flux:input
            class="min-w-48 flex-1"
            wire:model.live.debounce.300ms="search"
            icon="magnifying-glass"
            placeholder="Search by text, name or email…"
            clearable
        />

        <flux:select wire:model.live="project" class="w-auto max-w-56 shrink-0" aria-label="Project">
            <flux:select.option value="">All projects</flux:select.option>
            @foreach ($this->projects as $option)
                <flux:select.option value="{{ $option->id }}">{{ $option->title }}</flux:select.option>
            @endforeach
        </flux:select>

        <flux:select wire:model.live="state" class="w-auto shrink-0" aria-label="State">
            <flux:select.option value="">Open and resolved</flux:select.option>
            <flux:select.option value="open">Open</flux:select.option>
            <flux:select.option value="resolved">Resolved</flux:select.option>
        </flux:select>

        @if ($this->isFiltered)
            <flux:button variant="subtle" icon="x-mark" wire:click="clearFilters" class="shrink-0">Clear</flux:button>
        @endif
    </div>

    @if ($this->comments->isEmpty())
        <div class="rounded-xl border border-dashed border-zinc-300 p-12 text-center dark:border-zinc-700">
            @if ($this->isFiltered)
                <flux:text>No comments match these filters.</flux:text>
            @else
                <flux:text>No comments yet. Share a project, and the feedback on it shows up here.</flux:text>
            @endif
        </div>
    @else
        <flux:table :paginate="$this->comments">
            <flux:table.columns>
                <flux:table.column>Comment</flux:table.column>
                <flux:table.column sortable :sorted="$this->sortedColumn() === 'author_name'" :direction="$this->sortedDirection()" wire:click="sort('author_name')">
                    Author
                </flux:table.column>
                <flux:table.column sortable :sorted="$this->sortedColumn() === 'project_title'" :direction="$this->sortedDirection()" wire:click="sort('project_title')">
                    Project
                </flux:table.column>
                <flux:table.column sortable :sorted="$this->sortedColumn() === 'artifact_title'" :direction="$this->sortedDirection()" wire:click="sort('artifact_title')">
                    Artifact
                </flux:table.column>
                <flux:table.column sortable :sorted="$this->sortedColumn() === 'created_at'" :direction="$this->sortedDirection()" wire:click="sort('created_at')">
                    Date
                </flux:table.column>
                <flux:table.column align="end">Actions</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @foreach ($this->comments as $comment)
                    @php($feedbackUrl = $comment->artifact->feedbackUrl())

                    <flux:table.row :key="$comment->id">
                        <flux:table.cell class="min-w-64 whitespace-normal">
                            <p class="line-clamp-3 whitespace-pre-line text-zinc-800 dark:text-zinc-100">{{ $comment->body }}</p>
                            <div class="mt-1 flex flex-wrap gap-1 empty:hidden">
                                <x-admin.comment-badges :comment="$comment" />
                            </div>
                        </flux:table.cell>
                        <flux:table.cell>
                            <a href="{{ route('admin.users.show', $comment->author) }}" wire:navigate class="hover:underline">
                                {{ $comment->author->name }}
                            </a>
                        </flux:table.cell>
                        <flux:table.cell>
                            <span class="block max-w-40 truncate">{{ $comment->artifact->project->title }}</span>
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($feedbackUrl === null)
                                <span class="block max-w-40 truncate">{{ $comment->artifact->title }}</span>
                                <flux:badge size="sm" color="amber">Project unavailable</flux:badge>
                            @else
                                <a href="{{ $feedbackUrl }}" class="block max-w-40 truncate hover:underline">
                                    {{ $comment->artifact->title }}
                                </a>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>{{ $comment->created_at?->diffForHumans() }}</flux:table.cell>
                        <flux:table.cell align="end">
                            <x-admin.comment-actions :comment="$comment" />
                        </flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    @endif

    <x-admin.edit-comment-modal />
</div>
