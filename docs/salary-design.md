# Salary Management: dependencies and design (verified in Task 1)

## What already exists and will be reused

- employees: id, employee_id (EMP-), is_active. No pay fields. Employees are deactivated, never deleted.
- transaction_details.commission: DECIMAL(10,2), 30% of net_amount rounded half up to the centavo, 0 for cancelled services. Final only once the transaction is paid.
- service_transactions.paid_at (datetime) and payment_status. A paid transaction holds only completed or cancelled services and is locked.
- Employee::transactionDetails() through assigned_employee_id (restrict delete).
- PaymentStatus enum, App\Support\Money, the admin gate, ID and soft-delete conventions from Expenses.

## What is missing

- Attendance: none. Absences and lates are entered as deductions.
- Salary table, model, pages (the sidebar entry exists: admin-only, route name salaries.index).
- Basic salary: typed on each salary record, prefilled from the employee's previous record.
- An index on service_transactions.paid_at.

## Proposed table `salary_records` (built in Task 2)

| Column | Type | Rules | Document field |
|---|---|---|---|
| id | BIGINT | Primary key | (internal) |
| salary_id | VARCHAR(20) | Unique, generated (SAL-0001), not fillable, never reused | Salary Record ID |
| employee_id | FK to employees | Required, restrict delete | Employee ID |
| pay_period_start | DATE | Required, plain date | Pay Period Start |
| pay_period_end | DATE | Required, not before the start | Pay Period End |
| basic_salary | DECIMAL(10,2), unsigned | Required | Basic Salary |
| total_commission | DECIMAL(10,2), unsigned | Calculated and saved from the paid transactions in the period | Total Commission |
| allowance | DECIMAL(10,2), unsigned | Default 0 (addition to the document) | (new) |
| deductions | DECIMAL(10,2), unsigned | Default 0 | Deductions |
| net_salary | DECIMAL(10,2), unsigned | Calculated: basic + commission + allowance - deductions, never below 0 | Net Salary |
| payment_status | VARCHAR(20) | Default unpaid, reuses PaymentStatus, indexed | Payment Status |
| payment_date | DATE | Required when paid, empty when unpaid | Payment Date |
| notes | VARCHAR(500) | Optional, explains deductions or allowances (addition) | (new) |
| prepared_by | FK to users | Set automatically, restrict delete | (new) |
| paid_by | FK to users | Set when payment is recorded, restrict delete | (new) |
| deleted_at, deleted_by | TIMESTAMP, FK | Soft delete of unpaid records only | (system) |
| created_at, updated_at | TIMESTAMP | Automatic | |

## Calculation rules

1. Commission counts completed services, assigned to the employee, in transactions that are paid, whose paid_at falls from the start of the first day to the end of the last day of the period (app timezone).
2. Total commission is the sum of the saved line commissions, not recalculated from a rate.
3. The calculated amounts are saved on the salary record, so later changes elsewhere never alter it.
4. One salary record per employee per period, and periods for the same employee cannot overlap, so no service is paid twice.
5. A paid salary record is never deleted, and never set back to unpaid.

## Access

Administrator only, repeated in each component's boot(). Front Desk has no access to Salary.

## Notes

- Dates use the date:Y-m-d cast, so SQLite and MySQL agree.
- Run `php artisan transactions:recalculate` only before payroll is used. It will be changed to skip paid transactions in Task 3.

## Built in Task 2

- salary_records.employee_id is the employee's internal number, as in the project document. The EMP-001 code is `$salary->employee->employee_id`.
- The ID, total commission, net salary, payment status, payment date and the users are not mass assignable. The model works out the net salary on every save.
- Payment is recorded by a dedicated action in Task 7, not through a form field.
- Whether a paid record's amounts can still be corrected is a Task 6 decision. For now the model only forbids setting a paid record back to unpaid and deleting it.
- Service_transactions.paid_at is now indexed for the commission queries.

## Built in Task 3: the calculator

- `App\Support\SalaryCalculator::calculate(employee, start, end, basic, deductions, dailyAllowance, allowanceDays)` returns a `SalaryCalculation`. It only reads data.
- Eligible services: completed, assigned to the employee (active or inactive), in a paid transaction whose paid_at is from the start of the first day to the end of the last day (app timezone).
- Commission is the sum of the saved line commissions. The calculator also works out 30% of each net (half up) and reports differences through mismatchCount and isConsistent(). Task 4 refuses to prepare a salary that is not consistent.
- Allowance is a daily rate times the number of days, entered by the owner (there is no attendance data). Days cannot exceed the days in the period.
- Deductions cannot exceed the total earnings, so the net is never negative.
- `SalaryCalculator::lines()` returns the services behind the commission for the breakdown.
- `transactions:recalculate` now skips paid transactions, so the commissions behind a salary cannot change.

## Built in Task 4: preparing a salary record

- The Prepare Salary form is Administrator-only. Front Desk has no access to any Salary page.
- The employee dropdown includes inactive employees. Basic salary is prefilled from the employee's latest record.
- The period must have ended (its last day is before today). It cannot be longer than 366 days.
- The review on screen is a preview. Saving recalculates everything in a database transaction with the employee row locked, so the amounts never come from the browser and overlapping periods cannot be created at the same instant.
- A salary cannot be prepared when any eligible service has a commission that is not 30% of its net amount.
- The allowance is saved as one amount, and its rate and days are added to the notes automatically.
- Salary records are created unpaid. Payment is recorded in Task 7.

## Built in Task 5: list and details

- The Salary Records list shows employee, period, basic, commission, allowance, deductions, net and payment status, newest pay period first, 15 per page.
- The details page shows the full breakdown and record information, and the services behind the commission, recomputed from the saved transactions (up to 100 shown).
- A warning appears on the details page if those services no longer add up to the saved commission. The saved figure is always the one that counts.
- Both pages are Administrator-only, and deleted records return 404.
- Edit and delete are added in Task 6, and payment in Task 7. Search and filters are Task 8.

## Built in Task 6: corrections

- An unpaid record can be edited: basic salary, allowance (daily rate and days), deductions and notes. The employee, pay period, Salary ID and preparer cannot change. To fix a wrong period, delete the unpaid record and prepare it again.
- Saving recalculates the commission and net salary on the server from the saved transactions, and tells the owner when the commission changed.
- A paid record cannot be changed at all. The model refuses any change to its employee, period, amounts or notes, and the edit page sends the admin back to the details with a message. Paid records can never be deleted.
- Unpaid records can be deleted by the Administrator only (hidden, with who deleted it). Their Salary ID is never reused, and the period can be prepared again.
- An edit based on a form that is out of date (changed, paid or deleted elsewhere) is refused instead of overwriting.
- The allowance note is written and read by `SalaryRecord::allowanceNote()` and `splitNotes()`, so the Prepare and Edit forms always agree.

## Built in Task 7: payment recording

- The Payment panel on the details page marks an unpaid record as paid, with a payment date (default today, not in the future, not before the pay period starts) and the user who recorded it.
- The amounts and notes never change when paying. A paid record is locked for good: no edits, no deletion, no setting back to unpaid. There is no void feature.
- Recording a payment locks the row and refuses if the record was changed after the panel was opened (last-updated time or net salary), if it was already paid, or if the saved commission no longer matches the paid transactions in its period (or breaks the 30% rule). Edit the record to refresh it first.
- The Salary list has Unpaid (default), Paid and All tabs with counts and totals, kept in the page address (?tab=). The Pay button on an unpaid row opens its payment panel.
- Salary is Administrator-only throughout.

## Built in Task 2: the Reports page

- /reports (route name reports.index, Administrator only) has four tabs: Service & Income, Expenses, Salary and Financial Summary. The tab is kept in the page address (?report=).
- Every report uses <x-reports.section> for its title, description, date basis and results. The date filters are shared by all four reports and sit above the results (Task 3).
- The report definitions (label, title, description, date basis) live in `App\Livewire\Reports\Index::REPORTS`.

## Built in Task 8: verification and optimization

- `php artisan reports:verify [--from=YYYY-MM-DD --to=YYYY-MM-DD]` recomputes every report figure directly from the tables in PHP and compares it with what each report shows: income, services performed and commission, the three income breakdowns, expenses and salaries by both date bases, their category breakdowns and listings, and the financial summary. It also splits the period in two to check that nothing is counted twice, checks the indexes the reports rely on, and prints how long it took. With no dates it checks this month and last month. It only reads data.
- Run `reports:verify` after deploying, after correcting any data directly, and before relying on a month's figures. Run `salary:verify`, `expenses:verify` and `timer:verify` too.
- Added a composite index on service_transactions (payment_status, paid_at), because every income and commission query filters on both.
- Every report adds amounts up in the database, paginates its lists and loads related records in one query, so the number of queries does not grow with the amount of data (tested with hundreds of records). Results are deliberately not cached, so a figure is never older than the records behind it.
- Reports are read-only. Viewing them or verifying them changes no data.