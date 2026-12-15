# Dashboard: statistics and design (verified in Task 1)

## What exists
- /dashboard (route name dashboard, auth) shows only a welcome message. No dashboard component or statistics exist yet.
- No new tables are needed. Everything comes from transactions, service lines, expenses and salary records.

## Access
- Administrator and Front Desk can both open the Dashboard.
- Front Desk sees today's activity only. Money totals and the financial overview are Administrator only.

## Business overview (today)
- Transactions today: transacted_at today. Both roles.
- Appointments today: appointment transactions with scheduled_at today. Both roles.
- Ready for payment: unpaid transactions with at least one completed service and none pending or in progress, with their net amount. Both roles.
- Income today: net amount and count of paid transactions with paid_at today (same figure as the Income report). Administrator only.

## Service activity
- Pending: pending services in unpaid transactions (same list as the Session Timer). In progress: services being performed, with how many are past their expected time. Completed today: completed services with ended_at today. Both roles.

## Recent transactions
- The latest 10 transactions in the Transactions list order (transacted_at, then id). Both roles.

## Financial overview (Administrator only)
- This month, cash basis, from App\Support\FinancialSummary: service income, paid expenses, paid salaries and the financial balance. Unpaid expenses and unpaid salaries are shown for information. It links to the Reports page.
- It is not a profit statement, and the screen says so.

## Rules
- Operational figures use today, the financial overview uses this month. Each figure says which period it covers.
- Today runs from the first to the last moment of the day in the app timezone (ReportRange).
- Completed today (by ended_at) and Income today (by paid_at) are different things and are labelled that way.
- Amounts are added up in whole centavos by the database and shown as ₱1,234.50.

## To build
- A DashboardStats support class. Indexes on service_transactions.scheduled_at (Task 3) and transaction_details (service_status, ended_at) (Task 4).

## Built in Task 2: the page and layout

- /dashboard shows `App\Livewire\Dashboard\Index` inside the shared `x-spa.layout`. Sections: welcome line, Business overview, Service activity, Recent transactions and (Administrator only) Financial overview, with placeholders for the figures that arrive in Tasks 3 to 6.
- Front Desk never receives the income card or the financial overview, they are not rendered at all. Recent transactions then use the full width.
- The cards and activity groups are defined in the component constants OVERVIEW and ACTIVITY. `<x-dashboard.section>` is the one new layout piece (title, description and an optional action button).
- The layout is a one-column stack on small screens, two cards across from `sm`, three activity groups across from `md`, and four overview cards (three for Front Desk) with recent transactions beside the financial overview from `xl`.