{{-- Edit and Delete for one Comment in an admin list. Needs ModeratesCommentList on the component. --}}
@props(['comment'])

<div class="flex shrink-0 items-center justify-end gap-0.5">
    <flux:button size="xs" variant="ghost" icon="pencil-square" aria-label="Edit comment"
        wire:click="startEditing({{ $comment->id }})" />
    <flux:button size="xs" variant="ghost" icon="trash" aria-label="Delete comment"
        wire:click="deleteComment({{ $comment->id }})"
        wire:confirm="{{ $comment->deletionPrompt() }}" />
</div>
