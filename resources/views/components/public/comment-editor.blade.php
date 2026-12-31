{{-- Takes the place of a Comment's body on the feedback rail while the Creator edits it. --}}
<div class="mt-1" x-on:click.stop>
    <flux:textarea wire:model="editedBody" rows="3" aria-label="{{ __('Edit comment') }}" class="text-sm" />
    <flux:error name="editedBody" />
    <div class="mt-2 flex items-center gap-2">
        <flux:button size="xs" variant="primary" wire:click="saveEdit">{{ __('Save') }}</flux:button>
        <flux:button size="xs" variant="ghost" wire:click="cancelEdit">{{ __('Cancel') }}</flux:button>
    </div>
</div>
