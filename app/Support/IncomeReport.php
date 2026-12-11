<?php

namespace App\Support;

use App\Enums\PaymentStatus;
use App\Enums\ServiceStatus;
use App\Models\ServiceTransaction;
use App\Models\TransactionDetail;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Income and service activity for a period. Income is counted by the date each
 * transaction was paid. Every amount is added up in whole centavos by the database.
 */
final class IncomeReport
{
    private const LINE_SUMS = 'COUNT(*) as performed, '
        .'COALESCE(SUM(ROUND(transaction_details.service_price * 100)), 0) as gross, '
        .'COALESCE(SUM(ROUND(transaction_details.discount_amount * 100)), 0) as discount, '
        .'COALESCE(SUM(ROUND(transaction_details.net_amount * 100)), 0) as net, '
        .'COALESCE(SUM(ROUND(transaction_details.commission * 100)), 0) as commission';

    public function __construct(private readonly ReportRange $range)
    {
        if (! $range->isValid()) {
            throw new \InvalidArgumentException('The report period is not valid.');
        }
    }

    private static function int(mixed $value): int
    {
        return (int) round((float) $value);
    }

    // Completed services in transactions paid within the period.
    private function lines(): QueryBuilder
    {
        return DB::table('transaction_details')
            ->join('service_transactions', 'service_transactions.id', '=', 'transaction_details.service_transaction_id')
            ->where('service_transactions.payment_status', PaymentStatus::Paid->value)
            ->where('transaction_details.service_status', ServiceStatus::Completed->value)
            ->whereBetween('service_transactions.paid_at', [$this->range->startString(), $this->range->endString()]);
    }

    /**
     * @return array<string, int|bool>
     */
    public function summary(): array
    {
        $transactions = ServiceTransaction::query()
            ->paidBetween($this->range->from, $this->range->to)
            ->toBase()
            ->selectRaw(
                'COUNT(*) as matched, '
                .'COALESCE(SUM(ROUND(total_amount * 100)), 0) as gross, '
                .'COALESCE(SUM(ROUND(discount_amount * 100)), 0) as discount, '
                .'COALESCE(SUM(ROUND(net_amount * 100)), 0) as net'
            )
            ->first();

        $lines = $this->lines()->selectRaw(self::LINE_SUMS)->first();

        $gross = self::int($transactions->gross);
        $discount = self::int($transactions->discount);
        $net = self::int($transactions->net);

        return [
            'transactions' => (int) $transactions->matched,
            'gross' => $gross,
            'discount' => $discount,
            'net' => $net,
            'performed' => (int) $lines->performed,
            'commission' => self::int($lines->commission),
            // The services must add up to the transactions they belong to.
            'reconciles' => self::int($lines->gross) === $gross
                && self::int($lines->discount) === $discount
                && self::int($lines->net) === $net,
        ];
    }

    public function byCategory(): Collection
    {
        return $this->lines()
            ->join('services', 'services.id', '=', 'transaction_details.service_id')
            ->join('service_categories', 'service_categories.id', '=', 'services.service_category_id')
            ->selectRaw('service_categories.category_id as code, service_categories.category_name as name, '.self::LINE_SUMS)
            ->groupBy('service_categories.id', 'service_categories.category_id', 'service_categories.category_name')
            ->orderByDesc('net')
            ->orderBy('name')
            ->get()
            ->map(fn ($row) => $this->row($row));
    }

    public function byService(): Collection
    {
        return $this->lines()
            ->join('services', 'services.id', '=', 'transaction_details.service_id')
            ->join('service_categories', 'service_categories.id', '=', 'services.service_category_id')
            ->selectRaw('services.service_id as code, services.service_name as name, service_categories.category_name as category, '.self::LINE_SUMS)
            ->groupBy('services.id', 'services.service_id', 'services.service_name', 'service_categories.category_name')
            ->orderByDesc('net')
            ->orderBy('name')
            ->get()
            ->map(fn ($row) => $this->row($row));
    }

    public function byEmployee(): Collection
    {
        return $this->lines()
            ->leftJoin('employees', 'employees.id', '=', 'transaction_details.assigned_employee_id')
            ->selectRaw('employees.employee_id as code, employees.full_name as name, '.self::LINE_SUMS)
            ->groupBy('employees.id', 'employees.employee_id', 'employees.full_name')
            ->orderByDesc('net')
            ->orderBy('name')
            ->get()
            ->map(fn ($row) => $this->row($row));
    }

    /**
     * Completed work in transactions that are not paid yet, as of now. It is not
     * income until the transaction is paid, so it is shown for information only.
     *
     * @return array{transactions: int, net: int}
     */
    public function awaitingPayment(): array
    {
        $row = DB::table('transaction_details')
            ->join('service_transactions', 'service_transactions.id', '=', 'transaction_details.service_transaction_id')
            ->where('service_transactions.payment_status', PaymentStatus::Unpaid->value)
            ->where('transaction_details.service_status', ServiceStatus::Completed->value)
            ->selectRaw('COUNT(DISTINCT service_transactions.id) as transactions, COALESCE(SUM(ROUND(transaction_details.net_amount * 100)), 0) as net')
            ->first();

        return ['transactions' => (int) $row->transactions, 'net' => self::int($row->net)];
    }

    // One row per paid transaction, newest payment first.
    public function transactions(int $perPage = 15): LengthAwarePaginator
    {
        return ServiceTransaction::query()
            ->paidBetween($this->range->from, $this->range->to)
            ->withCount(['details as completed_count' => fn ($query) => $query->where('service_status', ServiceStatus::Completed->value)])
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    // One row per completed service, newest payment first.
    public function serviceLines(int $perPage = 15): LengthAwarePaginator
    {
        return TransactionDetail::query()
            ->join('service_transactions', 'service_transactions.id', '=', 'transaction_details.service_transaction_id')
            ->where('service_transactions.payment_status', PaymentStatus::Paid->value)
            ->where('transaction_details.service_status', ServiceStatus::Completed->value)
            ->whereBetween('service_transactions.paid_at', [$this->range->startString(), $this->range->endString()])
            ->select('transaction_details.*')
            ->with('transaction', 'service.category', 'employee')
            ->orderByDesc('service_transactions.paid_at')
            ->orderByDesc('transaction_details.id')
            ->paginate($perPage);
    }

    private function row(object $row): array
    {
        return [
            'code' => $row->code ?? null,
            'name' => $row->name ?? null,
            'category' => $row->category ?? null,
            'performed' => (int) $row->performed,
            'gross' => self::int($row->gross),
            'discount' => self::int($row->discount),
            'net' => self::int($row->net),
            'commission' => self::int($row->commission),
        ];
    }
}