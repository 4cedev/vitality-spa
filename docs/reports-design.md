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