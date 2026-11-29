<?php

namespace App\Livewire\Transactions;

use App\Enums\ServiceStatus;
use App\Models\Employee;
use App\Models\Service;
use App\Models\ServiceTransaction;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Component;

class ServiceLines extends Component
{
    public const MAX_LINES = 50;
    public const MAX_QUANTITY = 20;

    public ServiceTransaction $transaction;

    public string $service_id = '';
    public string $quantity = '1';

    // Bumped on every assignment or discount attempt so those inputs are rebuilt
    // and always show what is actually saved, even when a value was rejected.
    public int $tick = 0;

    public ?string $notice = null;
    public ?string $error = null;

    // Open to any signed-in staff member (Administrator and Front Desk).
    public function boot(): void
    {
        abort_unless(auth()->check(), 403);
    }

    public function mount(ServiceTransaction $transaction): void
    {
        $this->transaction = $transaction;
    }

    #[Computed]
    public function services()
    {
        return Service::query()
            ->with('category')
            ->join('service_categories', 'service_categories.id', '=', 'services.service_category_id')
            ->orderBy('service_categories.category_name')
            ->orderBy('services.service_name')
            ->orderBy('services.duration')
            ->select('services.*')
            ->get();
    }

    #[Computed]
    public function employees()
    {
        return Employee::query()->active()->orderBy('full_name')->get();
    }

    #[Computed]
    public function details()
    {
        return $this->transaction->details()->with('service.category', 'employee')->get();
    }

    protected function rules(): array
    {
        return [
            'service_id' => ['required', 'integer', 'exists:services,id'],
            'quantity' => ['required', 'integer', 'between:1,'.self::MAX_QUANTITY],
        ];
    }

    protected function messages(): array
    {
        return [
            'service_id.required' => 'Please choose a service.',
            'service_id.integer' => 'Please choose a valid service.',
            'service_id.exists' => 'Please choose a valid service.',
            'quantity.required' => 'Please enter a quantity.',
            'quantity.integer' => 'The quantity must be a whole number.',
            'quantity.between' => 'The quantity must be between 1 and '.self::MAX_QUANTITY.'.',
        ];
    }

    public function addService(): void
    {
        $this->notice = null;
        $this->error = null;
        $this->quantity = trim($this->quantity);

        $this->validate();

        $quantity = (int) $this->quantity;
        $serviceId = (int) $this->service_id;

        try {
            $outcome = DB::transaction(function () use ($quantity, $serviceId) {
                // Lock the transaction so two people adding at once cannot exceed the
                // limit, or add services to a transaction that was just paid.
                $transaction = ServiceTransaction::query()->lockForUpdate()->findOrFail($this->transaction->id);

                if (! $transaction->isOpen()) {
                    return 'closed';
                }

                if ($transaction->details()->count() + $quantity > self::MAX_LINES) {
                    return 'limit';
                }

                $service = Service::findOrFail($serviceId);

                for ($i = 0; $i < $quantity; $i++) {
                    // Price and duration are copied from the service at this moment.
                    $transaction->details()->create([
                        'service_id' => $service->id,
                        'duration' => $service->duration,
                        'service_price' => $service->price,
                    ]);
                }

                // Amounts are always calculated here on the server.
                $transaction->recalculate();

                return $service;
            });
        } catch (\OverflowException) {
            $this->error = 'The transaction total would be too large.';

            return;
        }

        if ($outcome === 'closed') {
            $this->error = 'This transaction is already paid, so its services can no longer be changed.';

            return;
        }

        if ($outcome === 'limit') {
            $this->error = 'A transaction can hold at most '.self::MAX_LINES.' services.';

            return;
        }

        $this->notice = $quantity === 1
            ? "{$outcome->service_name} was added."
            : "{$outcome->service_name} was added {$quantity} times.";

        $this->reset(['service_id', 'quantity']);
        $this->dispatch('transaction-changed');
    }

    public function removeLine(int $detailId): void
    {
        $this->notice = null;
        $this->error = null;

        $outcome = DB::transaction(function () use ($detailId) {
            $transaction = ServiceTransaction::query()->lockForUpdate()->findOrFail($this->transaction->id);

            // Looking it up through this transaction means a line that belongs to
            // another transaction can never be removed from here.
            $detail = $transaction->details()->with('service')->where('id', $detailId)->first();

            if (! $detail) {
                return 'missing';
            }

            if (! $transaction->isOpen()) {
                return 'closed';
            }

            if ($detail->service_status !== ServiceStatus::Pending) {
                return 'started';
            }

            $detail->delete();
            $transaction->recalculate();

            return $detail;
        });

        $this->error = match (true) {
            $outcome === 'missing' => 'That service entry no longer exists.',
            $outcome === 'closed' => 'This transaction is already paid, so its services can no longer be changed.',
            $outcome === 'started' => 'Only services that have not started can be removed.',
            default => null,
        };

        if ($this->error === null) {
            $this->notice = "{$outcome->service->service_name} was removed.";
        }

        $this->dispatch('transaction-changed');
    }

    public function assignEmployee(int $detailId, string $employeeId): void
    {
        $this->notice = null;
        $this->error = null;
        $this->tick++;

        $employeeId = trim($employeeId);

        if ($employeeId !== '' && ! ctype_digit($employeeId)) {
            $this->error = 'Please choose a valid employee.';

            return;
        }

        $outcome = DB::transaction(function () use ($detailId, $employeeId) {
            $transaction = ServiceTransaction::query()->lockForUpdate()->findOrFail($this->transaction->id);

            $detail = $transaction->details()->with('service')->where('id', $detailId)->first();

            if (! $detail) {
                return 'missing';
            }

            if (! $transaction->isOpen()) {
                return 'closed';
            }

            if ($detail->service_status !== ServiceStatus::Pending) {
                return 'started';
            }

            if ($employeeId === '') {
                $detail->update(['assigned_employee_id' => null]);

                return ['unassigned', $detail, null];
            }

            // Locking the employee row keeps this from racing with a deactivation.
            $employee = Employee::query()->lockForUpdate()->find((int) $employeeId);

            if (! $employee) {
                return 'invalid';
            }

            // Keeping the current employee is always fine; a new one must be active.
            if (! $employee->is_active && (int) $detail->assigned_employee_id !== $employee->id) {
                return 'inactive';
            }

            $detail->update(['assigned_employee_id' => $employee->id]);

            return ['assigned', $detail, $employee];
        });

        if (is_string($outcome)) {
            $this->error = match ($outcome) {
                'missing' => 'That service entry no longer exists.',
                'closed' => 'This transaction is already paid, so its services can no longer be changed.',
                'started' => 'The employee can only be changed before the service has started.',
                'invalid' => 'Please choose a valid employee.',
                'inactive' => 'That employee is inactive and cannot be assigned.',
            };

            return;
        }

        [$kind, $detail, $employee] = $outcome;

        $this->notice = $kind === 'assigned'
            ? "{$employee->full_name} was assigned to {$detail->service->service_name}."
            : "{$detail->service->service_name} is now unassigned.";
    }

    public function setDiscount(int $detailId, string $value): void
    {
        $this->notice = null;
        $this->error = null;
        $this->tick++;

        // Accept "₱1,000.50"; an empty box means no discount.
        $clean = str_replace(['₱', ',', ' '], '', trim($value));
        $clean = $clean === '' ? '0' : $clean;

        if (str_starts_with($clean, '-')) {
            $this->error = 'The discount cannot be negative.';

            return;
        }

        if (! preg_match('/^\d{1,8}(\.\d{1,2})?$/', $clean)) {
            $this->error = 'Enter a valid discount amount, for example 50 or 50.50.';

            return;
        }

        $discountCents = Money::cents($clean);

        $outcome = DB::transaction(function () use ($detailId, $discountCents) {
            $transaction = ServiceTransaction::query()->lockForUpdate()->findOrFail($this->transaction->id);

            $detail = $transaction->details()->with('service')->where('id', $detailId)->first();

            if (! $detail) {
                return 'missing';
            }

            if (! $transaction->isOpen()) {
                return 'closed';
            }

            if ($detail->service_status === ServiceStatus::Cancelled) {
                return 'cancelled';
            }

            $priceCents = Money::cents($detail->service_price);

            // The limit is checked here on the server, never trusted from the browser.
            if ($discountCents > $priceCents) {
                return ['exceeds', $priceCents];
            }

            $detail->forceFill(['discount_amount' => Money::format($discountCents)])->save();
            $transaction->recalculate();

            return ['saved', $detail, $discountCents];
        });

        if (is_string($outcome)) {
            $this->error = match ($outcome) {
                'missing' => 'That service entry no longer exists.',
                'closed' => 'This transaction is already paid, so its services can no longer be changed.',
                'cancelled' => 'A cancelled service cannot be discounted.',
            };

            return;
        }

        if ($outcome[0] === 'exceeds') {
            $this->error = 'The discount cannot be more than the service price (₱'.number_format($outcome[1] / 100, 2).').';

            return;
        }

        [, $detail, $cents] = $outcome;

        $this->notice = $cents === 0
            ? "Discount removed from {$detail->service->service_name}."
            : "Discount for {$detail->service->service_name} set to ₱".number_format($cents / 100, 2).'.';

        $this->dispatch('transaction-changed');
    }

    public function render()
    {
        // Always show the saved totals, including changes made by someone else.
        $this->transaction->refresh();

        return view('livewire.transactions.service-lines');
    }

    public function changeStatus(int $detailId, string $status): void
    {
        $this->notice = null;
        $this->error = null;

        $target = ServiceStatus::tryFrom($status);

        if (! $target) {
            $this->error = 'Please choose a valid status.';

            return;
        }

        $outcome = DB::transaction(function () use ($detailId, $target) {
            // Lock the transaction so two people cannot change the same service at once.
            $transaction = ServiceTransaction::query()->lockForUpdate()->findOrFail($this->transaction->id);

            // Looking it up through this transaction means a line that belongs to
            // another transaction can never be changed from here.
            $detail = $transaction->details()->with('service', 'employee')->where('id', $detailId)->first();

            if (! $detail) {
                return 'missing';
            }

            if (! $transaction->isOpen()) {
                return 'closed';
            }

            try {
                $detail->moveTo($target);
            } catch (\DomainException $e) {
                return ['refused', $e->getMessage()];
            }

            // A cancelled service leaves the totals, so they must be recalculated.
            if ($target === ServiceStatus::Cancelled) {
                $transaction->recalculate();
            }

            return ['changed', $detail];
        });

        if ($outcome === 'missing') {
            $this->error = 'That service entry no longer exists.';

            return;
        }

        if ($outcome === 'closed') {
            $this->error = 'This transaction is already paid, so its services can no longer be changed.';

            return;
        }

        if ($outcome[0] === 'refused') {
            $this->error = $outcome[1];

            return;
        }

        $detail = $outcome[1];
        $name = $detail->service->service_name;

        $this->notice = match ($target) {
            ServiceStatus::InProgress => "{$name} started with {$detail->employee->full_name}.",
            ServiceStatus::Completed => "{$name} was completed.",
            ServiceStatus::Cancelled => "{$name} was cancelled.",
            default => "{$name} was updated.",
        };

        $this->dispatch('transaction-changed');
    }
}