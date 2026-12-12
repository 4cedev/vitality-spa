<?php

namespace App\Support;

use App\Enums\PaymentStatus;
use App\Models\SalaryRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Salary records for a period, found either by their pay period ("period": records whose
 * pay period overlaps the dates) or by the day they were paid ("payment": paid records
 * whose payment date is in the range). Every figure comes from the saved records and
 * is added up in whole centavos by the database. Deleted records are excluded.
 */
final class SalaryReport
{
    public const BASES = ['period', 'payment'];

    private readonly string $basis;

    public function __construct(private readonly ReportRange $range, string $basis = 'period')
    {
        if (! $range->isValid()) {
            throw new \InvalidArgumentException('The report period is not valid.');
        }

        $this->basis = in_array($basis, self::BASES, true) ? $basis : 'period';
    }

    private static function int(mixed $value): int
    {
        return (int) round((float) $value);
    }

    private function base(): Builder
    {
        return $this->basis === 'payment'
            ? SalaryRecord::query()->paid()->whereBetween('payment_date', [$this->range->from, $this->range->to])
            : SalaryRecord::query()->overlapping($this->range->from, $this->range->to);
    }

    /**
     * @return array<string, int|bool>
     */
    public function summary(): array
    {
        $row = $this->base()
            ->toBase()
            ->selectRaw(
                'COUNT(*) as matched, '
                .'COALESCE(SUM(ROUND(basic_salary * 100)), 0) as basic, '
                .'COALESCE(SUM(ROUND(total_commission * 100)), 0) as commission, '
                .'COALESCE(SUM(ROUND(allowance * 100)), 0) as allowance, '
                .'COALESCE(SUM(ROUND(deductions * 100)), 0) as deductions, '
                .'COALESCE(SUM(ROUND(net_salary * 100)), 0) as net, '
                .'COALESCE(SUM(CASE WHEN payment_status = ? THEN 1 ELSE 0 END), 0) as paid_count, '
                .'COALESCE(SUM(CASE WHEN payment_status = ? THEN ROUND(net_salary * 100) ELSE 0 END), 0) as paid, '
                .'COALESCE(SUM(CASE WHEN payment_status = ? THEN 1 ELSE 0 END), 0) as unpaid_count, '
                .'COALESCE(SUM(CASE WHEN payment_status = ? THEN ROUND(net_salary * 100) ELSE 0 END), 0) as unpaid',
                [PaymentStatus::Paid->value, PaymentStatus::Paid->value, PaymentStatus::Unpaid->value, PaymentStatus::Unpaid->value]
            )
            ->first();

        $basic = self::int($row->basic);
        $commission = self::int($row->commission);
        $allowance = self::int($row->allowance);
        $deductions = self::int($row->deductions);
        $net = self::int($row->net);

        return [
            'count' => (int) $row->matched,
            'basic' => $basic,
            'commission' => $commission,
            'allowance' => $allowance,
            'deductions' => $deductions,
            'net' => $net,
            'paid_count' => (int) $row->paid_count,
            'paid' => self::int($row->paid),
            'unpaid_count' => (int) $row->unpaid_count,
            'unpaid' => self::int($row->unpaid),
            // The saved net salaries must equal basic + commission + allowance - deductions.
            'reconciles' => $basic + $commission + $allowance - $deductions === $net,
        ];
    }

    // The individual records, newest pay period first, optionally only paid or unpaid ones.
    public function records(string $status = 'all', int $perPage = 15): LengthAwarePaginator
    {
        return $this->base()
            ->with('employee') // load every employee in one query, not one per row
            ->when(
                PaymentStatus::tryFrom($status),
                fn ($query, $paymentStatus) => $query->where('payment_status', $paymentStatus->value)
            )
            ->orderByDesc('pay_period_end')
            ->orderByDesc('pay_period_start')
            ->orderByDesc('id')
            ->paginate($perPage);
    }
}