<?php

use Illuminate\Support\Facades\Route;
use App\Models\Employee;
use App\Models\Service;
use App\Models\ServiceTransaction;
use App\Models\Expense;

Route::view('/', 'welcome')->name('home');

require __DIR__.'/settings.php';

Route::view('dashboard', 'dashboard')
    ->middleware('auth')
    ->name('dashboard');

Route::middleware(['auth', 'can:admin'])->group(function () {
    Route::view('users', 'users.index')->name('users.index');

    Route::view('employees', 'employees.index')->name('employees.index');
    Route::view('employees/create', 'employees.create')->name('employees.create');

    Route::get('employees/{employee}', fn (Employee $employee) => view('employees.show', ['employee' => $employee]))
        ->name('employees.show');

    Route::get('employees/{employee}/edit', fn (Employee $employee) => view('employees.edit', ['employee' => $employee]))
        ->name('employees.edit');

    Route::view('service-categories', 'service-categories.index')->name('service-categories.index');

    Route::get('services/{service}/edit', fn (Service $service) => view('services.edit', ['service' => $service]))
        ->where('service', 'S-[0-9]+')
        ->name('services.edit');

    Route::view('services/create', 'services.create')->name('services.create');
});

Route::middleware('auth')->group(function () {
    Route::view('services', 'services.index')->name('services.index');

    Route::get('services/{service}', fn (Service $service) => view('services.show', ['service' => $service]))
        ->where('service', 'S-[0-9]+')
        ->name('services.show');

    Route::view('transactions', 'transactions.index')->name('transactions.index');

    Route::view('transactions/create', 'transactions.create')->name('transactions.create');

    Route::get('transactions/{transaction}', fn (ServiceTransaction $transaction) => view('transactions.show', ['transaction' => $transaction]))
        ->where('transaction', 'ST-[0-9]+')
        ->name('transactions.show');

    Route::get('expenses', function () {
        $user = auth()->user();

        return view('expenses.index', [
            // The Administrator sees every expense; Front Desk sees only the ones they recorded.
            'recent' => Expense::query()
                ->with('recorder')
                ->when(! $user->isAdmin(), fn ($query) => $query->where('recorded_by', $user->id))
                ->latest('id')
                ->limit(10)
                ->get(),
        ]);
    })->name('expenses.index');

    Route::view('expenses/create', 'expenses.create')->name('expenses.create');

    Route::view('session-timer', 'session-timer.index')->name('sessions.index');
});