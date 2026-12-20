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

## Built in Task 3: the overview cards

- Four cards, in this order: Service income today (Administrator), Transactions today, Services in progress, Paid expenses today (Administrator). Front Desk gets only Transactions today and Services in progress, and the money figures are not rendered or even queried for them.
- These replace the earlier placeholder cards Appointments today and Ready for payment, which are not built. They can be added later (Appointments would need an index on service_transactions.scheduled_at).
- Service income today = net amount of paid transactions with paid_at today, the same figure as the Income report (a paid transaction holds only completed services, and cancelled ones are already excluded). Transactions today = transacted_at today, paid or not. Services in progress = service_status in_progress right now, with how many are past their expected time. Paid expenses today = paid expenses whose payment_date is today.
- All figures come from `App\Support\DashboardStats`, which reuses IncomeReport and ExpenseReport. "Today" is worked out afresh on every render in the app timezone, so the cards roll over at midnight. The page refreshes itself every 60 seconds (wire:poll.60s).
- No new tables or indexes were needed.

## Built in Task 4: service activity

- Three counts: Pending (pending services in unpaid transactions, the Session Timer's own list; the hint says how many still need an employee), In progress (same figure as the overview card, with how many are past their expected time) and Completed today (completed services whose ended_at is today, whether or not their transaction is paid). Cancelled services are in none of them.
- A "Currently ongoing" list shows up to 8 services soonest to finish first (the Session Timer's order): service, employee, customer (with a link to the transaction), start time, saved duration and the Session Timer's own live countdown (`x-session-countdown`), so there is no second timer. More than 8 shows a link to the Session Timer.
- Both roles see all of it, because none of it contains money.
- The figures come from `DashboardStats::activity()`. The services in progress are loaded once and shared with the overview cards, and only the listed services are loaded in full.
- Added an index on transaction_details (service_status, ended_at), in a migration that checks whether it already exists.

## Built in Task 5: recent transactions

- A table of the latest 10 transactions, newest first by transacted_at then id (the Transactions list order). Columns: Transaction ID (a link), customer, date recorded, number of customers, net amount, payment status badge, and an Open button to the existing transaction page. An empty database shows a message and a New transaction button.
- Unpaid rows carry the Transactions list's note (No services yet, N services not finished, All services cancelled, Ready for payment). Paid rows carry none.
- Both roles see this table including net amounts: Front Desk already sees these amounts on the Transactions list. Totals (income, expenses, the financial overview) stay Administrator only.
- `DashboardStats::recentTransactions()` loads only the columns the table needs plus the counts for the note, in one query. No new index was needed.

## Built in Task 6: financial overview

- The Financial overview (Administrator only, not rendered and not queried for Front Desk) shows Service income, Paid expenses, Paid salaries and the Cash balance for one period: today by default, or the month so far (two buttons, kept in the page address as ?finance=month). The header says which period it covers.
- The balance is income - paid expenses - paid salaries and can be negative, shown with a minus sign and "Shortfall: more paid out than received in this period." It is labelled "Cash balance" and a permanent note says it is money actually received and paid out, not the spa's accounting net profit. It is never called profit.
- The figures come from `App\Support\FinancialSummary`, the same plain calculation class the Reports Financial Summary uses. The Dashboard does not use the Reports interface, and a test proves the two always agree. Income counts paid transactions by paid_at, expenses by payment_date, salaries by payment_date. Commission is part of salary and is never deducted again.
- Unpaid expenses (spent in the period) and unpaid salary records (pay period in the period) are listed for information and are never in the balance. Nothing is counted twice, because each row has a single payment date.
- A link opens the Reports Financial Summary on the matching period.
- This replaces the earlier idea of showing only this month. The day is the default and the month is one click away.