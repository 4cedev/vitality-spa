<?php

namespace App\Console\Commands;

use App\Enums\PaymentStatus;
use App\Models\ServiceTransaction;
use Illuminate\Console\Command;

class PruneEmptyTransactions extends Command
{
    protected $signature = 'transactions:prune-empty {--hours=24 : Only remove empty transactions older than this many hours}';

    protected $description = 'Delete unpaid transactions that never had any services added';

    public function handle(): int
    {
        $hours = max(1, (int) $this->option('hours'));

        $removed = ServiceTransaction::query()
            ->whereDoesntHave('details')
            ->where('payment_status', PaymentStatus::Unpaid->value)
            ->where('created_at', '<', now()->subHours($hours))
            ->delete();

        $this->info("Removed {$removed} empty transaction(s) older than {$hours} hour(s).");

        return self::SUCCESS;
    }
}