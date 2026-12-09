<?php

namespace App\Livewire\Salaries;

use App\Enums\PaymentStatus;
use App\Enums\ServiceStatus;
use App\Models\Employee;
use App\Models\SalaryRecord;
use App\Models\TransactionDetail;
use App\Support\Money;
use App\Support\SalaryCalculator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Component;

class Create extends Component
{
    public const BREAKDOWN_LIMIT = 50;
    public const MAX_USER_NOTES = 400;

    public string $employee_id = '';
    public string $pay_period_start = '';
    public string $pay_period_end = '';
    public string $basic_salary = '';
    public string $daily_allowance = '';
    public string $allowance_days = '';
    public string $deductions = '';
    public string $notes = '';

    public ?string $formError = null;

    // Salary is Administrator-only. Runs on every request to this component.
    public function boot(): void
    {
        Gate::authorize('admin');
    }

    // Offer the employee's previous basic salary, which can still be changed.
    public function updatedEmployeeId(): void
    {
        $this->basic_salary = '';

        if (ctype_digit($this->employee_id)) {
            $previous = SalaryRecord::query()
                ->where('employee_id', (int) $this->employee_id)
                ->orderByDesc('pay_period_start')
                ->value('basic_salary');

            if ($previous !== null) {
                $this->basic_salary = (string) $previous;
            }
        }
    }

    public function setPeriod(string $which): void
    {
        $reference = $this->parseDate($this->pay_period_start) ?? now()->subMonthNoOverflow();

        if ($which === 'last_month') {
            $reference = now()->subMonthNoOverflow();
        }

        $first = $reference->copy()->startOfMonth();

        $dates = match ($which) {
            'first_half' => [$first, $first->copy()->addDays(14)],
            'second_half' => [$first->copy()->addDays(15), $first->copy()->endOfMonth()],
            'whole_month', 'last_month' => [$first, $first->copy()->endOfMonth()],
            default => null,
        };

        if (! $dates) {
            return;
        }

        $this->pay_period_start = $dates[0]->format('Y-m-d');
        $this->pay_period_end = $dates[1]->format('Y-m-d');
    }

    // Only a real calendar date counts; anything else (including 2026-02-31) is ignored.
    private function parseDate(string $value): ?Carbon
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            $date = Carbon::createFromFormat('!Y-m-d', $value, config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }

        return $date && $date->format('Y-m-d') === $value ? $date : null;
    }

    // Strips the peso sign, commas and spaces from an amount.
    private function clean(string $value): string
    {
        return str_replace(['₱', ',', ' '], '', trim($value));
    }

    private function isPositive(string $value): bool
    {
        $value = $this->clean($value);

        return is_numeric($value) && (float) $value > 0;
    }

    #[Computed]
    public function employees()
    {
        return Employee::query()->orderBy('full_name')->get();
    }

    /**
     * The live review shown before saving. It is only a preview: saving
     * recalculates everything again on the server.
     */
    #[Computed]
    public function preview(): ?array
    {
        $employee = ctype_digit($this->employee_id) ? Employee::find((int) $this->employee_id) : null;
        $start = $this->parseDate($this->pay_period_start);
        $end = $this->parseDate($this->pay_period_end);

        if (! $employee || ! $start || ! $end || trim($this->basic_salary) === '') {
            return null;
        }

        try {
            $calc = SalaryCalculator::calculate(
                $employee,
                $start->format('Y-m-d'),
                $end->format('Y-m-d'),
                $this->clean($this->basic_salary),
                $this->clean($this->deductions),
                $this->clean($this->daily_allowance),
                trim($this->allowance_days),
            );
        } catch (\DomainException $e) {
            return ['error' => $e->getMessage()];
        }

        return [
            'calc' => $calc,
            'lines' => SalaryCalculator::lines($employee, $start, $end)->limit(self::BREAKDOWN_LIMIT)->get(),
            'notEnded' => $end->format('Y-m-d') >= now()->format('Y-m-d'),
            // Completed work in transactions that are not paid yet is counted when it is paid.
            'awaitingPayment' => TransactionDetail::query()
                ->join('service_transactions', 'service_transactions.id', '=', 'transaction_details.service_transaction_id')
                ->where('transaction_details.assigned_employee_id', $employee->id)
                ->where('transaction_details.service_status', ServiceStatus::Completed->value)
                ->where('service_transactions.payment_status', PaymentStatus::Unpaid->value)
                ->count(),
        ];
    }

    protected function rules(): array
    {
        $money = '/^\d{1,8}(\.\d{1,2})?$/';

        return [
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'pay_period_start' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.SalaryRecord::EARLIEST_DATE],
            'pay_period_end' => ['required', 'date_format:Y-m-d', 'after_or_equal:pay_period_start', 'before:'.now()->format('Y-m-d')],
            'basic_salary' => ['bail', 'required', 'regex:'.$money],
            'daily_allowance' => [
                'nullable',
                'regex:'.$money,
                Rule::requiredIf(fn () => ctype_digit(trim($this->allowance_days)) && (int) trim($this->allowance_days) > 0),
            ],
            'allowance_days' => [
                'nullable',
                'integer',
                'min:0',
                Rule::requiredIf(fn () => $this->isPositive($this->daily_allowance)),
            ],
            'deductions' => ['nullable', 'regex:'.$money],
            'notes' => ['nullable', 'string', 'max:'.self::MAX_USER_NOTES],
        ];
    }

    protected function messages(): array
    {
        return [
            'employee_id.required' => 'Please choose an employee.',
            'employee_id.integer' => 'Please choose a valid employee.',
            'employee_id.exists' => 'Please choose a valid employee.',
            'pay_period_start.required' => 'Please enter the first day of the pay period.',
            'pay_period_start.date_format' => 'Enter a valid date.',
            'pay_period_start.after_or_equal' => 'Enter a valid date.',
            'pay_period_end.required' => 'Please enter the last day of the pay period.',
            'pay_period_end.date_format' => 'Enter a valid date.',
            'pay_period_end.after_or_equal' => 'The pay period cannot end before it starts.',
            'pay_period_end.before' => 'The pay period must have ended before a salary can be prepared, because commission for unfinished days is incomplete.',
            'basic_salary.required' => 'Please enter the basic salary (0 if the employee is paid by commission only).',
            'basic_salary.regex' => 'Enter a valid amount with at most two decimals, for example 5000 or 5000.50.',
            'daily_allowance.regex' => 'Enter a valid amount with at most two decimals, for example 150.',
            'daily_allowance.required' => 'Enter the daily allowance rate.',
            'allowance_days.required' => 'Enter how many days the allowance applies to.',
            'allowance_days.integer' => 'The allowance days must be a whole number.',
            'allowance_days.min' => 'The allowance days must be a whole number.',
            'deductions.regex' => 'Enter a valid amount with at most two decimals, for example 200 or 200.50.',
            'notes.max' => 'The notes must not be longer than '.self::MAX_USER_NOTES.' characters.',
        ];
    }

    public function save(): void
    {
        $this->formError = null;

        // Clean the input before validating.
        foreach (['basic_salary', 'daily_allowance', 'deductions'] as $field) {
            $this->$field = $this->clean($this->$field);
        }

        $this->allowance_days = trim($this->allowance_days);
        $this->pay_period_start = trim($this->pay_period_start);
        $this->pay_period_end = trim($this->pay_period_end);
        $this->notes = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $this->notes)));

        $this->validate();

        try {
            // salary_id is generated by the model. If two people save at the same instant
            // and collide on the unique index, try again with the next number.
            $record = retry(
                3,
                fn () => $this->persist(),
                0,
                fn ($e) => $e instanceof UniqueConstraintViolationException,
            );
        } catch (ModelNotFoundException) {
            $this->formError = 'That employee no longer exists.';

            return;
        } catch (\DomainException $e) {
            $this->formError = $e->getMessage();

            return;
        }

        session()->flash('status', "Salary record {$record->salary_id} for {$record->employee->full_name} ({$record->periodLabel()}) was prepared. "
            .'Net salary: ₱'.number_format((float) $record->net_salary, 2).'.');

        $this->redirectRoute('salaries.index', navigate: true);
    }

    // Everything is recalculated here, from the database, whatever the preview showed.
    private function persist(): SalaryRecord
    {
        return DB::transaction(function () {
            $employee = Employee::query()->lockForUpdate()->findOrFail((int) $this->employee_id);

            $calc = SalaryCalculator::calculate(
                $employee,
                $this->pay_period_start,
                $this->pay_period_end,
                $this->basic_salary,
                $this->deductions,
                $this->daily_allowance,
                $this->allowance_days,
            );

            if (! $calc->isConsistent()) {
                throw new \DomainException('Some service commissions do not match the 30% rule, so this salary cannot be prepared until they are corrected.');
            }

            $notes = collect([
                $calc->allowanceCents > 0
                    ? 'Allowance: ₱'.number_format($calc->dailyAllowanceCents / 100, 2).' × '.$calc->allowanceDays.' '.Str::plural('day', $calc->allowanceDays).'.'
                    : null,
                $this->notes !== '' ? $this->notes : null,
            ])->filter()->implode(' ');

            // The net salary is worked out again by the model. The ID and the user
            // who prepared the record are set by the model too.
            $record = new SalaryRecord;
            $record->forceFill(array_merge(Arr::except($calc->toRecordAttributes(), ['net_salary']), [
                'notes' => $notes !== '' ? $notes : null,
            ]))->save();

            return $record->load('employee');
        });
    }

    public function render()
    {
        return view('livewire.salaries.create');
    }
}