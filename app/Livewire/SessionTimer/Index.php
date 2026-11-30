<?php

namespace App\Livewire\SessionTimer;

use App\Actions\ChangeServiceStatus;
use App\Enums\ServiceStatus;
use App\Models\TransactionDetail;
use App\Support\SessionClock;
use Livewire\Component;

class Index extends Component
{
    public const PENDING_LIMIT = 100;

    public ?string $notice = null;
    public ?string $error = null;

    // Open to any signed-in staff member (Administrator and Front Desk).
    public function boot(): void
    {
        abort_unless(auth()->check(), 403);
    }

    public function startService(int $detailId): void
    {
        $this->changeTo($detailId, ServiceStatus::InProgress);
    }

    public function completeService(int $detailId): void
    {
        $this->changeTo($detailId, ServiceStatus::Completed);
    }

    // Both buttons go through the same shared action the transaction page uses,
    // so the rules, locking and messages are identical on both screens.
    private function changeTo(int $detailId, ServiceStatus $target): void
    {
        $this->notice = null;
        $this->error = null;

        $transactionId = TransactionDetail::query()->whereKey($detailId)->value('service_transaction_id');

        if (! $transactionId) {
            $this->error = ChangeServiceStatus::errorFor('missing');

            return;
        }

        [$outcome, $detail, $message] = app(ChangeServiceStatus::class)->handle($transactionId, $detailId, $target);

        if ($outcome !== 'changed') {
            $this->error = ChangeServiceStatus::errorFor($outcome, $message);

            return;
        }

        $this->notice = trim(
            ChangeServiceStatus::successMessage($detail, $target)
            .' '
            .($target === ServiceStatus::Completed ? SessionClock::completionNote($detail) : '')
        );
    }

    // Soonest to finish first; sessions with no countdown go last.
    private function activeSortKey(TransactionDetail $detail): array
    {
        return [
            $detail->expectedEndAt()?->getTimestamp() ?? PHP_INT_MAX,
            $detail->started_at?->getTimestamp() ?? 0,
            $detail->id,
        ];
    }

    public function render()
    {
        $now = now();

        // Pending services of unpaid transactions, earliest scheduled or recorded first.
        $pendingQuery = TransactionDetail::query()
            ->pending()
            ->select('transaction_details.*')
            ->join('service_transactions', 'service_transactions.id', '=', 'transaction_details.service_transaction_id')
            ->where('service_transactions.payment_status', 'unpaid');

        $pendingTotal = (clone $pendingQuery)->count();

        $pending = $pendingQuery
            ->orderByRaw('COALESCE(service_transactions.scheduled_at, service_transactions.transacted_at)')
            ->orderBy('transaction_details.id')
            ->limit(self::PENDING_LIMIT)
            ->with('transaction', 'service', 'employee')
            ->get();

        $active = TransactionDetail::query()
            ->inProgress()
            ->with('transaction', 'service', 'employee')
            ->get()
            ->sort(fn ($a, $b) => $this->activeSortKey($a) <=> $this->activeSortKey($b))
            ->values();

        // Sessions whose expected time has run out (no-duration sessions have no countdown).
        $timeUpCount = $active->filter(function ($detail) use ($now) {
            $remaining = $detail->remainingSeconds($now);

            return $remaining !== null && $remaining <= 0;
        })->count();

        return view('livewire.session-timer.index', compact('now', 'pending', 'pendingTotal', 'active', 'timeUpCount'));
    }
}