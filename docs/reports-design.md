# Reports: data sources and calculation rules (verified in Task 1)

## Access
Administrator only. Front Desk has no access to any report.

## Date ranges
From and To dates, both days included (start of the first day to the end of the last day, app timezone). One range is shared by all four reports. Default: this month.

## Service and Income Report
- Income = net_amount of paid transactions whose paid_at is in the range. Gross = total_amount, discounts = discount_amount.
- Service activity = completed lines in those transactions, per service, category and employee: count, net amount, commission. Cancelled lines are excluded.
- Unpaid transactions are not income. Completed work that is not yet paid is shown as information only.

## Expense Report
- Date: expense_date by default, or payment_date (choice built in Task 5).
- Totals: all, paid and unpaid, and by category. Deleted expenses are excluded automatically.
- Helpers: Expense::spentBetween(), paidBetween(), paid(), unpaid(), sumCents().

## Salary Report
- Date: pay periods that overlap the range by default, or payment_date (choice built in Task 6).
- Totals: net salary paid and unpaid, plus basic, commission, allowance and deductions.
- Helpers: SalaryRecord::overlapping(), paid(), unpaid().

## Financial Summary (cash basis)
- Income = net income of paid transactions by paid_at.
- Paid expenses = paid expenses by payment_date. Paid salaries = paid salary records by payment_date.
- Net result = income - paid expenses - paid salaries. It can be negative.
- Commission is part of salary and is never subtracted separately.
- Unpaid expenses, unpaid salaries and completed-but-unpaid work are information only.
- Note: salaries are prepared after a pay period ends, so the latest period overstates the result until its salaries are paid.

## Rules for all reports
- Amounts are DECIMAL(10,2), added up in whole centavos by the database, and shown as ₱1,234.50.
- Run salary:verify, expenses:verify and timer:verify before relying on the numbers.
- There are no refunds or voids, so income is never reversed.

## Built in Tasks 3 and 4

- `App\Support\ReportRange` is the one place where a report period is worked out and checked: presets Today, This Week (Monday to Sunday), This Month (default) and Custom Range. Custom needs two real dates between 2000 and 2099 with the start not after the end. Both end days are included.
- The shared date filter is `<x-reports.date-filter>` on the Reports page. The period is kept in the address (?preset=, &from=, &to=) and applies to every report tab.
- The income report (`App\Livewire\Reports\Income`, queries in `App\Support\IncomeReport`) counts paid transactions by paid_at: sales, discounts and net income from the transactions, and services performed and commission from their completed service lines. It breaks the results down by category, service and employee, and lists the transactions and the individual service lines (15 per page).
- The report checks that the service lines add up to the transaction totals, and warns if they do not.
- Completed work in unpaid transactions is shown as information only, as of now.
- Run `salary:verify`, `expenses:verify` and `timer:verify` before relying on the numbers.

## Built in Tasks 5 and 6

- The Expense Report (`App\Livewire\Reports\Expenses`, queries in `App\Support\ExpenseReport`) counts expenses either by the expense date (default: includes paid and unpaid) or by the payment date (paid only, so unpaid never appears). It shows total, paid and unpaid with counts, a category breakdown with paid and unpaid per category, and the individual expenses with their payment status and payment date. It always covers every expense (Administrator only).
- In the payment date view, what is still owed for expenses spent in the period is shown as an information line, never mixed into the paid total.
- The Salary Report (`App\Livewire\Reports\Salary`, queries in `App\Support\SalaryReport`) finds salary records either by pay period (records whose period overlaps the dates, default) or by payment date (paid records only). It shows total, paid and unpaid net salary, the basic, commission, allowance and deduction totals, and the individual records. Figures come from the saved records and are never recalculated from transactions.
- The Salary Report warns if the saved net salaries ever do not equal basic + commission + allowance - deductions.
- Both reports share the period chosen in the Reports page filter, are Administrator-only, exclude deleted records, and add amounts up in whole centavos in the database.

## Built in Task 7: the Financial Summary

- `App\Support\FinancialSummary` (shown by `App\Livewire\Reports\Summary`) is a cash view: Financial balance = service income - paid expenses - paid salaries for the period. It is not a profit and loss statement, and the screen says so. The balance is never called profit.
- Service income: net amount of paid transactions by paid_at (the same figure as the Income report). Paid expenses: expenses with status paid by their payment_date. Paid salaries: salary records with status paid by their payment_date. Each reuses the matching report class, so the summary cannot disagree with the other tabs.
- Unpaid expenses, unpaid salary records and completed work waiting for payment are shown for information and are never in the balance.
- Commission is part of the paid salary and is never deducted a second time. It is shown as a component of the paid salaries.
- Nothing is counted twice: income, expenses and salaries come from three different tables, and each row has a single payment date, so it falls into exactly one period.
- When the period includes today, the screen warns that salaries are prepared after a pay period ends, so recent periods can look better than they will once those salaries are paid.
- Administrator only. Deleted records are never counted.