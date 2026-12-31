{{-- The dialog behind ModeratesCommentList. One per list: the component knows which Comment is open. --}}
<flux:modal name="edit-comment" class="w-full md:max-w-lg">
    <form wire:submit="saveEdit" class="space-y-6">
        <div>
            <flux:heading size="lg">Edit comment</flux:heading>
            <flux:subheading>
                Everyone who can see the comment sees that you edited it. The previous text is not kept.
            </flux:subheading>
        </div>

        <flux:textarea wire:model="editedBody" label="Comment" rows="6" />

        <div class="flex justify-end gap-2">
            <flux:modal.close>
                <flux:button variant="ghost">Cancel</flux:button>
            </flux:modal.close>
            <flux:button type="submit" variant="primary">Save</flux:button>
        </div>
    </form>
</flux:modal>
