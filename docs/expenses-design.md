# Expenses: database design (verified in Task 1)

## Table `expenses`

| Column | Type | Rules | Document field |
|---|---|---|---|
| id | BIGINT, auto-increment | Primary key | (internal) |
| expense_id | VARCHAR(20) | Unique, generated (EXP-0001), not fillable, never reused | Expense ID |
| expense_date | DATE | Required, indexed | Expense Date |
| description | VARCHAR(255) | Required | Description |
| category | VARCHAR(50) | Required, indexed, ExpenseCategory enum | Category |
| amount | DECIMAL(10,2), unsigned | Required, greater than 0 | Amount |
| payment_status | VARCHAR(20) | Default 'unpaid', indexed, reuses PaymentStatus | Payment Status |
| payment_date | DATE | Optional | Payment Date |
| recorded_by | FK to users | Required, restrict delete, set automatically, not fillable | Recorded By |
| deleted_at | TIMESTAMP | Optional, set when an unpaid expense is deleted (soft delete) | (system) |
| deleted_by | FK to users | Optional, restrict delete, set automatically | (system) |
| created_at, updated_at | TIMESTAMP | Automatic | |

## Categories

Laundry, Utilities, Supplies, Rent, Repairs & Maintenance, Marketing, Transportation, Other

## Integrity rules (model and form validation)

1. Paid requires a payment date. Unpaid has no payment date (the model clears it).
2. The expense date and payment date cannot be in the future, and the payment date cannot be before the expense date.
3. Amount is greater than 0, has at most two decimals, and fits DECIMAL(10,2). Money is calculated in whole centavos.
4. recorded_by comes from the signed-in user. A user who recorded or deleted expenses cannot be deleted.
5. Paid expenses are never deleted. Mistakes in them are corrected by editing.
6. Unpaid expenses can be deleted, by the Administrator only. The record is kept hidden (soft delete) with who deleted it and when, and its Expense ID is never reused.
7. A paid expense cannot be set back to Unpaid, so rule 5 cannot be sidestepped.

## Access

- Administrator: add, view all, edit, delete unpaid.
- Front Desk: add, and view the expenses they recorded. No editing, no deleting.
- All checks are repeated on the server in each component's boot() and in each action.

## Notes for other modules

- Salary payments are recorded in the Salary module, not here. There is no "Salaries" category, so they are never counted twice.
- Both dates are kept so Reports can total expenses by when they were incurred or when they were paid.
- Deleted expenses are excluded from every list and total automatically.

## How Reports should read expenses (verified in Task 7)

- Spending by when it happened: `Expense::spentBetween($from, $to)` uses `expense_date`, inclusive at both ends.
- Spending by when it was paid: `Expense::paidBetween($from, $to)` uses `payment_date` and only counts paid expenses.
- Totals: `Expense::sumCents($query)` adds up any expense query in whole centavos. Convert with `/ 100` only when showing.
- Deleted expenses are excluded from every query automatically, and paid or unpaid is `->paid()` or `->unpaid()`.
- `visibleTo($user)` is only for Front Desk screens. Reports are Administrator-only and read all expenses.
- Run `php artisan expenses:verify` before relying on the numbers.