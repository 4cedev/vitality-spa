<div class="max-w-3xl space-y-6">
    @if ($notice)
        <flux:callout variant="success" icon="check-circle" :heading="$notice" />
    @endif

    <div class="flex items-center justify-between gap-4">
        <flux:text>
            {{ $this->categories->count() }} {{ Str::plural('category', $this->categories->count()) }}
        </flux:text>

        @unless ($showForm)
            <flux:button variant="primary" icon="plus" wire:click="create">Add category</flux:button>
        @endunless
    </div>

    @if ($showForm)
        <div class="rounded-xl border border-zinc-200 p-6 dark:border-zinc-700">
            <flux:heading size="lg" class="mb-4">{{ $editingId ? 'Edit category' : 'New category' }}</flux:heading>

            <form wire:submit="save" class="space-y-4">
                <flux:input wire:model="category_name" label="Category name" placeholder="e.g. Massage Services" autofocus required />

                <flux:text class="text-sm">
                    {{ $editingId ? 'The Category ID cannot be changed.' : 'The Category ID is assigned automatically when you save.' }}
                </flux:text>

                <div class="flex gap-2">
                    <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="save">
                        {{ $editingId ? 'Save changes' : 'Add category' }}
                    </flux:button>
                    <flux:button type="button" wire:click="cancel">Cancel</flux:button>
                </div>
            </form>
        </div>
    @endif

    @if ($this->categories->isEmpty())
        @unless ($showForm)
            <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-600">
                <flux:icon name="tag" class="mx-auto mb-3 size-10 text-zinc-400" />
                <flux:heading size="lg">No categories yet</flux:heading>
                <flux:text class="mt-1">Categories organize your spa services, such as Massage or Nail Care.</flux:text>
                <flux:button variant="primary" icon="plus" class="mt-4" wire:click="create">Add the first category</flux:button>
            </div>
        @endunless
    @else
        <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
            <table class="w-full text-sm">
                <thead class="bg-zinc-50 text-left text-zinc-600 dark:bg-zinc-900 dark:text-zinc-400">
                    <tr>
                        <th class="px-4 py-3 font-medium">Category ID</th>
                        <th class="px-4 py-3 font-medium">Category Name</th>
                        <th class="px-4 py-3 text-right font-medium">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($this->categories as $category)
                        <tr wire:key="category-{{ $category->id }}" class="border-t border-zinc-200 dark:border-zinc-700">
                            <td class="px-4 py-3 font-medium">{{ $category->category_id }}</td>
                            <td class="px-4 py-3">{{ $category->category_name }}</td>
                            <td class="px-4 py-3">
                                <div class="flex justify-end">
                                    <flux:button size="sm" icon="pencil-square" wire:click="edit({{ $category->id }})">Edit</flux:button>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>