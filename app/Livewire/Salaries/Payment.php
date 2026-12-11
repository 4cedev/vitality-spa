<?php

namespace App\Livewire\Salaries;

use App\Models\SalaryRecord;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

class Payment extends Component
{
    // Locked, so the browser cannot point this panel at a different record or change
    // the figures it was shown.
    #[Locked]
    public int $recordId = 0;

    #[Locked]
    public string $loadedVersion = '';

    #[Locked]
    public string $expectedNet = '';

    #[Locked]
    public string $periodStart = '';

    public string $payment_date = '';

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
        $this->expectedNet = (string) $record->net_salary;
        $this->periodStart = $record->pay_period_start->format('Y-m-d');
        $this->payment_date = now()->format('Y-m-d');
    }

    #[Computed]
    public function salary(): ?SalaryRecord
    {
        return SalaryRecord::query()->with('employee', 'payer')->find($this->recordId);
    }

    #[Computed]
    public function blocker(): ?string
    {
        $record = $this->salary;

        return $record && ! $record->isPaid() ? $record->paymentBlocker() : null;
    }

    protected function rules(): array
    {
        return [
            'payment_date' => [
                'required',
                'date_format:Y-m-d',
                'after_or_equal:'.$this->periodStart,
                'before_or_equal:'.now()->format('Y-m-d'),
            ],
        ];
    }

    protected function messages(): array
    {
        return [
            'payment_date.required' => 'Please enter the date the salary was paid.',
            'payment_date.date_format' => 'Enter a valid date.',
            'payment_date.after_or_equal' => 'The payment date cannot be before the pay period starts.',
            'payment_date.before_or_equal' => 'The payment date cannot be in the future.',
        ];
    }

    private function gone(): void
    {
        session()->flash('status', 'That salary record no longer exists.');

        $this->redirectRoute('salaries.index', navigate: true);
    }

    public function markPaid(): void
    {
        $this->formError = null;
        $this->payment_date = trim($this->payment_date);

        $record = SalaryRecord::query()->with('employee')->find($this->recordId);

        if (! $record) {
            $this->gone();

            return;
        }

        // Paid in another tab or by someone else: show the record as it now is.
        if ($record->isPaid()) {
            session()->flash('error', 'This salary record is already paid.');
            $this->redirectRoute('salaries.show', $record, navigate: true);

            return;
        }

        $this->validate();

        try {
            // Locks the row, checks that nothing changed since this page was opened,
            // and records the payment, its date and who recorded it.
            $record->recordPayment(auth()->user(), $this->payment_date, $this->expectedNet, $this->loadedVersion);
        } catch (\DomainException $e) {
            $this->formError = $e->getMessage();

            return;
        }

        session()->flash('status', "Salary {$record->salary_id} for {$record->employee->full_name} was marked as paid on "
            .$record->payment_date->format('F j, Y').'. Net salary: ₱'.number_format((float) $record->net_salary, 2).'.');

        $this->redirectRoute('salaries.show', $record, navigate: true);
    }

    public function render()
    {
        // The record may have been deleted in another tab while this panel was open.
        if (! $this->salary) {
            $this->gone();
        }

        return view('livewire.salaries.payment');
    }
}