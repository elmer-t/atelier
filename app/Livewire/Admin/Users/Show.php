<?php

namespace App\Livewire\Admin\Users;

use App\Http\Middleware\EnsureProjectAccessible;
use App\Livewire\Concerns\ManagesUserAccounts;
use App\Livewire\Concerns\ModeratesCommentList;
use App\Models\Comment;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * One person's page: who they are, everything they have said, and the two actions
 * that apply to a Client — deactivate or delete (#30). There is deliberately no way
 * to edit someone else's name or email here; a Creator edits their own under Settings.
 *
 * Their Comments can be edited and deleted here as on the Comments page (#50), and each
 * one links to where its feedback can be read (`Artifact::feedbackUrl()`). A signed-in
 * Creator skips the project password gate ({@see EnsureProjectAccessible}), so a link to
 * the stage does not bounce to the unlock screen.
 */
#[Title('User')]
class Show extends Component
{
    use ManagesUserAccounts;
    use ModeratesCommentList;

    public User $user;

    private const PER_PAGE = 20;

    public function mount(User $user): void
    {
        $this->authorize('view', $user);

        $this->user = $user;
    }

    /**
     * Everything this User has written, newest first, with enough of the artifact
     * and project loaded to render a deep link without an N+1.
     *
     * @return LengthAwarePaginator<int, Comment>
     */
    #[Computed]
    public function comments(): LengthAwarePaginator
    {
        return $this->moderatedComments()
            ->with(['artifact.project', 'parent', 'editor'])
            ->withCount('replies')
            ->latest()
            ->latest('id')
            ->paginate(self::PER_PAGE);
    }

    /**
     * @return HasMany<Comment, User>
     */
    protected function moderatedComments(): HasMany
    {
        return $this->user->comments();
    }

    public function deactivate(): void
    {
        $this->deactivateAccount($this->user);
    }

    public function reactivate(): void
    {
        $this->reactivateAccount($this->user);
    }

    /**
     * There is nothing left to show once this User is gone, so the Creator lands
     * back on the list.
     */
    public function delete(): void
    {
        $this->deleteAccount($this->user);

        $this->redirectRoute('admin.users', navigate: true);
    }

    public function render(): View
    {
        return view('livewire.admin.users.show');
    }
}
