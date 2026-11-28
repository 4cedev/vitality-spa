<?php

namespace App\Livewire\Services;

use App\Livewire\Services\Concerns\ManagesServiceForm;
use App\Models\Service;
use App\Models\ServiceCategory;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Component;

class Edit extends Component
{
    use ManagesServiceForm;

    public Service $service;

    // Runs on every request to this component, so Front Desk cannot submit it either.
    public function boot(): void
    {
        Gate::authorize('admin');
    }

    public function mount(Service $service): void
    {
        $this->service = $service;

        $this->service_name = $service->service_name;
        $this->service_category_id = (string) $service->service_category_id;
        $this->duration = (string) $service->duration;
        $this->price = (string) $service->price;
    }

    #[Computed]
    public function categories()
    {
        return ServiceCategory::query()->orderBy('category_name')->get();
    }

    public function save(): void
    {
        $data = $this->validatedServiceData(ignoreId: $this->service->id);

        if ($data === null) {
            return;
        }

        // service_id is not fillable, so it can never change here.
        $this->service->fill($data);
        $changed = $this->service->isDirty();
        $this->service->save();

        session()->flash('status', $changed
            ? "{$this->service->service_name} ({$this->service->service_id}) was updated."
            : "No changes were made to {$this->service->service_name} ({$this->service->service_id}).");

        $this->redirectRoute('services.show', $this->service, navigate: true);
    }

    public function render()
    {
        return view('livewire.services.edit');
    }
}