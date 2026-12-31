<?php

namespace App\Livewire\Admin\Comments;

use App\Livewire\Concerns\ModeratesCommentList;
use App\Livewire\Concerns\WithSortableColumns;
use App\Models\Comment;
use App\Models\Project;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Every Comment in this install, root Comments and Replies alike, with the two actions a
 * Creator has on any of them (#50). Archived and expired projects are included: their
 * project page is gone, so this is where their feedback can still be moderated.
 */
#[Title('Comments')]
class Index extends Component
{
    use ModeratesCommentList;
    use WithSortableColumns;

    /**
     * @var array<string, string>
     */
    private const SORTABLE_COLUMNS = [
        'author_name' => 'asc',
        'project_title' => 'asc',
        'artifact_title' => 'asc',
        'created_at' => 'desc',
    ];

    private const PER_PAGE = 20;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    /** The id of the project to narrow to; a string because it comes from a select. */
    #[Url(except: '')]
    public string $project = '';

    /** `open` or `resolved`; anything else shows both. */
    #[Url(except: '')]
    public string $state = '';

    /**
     * @return array<string, string>
     */
    protected function sortableColumns(): array
    {
        return self::SORTABLE_COLUMNS;
    }

    protected function sortableResultProperty(): string
    {
        return 'comments';
    }

    public function mount(): void
    {
        $this->authorize('viewAny', Comment::class);
    }

    /**
     * @return LengthAwarePaginator<int, Comment>
     */
    #[Computed]
    public function comments(): LengthAwarePaginator
    {
        return $this->moderatedComments()
            ->select('comments.*')
            ->addSelect(['project_title' => Project::query()
                ->select('projects.title')
                ->join('artifacts', 'artifacts.project_id', '=', 'projects.id')
                ->whereColumn('artifacts.id', 'comments.artifact_id')])
            ->withAggregate('author', 'name')
            ->withAggregate('artifact', 'title')
            ->withCount('replies')
            ->with(['author', 'editor', 'parent', 'artifact.project'])
            ->when($this->search !== '', fn (Builder $query) => $query->where(
                fn (Builder $inner) => $inner
                    ->whereLike('body', "%{$this->search}%")
                    ->orWhereHas('author', fn (Builder $author) => $author
                        ->whereLike('name', "%{$this->search}%")
                        ->orWhereLike('email', "%{$this->search}%")),
            ))
            ->when((int) $this->project, fn (Builder $query, int $id) => $query
                ->whereRelation('artifact', 'project_id', $id))
            ->when($this->state === 'open', fn (Builder $query) => $query->threadResolved(false))
            ->when($this->state === 'resolved', fn (Builder $query) => $query->threadResolved())
            ->orderBy($this->sortedColumn(), $this->sortedDirection())
            ->latest('id')
            ->paginate(self::PER_PAGE);
    }

    /**
     * @return Collection<int, Project>
     */
    #[Computed]
    public function projects(): Collection
    {
        return Project::query()->orderBy('title')->get(['id', 'title']);
    }

    /**
     * Whether any filter narrows the list, which distinguishes "no feedback yet"
     * from "nothing matches".
     */
    #[Computed]
    public function isFiltered(): bool
    {
        return $this->search !== '' || $this->project !== '' || $this->state !== '';
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'project', 'state');

        $this->resetPage();
        unset($this->comments);
    }

    /**
     * A narrower result set invalidates whichever page the Creator was on.
     */
    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'project', 'state'], true)) {
            $this->resetPage();
        }
    }

    /**
     * @return Builder<Comment>
     */
    protected function moderatedComments(): Builder
    {
        return Comment::query();
    }

    public function render(): View
    {
        return view('livewire.admin.comments.index');
    }
}
