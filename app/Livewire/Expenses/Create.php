<?php

namespace App\Livewire\Expenses;

use App\Enums\ExpenseCategory;
use App\Enums\PaymentStatus;
use App\Models\Expense;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\Rule;
use Livewire\Component;

class Create extends Component
{
    public string $expense_date = '';
    public string $category = '';
    public string $description = '';
    public string $amount = '';
    public string $payment_status = 'paid';
    public string $payment_date = '';

    public ?string $formError = null;

    // Open to any signed-in staff member (Administrator and Front Desk).
    public function boot(): void
    {
        abort_unless(auth()->check(), 403);
    }

    public function mount(): void
    {
        $today = now()->format('Y-m-d');

        $this->expense_date = $today;
        $this->payment_date = $today;
    }

    // Switching the status hides or shows the payment date, so clear its old errors.
    public function updatedPaymentStatus(): void
    {
        $this->resetValidation('payment_date');
    }

    protected function rules(): array
    {
        $today = now()->format('Y-m-d');

        return [
            'expense_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:'.$today],
            'category' => ['required', Rule::enum(ExpenseCategory::class)],
            'description' => ['required', 'string', 'min:3', 'max:255'],
            'amount' => [
                'bail',
                'required',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (is_numeric($value) && (float) $value <= 0) {
                        $fail('The amount must be greater than zero.');
                    }
                },
                'regex:/^\d{1,8}(\.\d{1,2})?$/',
            ],
            'payment_status' => ['required', Rule::enum(PaymentStatus::class)],
            'payment_date' => [
                'bail',
                Rule::requiredIf(fn () => $this->payment_status === PaymentStatus::Paid->value),
                'nullable',
                'date_format:Y-m-d',
                'after_or_equal:expense_date',
                'before_or_equal:'.$today,
            ],
        ];
    }

    protected function messages(): array
    {
        return [
            'expense_date.required' => 'Please enter the date the money was spent.',
            'expense_date.date_format' => 'Enter a valid date.',
            'expense_date.after_or_equal' => 'Enter a valid date.',
            'expense_date.before_or_equal' => 'The expense date cannot be in the future.',
            'category.required' => 'Please choose a category.',
            'category.enum' => 'Please choose a valid category.',
            'description.required' => 'Please enter a description.',
            'description.min' => 'The description must be at least 3 characters.',
            'description.max' => 'The description must not be longer than 255 characters.',
            'amount.required' => 'Please enter the amount.',
            'amount.regex' => 'Enter a valid amount with at most two decimals, for example 1200 or 1200.50.',
            'payment_status.required' => 'Please choose a payment status.',
            'payment_status.enum' => 'Please choose a valid payment status.',
            'payment_date.required' => 'Please enter the date the expense was paid.',
            'payment_date.date_format' => 'Enter a valid date.',
            'payment_date.after_or_equal' => 'The payment date cannot be before the expense date.',
            'payment_date.before_or_equal' => 'The payment date cannot be in the future.',
        ];
    }

    public function save(): void
    {
        $this->formError = null;

        // Clean the input before validating: drop control characters, collapse
        // repeated spaces, and strip the peso sign, commas and spaces from the amount.
        $this->description = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $this->description)));
        $this->amount = str_replace(['₱', ',', ' '], '', trim($this->amount));
        $this->expense_date = trim($this->expense_date);
        $this->payment_date = trim($this->payment_date);

        // An unpaid expense has no payment date, so anything left in that field is ignored.
        if ($this->payment_status !== PaymentStatus::Paid->value) {
            $this->payment_date = '';
        }

        $this->validate();

        $paid = $this->payment_status === PaymentStatus::Paid->value;

        $data = [
            'expense_date' => $this->expense_date,
            'description' => $this->description,
            'category' => $this->category,
            'amount' => $this->amount,
            'payment_status' => $this->payment_status,
            'payment_date' => $paid ? $this->payment_date : null,
        ];

        try {
            // expense_id and recorded_by are set by the model. If two people save at the
            // same instant and collide on the unique index, try again with the next number.
            $expense = retry(
                3,
                fn () => Expense::create($data),
                0,
                fn ($e) => $e instanceof UniqueConstraintViolationException,
            );
        } catch (\DomainException $e) {
            // The model's own safety net refused it. The form checks first, so this is rare.
            $this->formError = $e->getMessage();

            return;
        }

        session()->flash('status', "Expense {$expense->expense_id} ({$expense->category->label()}, ₱"
            .number_format((float) $expense->amount, 2).') was recorded.');

        $this->redirectRoute('expenses.index', navigate: true);
    }

    public function render()
    {
        return view('livewire.expenses.create');
    }
}