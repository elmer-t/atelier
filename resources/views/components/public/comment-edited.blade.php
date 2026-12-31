{{-- Shown to everyone who can see the Comment, so an edit never passes for the author's own words. --}}
@props(['comment'])

@if ($comment->isEdited())
    <p class="mt-0.5 text-[11px] text-zinc-400 dark:text-zinc-500">{{ $comment->editedLabel() }}</p>
@endif
