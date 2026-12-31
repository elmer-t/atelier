{{-- What a Comment is and what happened to it, the same in every admin list of Comments. --}}
@props(['comment'])

@if ($comment->isReply())
    <flux:badge size="sm" color="zinc">Reply</flux:badge>
@endif

@if ($comment->threadIsResolved())
    <flux:badge size="sm" color="green">Resolved</flux:badge>
@endif

@if ($comment->isEdited())
    <flux:badge size="sm" color="zinc">{{ $comment->editedLabel() }}</flux:badge>
@endif
