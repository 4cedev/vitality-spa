<?php

namespace App\Actions;

use App\Enums\ServiceStatus;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use Illuminate\Support\Facades\DB;

/**
 * The one place where a service's status is changed, used by both the
 * transaction page and the Session Timer page so their rules cannot differ.
 */
class ChangeServiceStatus
{
    /**
     * @return array{0: string, 1: ?TransactionDetail, 2: ?string}
     *         [outcome, detail, message] where outcome is
     *         'changed', 'missing', 'closed' or 'refused'
     */
    public function handle(int $transactionId, int $detailId, ServiceStatus $target): array
    {
        return DB::transaction(function () use ($transactionId, $detailId, $target) {
            // Lock the transaction so two people cannot change the same service at once.
            $transaction = ServiceTransaction::query()->lockForUpdate()->find($transactionId);

            if (! $transaction) {
                return ['missing', null, null];
            }

            // Looking it up through this transaction means a line that belongs to
            // another transaction can never be changed from here.
            $detail = $transaction->details()->with('service', 'employee')->where('id', $detailId)->first();

            if (! $detail) {
                return ['missing', null, null];
            }

            if (! $transaction->isOpen()) {
                return ['closed', $detail, null];
            }

            try {
                // Checks the allowed move and the assigned employee, then records
                // the start or end time.
                $detail->moveTo($target);
            } catch (\DomainException $e) {
                return ['refused', $detail, $e->getMessage()];
            }

            // A cancelled service leaves the totals, so they must be recalculated.
            if ($target === ServiceStatus::Cancelled) {
                $transaction->recalculate();
            }

            return ['changed', $detail, null];
        });
    }

    public static function successMessage(TransactionDetail $detail, ServiceStatus $target): string
    {
        $name = $detail->service->service_name;

        return match ($target) {
            ServiceStatus::InProgress => "{$name} started with {$detail->employee?->full_name}.",
            ServiceStatus::Completed => "{$name} was completed.",
            ServiceStatus::Cancelled => "{$name} was cancelled.",
            default => "{$name} was updated.",
        };
    }

    public static function errorFor(string $outcome, ?string $message = null): string
    {
        return match ($outcome) {
            'missing' => 'That service entry no longer exists.',
            'closed' => 'This transaction is already paid, so its services can no longer be changed.',
            default => $message ?? 'The service could not be updated.',
        };
    }
}