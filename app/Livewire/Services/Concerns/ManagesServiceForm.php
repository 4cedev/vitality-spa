<?php

namespace App\Livewire\Services\Concerns;

use App\Models\Service;
use Illuminate\Support\Str;

trait ManagesServiceForm
{
    public string $service_name = '';
    public string $service_category_id = '';
    public string $duration = '';
    public string $price = '';

    protected function rules(): array
    {
        return [
            'service_name' => [
                'required', 'string', 'min:2', 'max:150',
                "regex:/^[\pL\pN\s&\-\/'’(),.+]+$/u",
            ],
            'service_category_id' => ['required', 'integer', 'exists:service_categories,id'],
            'duration' => ['nullable', 'integer', 'between:1,1440'],
            'price' => [
                'bail', 'required',
                'regex:/^\d{1,8}(\.\d{1,2})?$/',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if ((float) $value <= 0) {
                        $fail('The price must be greater than zero.');
                    }
                },
            ],
        ];
    }

    protected function messages(): array
    {
        return [
            'service_name.required' => 'Please enter the service name.',
            'service_name.min' => 'The service name must be at least 2 characters.',
            'service_name.max' => 'The service name must not be longer than 150 characters.',
            'service_name.regex' => 'Use only letters, numbers, spaces and these symbols: & - / \' ( ) , . +',
            'service_category_id.required' => 'Please choose a category.',
            'service_category_id.integer' => 'Please choose a valid category.',
            'service_category_id.exists' => 'Please choose a valid category.',
            'duration.integer' => 'Duration must be a whole number of minutes, for example 60.',
            'duration.between' => 'Duration must be between 1 and 1440 minutes.',
            'price.required' => 'Please enter the price.',
            'price.regex' => 'Enter a valid price with at most two decimals, for example 850 or 850.50.',
        ];
    }

    /**
     * Clean, validate and check for duplicates. Returns the data ready to save,
     * or null if the same service already exists (an error is then shown).
     * $ignoreId is the service being edited, so it never counts as its own duplicate.
     */
    protected function validatedServiceData(?int $ignoreId = null): ?array
    {
        // Trim, collapse repeated spaces, and strip the peso sign, commas and spaces.
        $this->service_name = trim(preg_replace('/\s+/', ' ', $this->service_name));
        $this->duration = trim($this->duration);
        $this->price = str_replace(['₱', ',', ' '], '', trim($this->price));

        $this->validate();

        $categoryId = (int) $this->service_category_id;
        $duration = $this->duration === '' ? null : (int) $this->duration;

        $duplicate = Service::query()
            ->where('service_category_id', $categoryId)
            ->whereRaw('LOWER(service_name) = ?', [Str::lower($this->service_name)])
            ->when(
                $duration === null,
                fn ($query) => $query->whereNull('duration'),
                fn ($query) => $query->where('duration', $duration),
            )
            ->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))
            ->exists();

        if ($duplicate) {
            $this->addError('service_name', 'This service already exists in this category with the same duration.');

            return null;
        }

        return [
            'service_category_id' => $categoryId,
            'service_name' => $this->service_name,
            'duration' => $duration,
            'price' => $this->price,
        ];
    }
}