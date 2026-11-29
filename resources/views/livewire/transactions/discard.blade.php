<div>
    <flux:button variant="danger" icon="trash" wire:click="discard"
        wire:confirm="Discard {{ $transaction->transaction_id }}? This transaction has no services and will be removed.">
        Discard transaction
    </flux:button>
</div>