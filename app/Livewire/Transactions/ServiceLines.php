<?php

namespace App\Livewire\Transactions;

use App\Enums\ServiceStatus;
use App\Models\Service;
use App\Models\ServiceTransaction;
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
    public function details()
    {
        return $this->transaction->details()->with('service.category')->get();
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
                // Status starts as Pending, and amounts are calculated in Task 5.
                $transaction->details()->create([
                    'service_id' => $service->id,
                    'duration' => $service->duration,
                    'service_price' => $service->price,
                ]);
            }

            return $service;
        });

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
    }

    public function render()
    {
        return view('livewire.transactions.service-lines');
    }
}