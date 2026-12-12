<?php

namespace App\Support;

use App\Enums\ExpenseCategory;
use App\Enums\PaymentStatus;
use App\Models\Expense;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Expenses for a period, counted by the day the money was spent ("expense") or by
 * the day it was paid ("payment"). Every amount is added up in whole centavos by the
 * database. Unpaid expenses have no payment date, so they never appear in the
 * payment-date view. Deleted expenses are excluded automatically.
 */
final class ExpenseReport
{
    public const BASES = ['expense', 'payment'];

    private readonly string $basis;

    public function __construct(private readonly ReportRange $range, string $basis = 'expense')
    {
        if (! $range->isValid()) {
            throw new \InvalidArgumentException('The report period is not valid.');
        }

        $this->basis = in_array($basis, self::BASES, true) ? $basis : 'expense';
    }

    private static function int(mixed $value): int
    {
        return (int) round((float) $value);
    }

    private function base(): Builder
    {
        return $this->basis === 'payment'
            ? Expense::query()->paidBetween($this->range->from, $this->range->to)
            : Expense::query()->spentBetween($this->range->from, $this->range->to);
    }

    /**
     * @return array<string, int>
     */
    public function summary(): array
    {
        $row = $this->base()
            ->toBase()
            ->selectRaw(
                'COUNT(*) as matched, '
                .'COALESCE(SUM(ROUND(amount * 100)), 0) as total, '
                .'COALESCE(SUM(CASE WHEN payment_status = ? THEN 1 ELSE 0 END), 0) as paid_count, '
                .'COALESCE(SUM(CASE WHEN payment_status = ? THEN ROUND(amount * 100) ELSE 0 END), 0) as paid, '
                .'COALESCE(SUM(CASE WHEN payment_status = ? THEN 1 ELSE 0 END), 0) as unpaid_count, '
                .'COALESCE(SUM(CASE WHEN payment_status = ? THEN ROUND(amount * 100) ELSE 0 END), 0) as unpaid',
                [PaymentStatus::Paid->value, PaymentStatus::Paid->value, PaymentStatus::Unpaid->value, PaymentStatus::Unpaid->value]
            )
            ->first();

        return [
            'count' => (int) $row->matched,
            'total' => self::int($row->total),
            'paid_count' => (int) $row->paid_count,
            'paid' => self::int($row->paid),
            'unpaid_count' => (int) $row->unpaid_count,
            'unpaid' => self::int($row->unpaid),
        ];
    }

    /**
     * Unpaid expenses outside the payment-date view, for information: what is still owed
     * for expenses incurred in this period. Always 0 in the expense-date view's own
     * summary, so this is only used by the payment-date view.
     */
    public function unpaidSpentInPeriod(): array
    {
        $row = Expense::query()
            ->spentBetween($this->range->from, $this->range->to)
            ->unpaid()
            ->toBase()
            ->selectRaw('COUNT(*) as matched, COALESCE(SUM(ROUND(amount * 100)), 0) as total')
            ->first();

        return ['count' => (int) $row->matched, 'cents' => self::int($row->total)];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function byCategory(): Collection
    {
        return $this->base()
            ->toBase()
            ->selectRaw(
                'category, COUNT(*) as matched, '
                .'COALESCE(SUM(ROUND(amount * 100)), 0) as total, '
                .'COALESCE(SUM(CASE WHEN payment_status = ? THEN ROUND(amount * 100) ELSE 0 END), 0) as paid, '
                .'COALESCE(SUM(CASE WHEN payment_status = ? THEN ROUND(amount * 100) ELSE 0 END), 0) as unpaid',
                [PaymentStatus::Paid->value, PaymentStatus::Unpaid->value]
            )
            ->groupBy('category')
            ->orderByDesc('total')
            ->orderBy('category')
            ->get()
            ->map(fn ($row) => [
                'label' => ExpenseCategory::tryFrom($row->category)?->label() ?? $row->category,
                'count' => (int) $row->matched,
                'total' => self::int($row->total),
                'paid' => self::int($row->paid),
                'unpaid' => self::int($row->unpaid),
            ]);
    }

    // The individual expenses, newest first by the date the report counts by.
    public function records(string $status = 'all', int $perPage = 15): LengthAwarePaginator
    {
        $dateColumn = $this->basis === 'payment' ? 'payment_date' : 'expense_date';

        return $this->base()
            ->when(
                PaymentStatus::tryFrom($status),
                fn ($query, $paymentStatus) => $query->where('payment_status', $paymentStatus->value)
            )
            ->orderByDesc($dateColumn)
            ->orderByDesc('id')
            ->paginate($perPage);
    }
}