<?php

namespace App\Livewire\SessionTimer;

use App\Models\TransactionDetail;
use Carbon\CarbonInterface;
use Livewire\Component;
use App\Actions\ChangeServiceStatus;
use App\Enums\ServiceStatus;

class Index extends Component
{
    public const PENDING_LIMIT = 100;

    // Remaining time turns amber at or below this many seconds.
    public const WARNING_SECONDS = 300;

    public ?string $notice = null;
    public ?string $error = null;

    // Open to any signed-in staff member (Administrator and Front Desk).
    public function boot(): void
    {
        abort_unless(auth()->check(), 403);
    }

    public static function clock(int $seconds): string
    {
        $seconds = abs($seconds);

        return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }

    /**
     * What to show in the "Remaining time" column for a service in progress.
     *
     * @return array{text: string, tone: string}
     */
    public function timeLeft(TransactionDetail $detail, CarbonInterface $now): array
    {
        $remaining = $detail->remainingSeconds($now);

        // No fixed duration, so there is nothing to count down: show elapsed time.
        if ($remaining === null) {
            if (! $detail->started_at) {
                return ['text' => '—', 'tone' => 'none'];
            }

            $elapsed = max(0, $now->getTimestamp() - $detail->started_at->getTimestamp());

            return ['text' => 'Running '.self::clock($elapsed), 'tone' => 'none'];
        }

        if ($remaining < 0) {
            return ['text' => 'Overdue by '.self::clock($remaining), 'tone' => 'late'];
        }

        return [
            'text' => self::clock($remaining).' left',
            'tone' => $remaining <= self::WARNING_SECONDS ? 'warn' : 'normal',
        ];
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

        return view('livewire.session-timer.index', compact('now', 'pending', 'pendingTotal', 'active'));
    }

    public function startService(int $detailId): void
    {
        $this->notice = null;
        $this->error = null;

        $transactionId = TransactionDetail::query()->whereKey($detailId)->value('service_transaction_id');

        if (! $transactionId) {
            $this->error = ChangeServiceStatus::errorFor('missing');

            return;
        }

        [$outcome, $detail, $message] = app(ChangeServiceStatus::class)
            ->handle($transactionId, $detailId, ServiceStatus::InProgress);

        if ($outcome !== 'changed') {
            $this->error = ChangeServiceStatus::errorFor($outcome, $message);

            return;
        }

        $this->notice = ChangeServiceStatus::successMessage($detail, ServiceStatus::InProgress);
    }
}