<?php

namespace App\Console\Commands;

use App\Models\ServiceTransaction;
use Illuminate\Console\Command;

class RecalculateTransactions extends Command
{
    protected $signature = 'transactions:recalculate';

    protected $description = 'Recalculate the line amounts and totals of every transaction';

    public function handle(): int
    {
        $count = 0;

        ServiceTransaction::query()->chunkById(100, function ($transactions) use (&$count) {
            foreach ($transactions as $transaction) {
                $transaction->recalculate();
                $count++;
            }
        });

        $this->info("Recalculated {$count} transaction(s).");

        return self::SUCCESS;
    }
}