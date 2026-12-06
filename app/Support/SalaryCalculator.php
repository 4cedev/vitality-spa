<?php

namespace App\Support;

use App\Enums\PaymentStatus;
use App\Enums\ServiceStatus;
use App\Models\Employee;
use App\Models\SalaryRecord;
use App\Models\TransactionDetail;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Works out the salary components for one employee and one pay period.
 * It only reads data. Nothing is ever saved here.
 */
final class SalaryCalculator
{
    /**
     * @param  mixed  $basicSalary      required, zero is allowed
     * @param  mixed  $deductions       optional, empty means 0
     * @param  mixed  $dailyAllowance   optional daily rate, empty means 0
     * @param  mixed  $allowanceDays    optional whole number of days the rate applies to
     *
     * @throws \DomainException with a readable message when an input is not valid
     */
    public static function calculate(
        Employee|int $employee,
        CarbonInterface|string $periodStart,
        CarbonInterface|string $periodEnd,
        mixed $basicSalary,
        mixed $deductions = 0,
        mixed $dailyAllowance = 0,
        mixed $allowanceDays = 0,
    ): SalaryCalculation {
        $employee = $employee instanceof Employee ? $employee : Employee::query()->findOrFail($employee);

        [$start, $end, $days] = self::period($periodStart, $periodEnd);

        $basic = self::cents($basicSalary, 'basic salary', required: true);
        $deduct = self::cents($deductions, 'deductions');
        $rate = self::cents($dailyAllowance, 'daily allowance');
        $allowanceDays = self::wholeDays($allowanceDays, $days);

        // Eligible services, with only the columns needed for the totals.
        $rows = self::query($employee->id, $start, $end)
            ->get(['transaction_details.id', 'transaction_details.net_amount', 'transaction_details.commission']);

        $commission = 0;
        $expected = 0;
        $mismatches = 0;

        foreach ($rows as $row) {
            $saved = Money::cents($row->commission);
            $should = intdiv(Money::cents($row->net_amount) * TransactionDetail::COMMISSION_PERCENT + 50, 100);

            $commission += $saved;
            $expected += $should;
            $mismatches += $saved === $should ? 0 : 1;
        }

        if ($commission > SalaryRecord::MAX_CENTS) {
            throw new \DomainException('The total commission is too large.');
        }

        $allowance = $rate * $allowanceDays;

        if ($allowance > SalaryRecord::MAX_CENTS) {
            throw new \DomainException('The allowance is too large.');
        }

        $earnings = $basic + $commission + $allowance;

        if ($deduct > $earnings) {
            throw new \DomainException('The deductions cannot be more than the total earnings.');
        }

        $net = $earnings - $deduct;

        if ($net > SalaryRecord::MAX_CENTS) {
            throw new \DomainException('The net salary is too large.');
        }

        return new SalaryCalculation(
            employeeId: $employee->id,
            periodStart: $start,
            periodEnd: $end,
            periodDays: $days,
            basicCents: $basic,
            serviceCount: $rows->count(),
            commissionCents: $commission,
            expectedCommissionCents: $expected,
            mismatchCount: $mismatches,
            dailyAllowanceCents: $rate,
            allowanceDays: $allowanceDays,
            allowanceCents: $allowance,
            deductionsCents: $deduct,
            netCents: $net,
        );
    }

    /**
     * The services behind the commission, with their transaction and service loaded,
     * in the order they were paid. Used to show the owner the breakdown.
     */
    public static function lines(Employee|int $employee, CarbonInterface|string $periodStart, CarbonInterface|string $periodEnd): Builder
    {
        [$start, $end] = self::period($periodStart, $periodEnd);

        return self::query($employee instanceof Employee ? $employee->id : $employee, $start, $end)
            ->select('transaction_details.*')
            ->with('transaction', 'service')
            ->orderBy('service_transactions.paid_at')
            ->orderBy('transaction_details.id');
    }

    /**
     * The number of days in a pay period, both ends included.
     */
    public static function periodDays(CarbonInterface|string $periodStart, CarbonInterface|string $periodEnd): int
    {
        return self::period($periodStart, $periodEnd)[2];
    }

    // Completed services of this employee, in transactions paid within the period.
    private static function query(int $employeeId, string $start, string $end): Builder
    {
        $timezone = config('app.timezone');
        $from = Carbon::createFromFormat('!Y-m-d', $start, $timezone)->startOfDay();
        $to = Carbon::createFromFormat('!Y-m-d', $end, $timezone)->endOfDay();

        return TransactionDetail::query()
            ->join('service_transactions', 'service_transactions.id', '=', 'transaction_details.service_transaction_id')
            ->where('transaction_details.assigned_employee_id', $employeeId)
            ->where('transaction_details.service_status', ServiceStatus::Completed->value)
            ->where('service_transactions.payment_status', PaymentStatus::Paid->value)
            ->whereBetween('service_transactions.paid_at', [$from, $to]);
    }

    /**
     * @return array{0: string, 1: string, 2: int} start, end, number of days
     */
    private static function period(CarbonInterface|string $periodStart, CarbonInterface|string $periodEnd): array
    {
        $start = self::date($periodStart, 'pay period start date');
        $end = self::date($periodEnd, 'pay period end date');

        if ($start < SalaryRecord::EARLIEST_DATE) {
            throw new \DomainException('The pay period start date is not valid.');
        }

        if ($end < $start) {
            throw new \DomainException('The pay period cannot end before it starts.');
        }

        $days = (int) Carbon::parse($start)->diffInDays(Carbon::parse($end)) + 1;

        if ($days > SalaryRecord::MAX_PERIOD_DAYS) {
            throw new \DomainException('The pay period cannot be longer than '.SalaryRecord::MAX_PERIOD_DAYS.' days.');
        }

        return [$start, $end, $days];
    }

    // Only a real calendar date counts, so 2026-02-31 is refused.
    private static function date(CarbonInterface|string $value, string $label): string
    {
        if ($value instanceof CarbonInterface) {
            return $value->format('Y-m-d');
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            throw new \DomainException("The {$label} is not a valid date.");
        }

        try {
            $date = Carbon::createFromFormat('!Y-m-d', $value);
        } catch (\Throwable) {
            throw new \DomainException("The {$label} is not a valid date.");
        }

        if (! $date || $date->format('Y-m-d') !== $value) {
            throw new \DomainException("The {$label} is not a valid date.");
        }

        return $value;
    }

    // One money input in whole centavos. Empty means 0, unless it is required.
    private static function cents(mixed $value, string $label, bool $required = false): int
    {
        if ($value === null || $value === '') {
            if ($required) {
                throw new \DomainException("The {$label} is required.");
            }

            return 0;
        }

        $number = is_int($value) || is_float($value) || (is_string($value) && preg_match('/^-?\d+(\.\d+)?$/', $value));

        if (! $number) {
            throw new \DomainException("The {$label} must be a number.");
        }

        $exact = (float) $value * 100;
        $cents = (int) round($exact);

        if (abs($exact - $cents) > 0.0001) {
            throw new \DomainException("The {$label} can have at most two decimal places.");
        }

        if ($cents < 0) {
            throw new \DomainException("The {$label} cannot be negative.");
        }

        if ($cents > SalaryRecord::MAX_CENTS) {
            throw new \DomainException("The {$label} is too large.");
        }

        return $cents;
    }

    // The number of days the daily allowance applies to.
    private static function wholeDays(mixed $value, int $periodDays): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        if (! is_int($value) && ! (is_string($value) && preg_match('/^\d+$/', $value))) {
            throw new \DomainException('The allowance days must be a whole number.');
        }

        $days = (int) $value;

        if ($days < 0) {
            throw new \DomainException('The allowance days must be a whole number.');
        }

        if ($days > $periodDays) {
            throw new \DomainException("The allowance days cannot be more than the {$periodDays} days in the pay period.");
        }

        return $days;
    }
}