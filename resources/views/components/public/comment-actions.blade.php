{{-- Edit and Delete for one Comment on the feedback rail. The caller shows it to a Creator only. --}}
@props(['comment'])

<button type="button" wire:click.stop="startEditing({{ $comment->id }})"
    class="text-[11px] font-medium text-zinc-500 underline-offset-4 transition hover:text-zinc-900 hover:underline dark:text-zinc-400 dark:hover:text-zinc-100">{{ __('Edit') }}</button>
<button type="button" wire:click.stop="deleteComment({{ $comment->id }})"
    wire:confirm="{{ $comment->deletionPrompt() }}"
    class="text-[11px] font-medium text-red-600 underline-offset-4 transition hover:underline dark:text-red-400">{{ __('Delete') }}</button>
