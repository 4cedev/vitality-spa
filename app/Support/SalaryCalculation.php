<?php

namespace App\Support;

/**
 * The result of one salary calculation. Every amount is in whole centavos.
 */
final class SalaryCalculation
{
    public function __construct(
        public readonly int $employeeId,
        public readonly string $periodStart,
        public readonly string $periodEnd,
        public readonly int $periodDays,
        public readonly int $basicCents,
        public readonly int $serviceCount,
        public readonly int $commissionCents,
        public readonly int $expectedCommissionCents,
        public readonly int $mismatchCount,
        public readonly int $dailyAllowanceCents,
        public readonly int $allowanceDays,
        public readonly int $allowanceCents,
        public readonly int $deductionsCents,
        public readonly int $netCents,
    ) {}

    public function earningsCents(): int
    {
        return $this->basicCents + $this->commissionCents + $this->allowanceCents;
    }

    /**
     * True when every eligible service's saved commission is exactly 30% of its net amount.
     */
    public function isConsistent(): bool
    {
        return $this->mismatchCount === 0 && $this->commissionCents === $this->expectedCommissionCents;
    }

    /**
     * The values a salary record stores, as the plain amounts the model expects.
     * The preparation step in Task 4 saves these.
     *
     * @return array<string, int|string>
     */
    public function toRecordAttributes(): array
    {
        return [
            'employee_id' => $this->employeeId,
            'pay_period_start' => $this->periodStart,
            'pay_period_end' => $this->periodEnd,
            'basic_salary' => Money::format($this->basicCents),
            'total_commission' => Money::format($this->commissionCents),
            'allowance' => Money::format($this->allowanceCents),
            'deductions' => Money::format($this->deductionsCents),
            'net_salary' => Money::format($this->netCents),
        ];
    }
}