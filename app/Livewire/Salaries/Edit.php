<?php

namespace App\Livewire\Salaries;

use App\Models\SalaryRecord;
use App\Support\Money;
use App\Support\SalaryCalculator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

class Edit extends Component
{
    public const MAX_USER_NOTES = 400;

    // Locked, so the browser cannot point this form at a different record.
    #[Locked]
    public int $recordId = 0;

    // When the record was loaded, to notice if someone else changed it meanwhile.
    #[Locked]
    public string $loadedVersion = '';

    // True when the saved allowance was not entered as a daily rate and number of days.
    #[Locked]
    public bool $allowanceGuessed = false;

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

    public function mount(SalaryRecord $record): void
    {
        $this->recordId = $record->id;
        $this->loadedVersion = $record->updated_at->format('Y-m-d H:i:s');
        $this->basic_salary = (string) $record->basic_salary;
        $this->deductions = (string) $record->deductions;

        // The allowance is saved as one total, and its rate and days are in the notes.
        $parts = $record->splitNotes();
        $allowance = Money::cents($record->allowance);

        $this->notes = $parts['user_notes'];

        if ($parts['parsed'] && $parts['rate'] * $parts['days'] === $allowance) {
            if ($allowance > 0) {
                $this->daily_allowance = Money::format($parts['rate']);
                $this->allowance_days = (string) $parts['days'];
            }
        } elseif ($allowance > 0) {
            $this->daily_allowance = Money::format($allowance);
            $this->allowance_days = '1';
            $this->allowanceGuessed = true;
        }
    }

    #[Computed]
    public function salary(): ?SalaryRecord
    {
        return SalaryRecord::query()->with('employee', 'preparer')->find($this->recordId);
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

    /**
     * The live review shown while editing. It is only a preview: saving
     * recalculates everything again on the server.
     */
    #[Computed]
    public function preview(): ?array
    {
        $record = $this->salary;

        if (! $record || trim($this->basic_salary) === '') {
            return null;
        }

        try {
            $calc = SalaryCalculator::calculate(
                $record->employee_id,
                $record->pay_period_start,
                $record->pay_period_end,
                $this->clean($this->basic_salary),
                $this->clean($this->deductions),
                $this->clean($this->daily_allowance),
                trim($this->allowance_days),
            );
        } catch (\DomainException $e) {
            return ['error' => $e->getMessage()];
        }

        return ['calc' => $calc];
    }

    protected function rules(): array
    {
        $money = '/^\d{1,8}(\.\d{1,2})?$/';

        return [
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

    private function gone(): void
    {
        session()->flash('status', 'That salary record no longer exists.');

        $this->redirectRoute('salaries.index', navigate: true);
    }

    public function save(): void
    {
        $this->formError = null;

        // Clean the input before validating.
        foreach (['basic_salary', 'daily_allowance', 'deductions'] as $field) {
            $this->$field = $this->clean($this->$field);
        }

        $this->allowance_days = trim($this->allowance_days);
        $this->notes = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $this->notes)));

        $this->validate();

        try {
            $outcome = DB::transaction(function () {
                // Lock the row so two edits (or an edit and a payment) cannot collide.
                $record = SalaryRecord::query()->lockForUpdate()->find($this->recordId);

                if (! $record) {
                    return ['gone'];
                }

                if ($record->isPaid()) {
                    return ['paid'];
                }

                if ($record->updated_at->format('Y-m-d H:i:s') !== $this->loadedVersion) {
                    return ['stale'];
                }

                $oldCommission = Money::cents($record->total_commission);

                // Everything is recalculated here, from the database, whatever the preview showed.
                $calc = SalaryCalculator::calculate(
                    $record->employee_id,
                    $record->pay_period_start,
                    $record->pay_period_end,
                    $this->basic_salary,
                    $this->deductions,
                    $this->daily_allowance,
                    $this->allowance_days,
                );

                if (! $calc->isConsistent()) {
                    throw new \DomainException('Some service commissions do not match the 30% rule, so this record cannot be saved until they are corrected.');
                }

                $notes = collect([
                    $calc->allowanceCents > 0 ? SalaryRecord::allowanceNote($calc->dailyAllowanceCents, $calc->allowanceDays) : null,
                    $this->notes !== '' ? $this->notes : null,
                ])->filter()->implode(' ');

                // The employee, period, ID and preparer are never touched. The net salary
                // is worked out again by the model.
                $record->forceFill([
                    'basic_salary' => Money::format($calc->basicCents),
                    'total_commission' => Money::format($calc->commissionCents),
                    'allowance' => Money::format($calc->allowanceCents),
                    'deductions' => Money::format($calc->deductionsCents),
                    'notes' => $notes !== '' ? $notes : null,
                ]);

                $changed = $record->isDirty();
                $record->save();

                return ['saved', $record, $changed, $oldCommission, $calc->commissionCents];
            });
        } catch (\DomainException $e) {
            // The calculator or the model's safety net refused it.
            $this->formError = $e->getMessage();

            return;
        }

        if ($outcome[0] === 'gone') {
            $this->gone();

            return;
        }

        if ($outcome[0] === 'paid') {
            $this->formError = 'This salary record has been paid, so it can no longer be changed.';

            return;
        }

        if ($outcome[0] === 'stale') {
            $this->formError = 'This salary record was changed by someone else while you were editing. Reload the page to see the latest version, then make your changes again.';

            return;
        }

        [, $record, $changed, $oldCommission, $newCommission] = $outcome;

        $message = $changed
            ? "{$record->salary_id} was updated. Net salary: ₱".number_format((float) $record->net_salary, 2).'.'
            : "No changes were made to {$record->salary_id}.";

        if ($oldCommission !== $newCommission) {
            $message .= ' The commission was recalculated from ₱'.number_format($oldCommission / 100, 2)
                .' to ₱'.number_format($newCommission / 100, 2).'.';
        }

        session()->flash('status', $message);

        $this->redirectRoute('salaries.show', $record, navigate: true);
    }

    public function delete(): void
    {
        $record = SalaryRecord::find($this->recordId);

        if (! $record) {
            $this->gone();

            return;
        }

        try {
            // Locks the row, refuses a paid record, and records who deleted it.
            $record->deleteUnpaid();
        } catch (\DomainException $e) {
            $this->formError = $e->getMessage();

            return;
        } catch (ModelNotFoundException) {
            $this->gone();

            return;
        }

        session()->flash('status', "Salary record {$record->salary_id} was deleted.");

        $this->redirectRoute('salaries.index', navigate: true);
    }

    public function render()
    {
        // The record may have been deleted in another tab while this form was open.
        if (! $this->salary) {
            $this->gone();
        }

        return view('livewire.salaries.edit');
    }
}