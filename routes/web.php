<?php

use Illuminate\Support\Facades\Route;
use App\Models\Employee;
use App\Models\Service;
use App\Models\ServiceTransaction;
use App\Models\Expense;
use App\Models\SalaryRecord;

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

    Route::get('expenses/{expense}/edit', fn (Expense $expense) => view('expenses.edit', ['expense' => $expense]))
        ->where('expense', 'EXP-[0-9]+')
        ->name('expenses.edit');

    Route::view('salaries', 'salaries.index')->name('salaries.index');

    Route::get('salaries/{salary}', fn (SalaryRecord $salary) => view('salaries.show', ['salary' => $salary]))
        ->where('salary', 'SAL-[0-9]+')
        ->name('salaries.show');

    Route::view('salaries/create', 'salaries.create')->name('salaries.create');

    Route::get('salaries/{salary}/edit', function (SalaryRecord $salary) {
        // A paid record is locked, so there is nothing to edit.
        if ($salary->isPaid()) {
            return redirect()->route('salaries.show', $salary)
                ->with('error', 'A paid salary record cannot be changed.');
        }

        return view('salaries.edit', ['salary' => $salary]);
    })->where('salary', 'SAL-[0-9]+')->name('salaries.edit');

    Route::view('reports', 'reports.index')->name('reports.index');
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

    Route::view('expenses', 'expenses.index')->name('expenses.index');
    Route::view('expenses/create', 'expenses.create')->name('expenses.create');

    Route::get('expenses/{expense}', function (Expense $expense) {
        // Front Desk can open only the expenses they recorded.
        abort_unless($expense->isVisibleTo(auth()->user()), 403);

        return view('expenses.show', ['expense' => $expense]);
    })->where('expense', 'EXP-[0-9]+')->name('expenses.show');

    Route::view('session-timer', 'session-timer.index')->name('sessions.index');
});