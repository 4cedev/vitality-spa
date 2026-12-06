<?php

namespace App\Console\Commands;

use App\Models\ServiceTransaction;
use Illuminate\Console\Command;
use App\Enums\PaymentStatus;

class RecalculateTransactions extends Command
{
    protected $signature = 'transactions:recalculate';

    protected $description = 'Recalculate the line amounts and totals of every transaction';

        public function handle(): int
        {
            $count = 0;

            ServiceTransaction::query()
                ->where('payment_status', PaymentStatus::Unpaid->value)
                ->chunkById(100, function ($transactions) use (&$count) {
                    foreach ($transactions as $transaction) {
                        $transaction->recalculate();
                        $count++;
                    }
                });

            $this->info("Recalculated {$count} unpaid transaction(s). Paid transactions are never recalculated, so the commissions behind salary records cannot change.");

            return self::SUCCESS;
        }
}