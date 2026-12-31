# Vitality Spa Management System

A web-based management system for **Vitality Spa Butuan**. It records customer transactions, tracks service sessions, and handles expenses, employee salaries and business reports in one place.

## Project description and objectives

Running a spa means tracking customer visits, service times, staff commissions, expenses and salaries. Doing this by hand is slow and easy to get wrong. This system keeps all of it in one place.

Objectives:

- Record every customer transaction accurately.
- Track each service with a live session timer.
- Calculate commissions and salaries automatically.
- Give the owner reports that match the recorded data.
- Give each user only the pages they need (Administrator/Owner and Front Desk).

## Features

| Module | What it does |
|---|---|
| Dashboard | Today's figures, service activity, recent transactions and a cash overview |
| Transactions | Customer visits, services, discounts and payment |
| Session Timer | Live countdown for services in progress |
| Services and Categories | The list of services the spa offers |
| Employees | Staff records |
| Expenses | Paid and unpaid business expenses |
| Salary | Basic pay, 30% commission, allowance, deductions and payment |
| Reports | Income, expense and salary reports, and a financial summary |
| Users | Accounts and roles |

## Technologies and tools

- PHP 8.4 and Laravel 13
- Livewire 4 and Flux UI
- MySQL 8
- Tailwind CSS and Vite
- Pest (automated tests)
- Git and GitHub

## Installation and setup

Requirements: PHP 8.3 or newer, Composer, Node.js 20 or newer, and MySQL 8.

```bash
git clone https://github.com/4cedev/vitality-spa.git
cd vitality-spa
composer install
npm install
cp .env.example .env
php artisan key:generate
```

Create an empty MySQL database named `vitality-spa`, then open the `.env` file and set these lines to match your own MySQL setup:

```
DB_DATABASE=vitality-spa
DB_USERNAME=root
DB_PASSWORD=your_mysql_password
APP_TIMEZONE=Asia/Manila
```

Use your own MySQL username and password. If your MySQL has no password, leave `DB_PASSWORD=` empty.

Then run:

```bash
php artisan migrate
php artisan spa:create-owner
```

`spa:create-owner` asks for a name, email and password for the first Administrator account.

## Optional: load demo data

To see the system with sample entries (transactions, expenses, salaries and more), run this once on an empty database:

```bash
php artisan db:seed --class=DemoDataSeeder
```

This adds sample services, employees, transactions, expenses and salary records, and a Front Desk account:

- Email: `frontdesk@demo.test`
- Password: `Demo@12345`

The demo data only works on an empty database and is blocked in production. Do not use it on real data.

## Running the application

```bash
composer run dev
```

Open http://localhost:8000 and log in. The Administrator can create Front Desk accounts under **Users**.

## How to use it

1. Log in as the Administrator. Add service categories, services and employees.
2. Go to **Transactions → New Transaction**, enter the customer, then add services and assign employees.
3. Press **Start** on a service. Follow it on the **Session Timer**, then press **Complete**.
4. Press **Record payment** on the transaction.
5. Record business costs under **Expenses**.
6. Under **Salary**, prepare and pay an employee's salary after the pay period ends.
7. Open **Dashboard** and **Reports** to see the results.

Front Desk users can use transactions, the session timer, services and expenses. Salary, Reports, Employees and Users are for the Administrator only.

## Tests

```bash
php artisan test
```

Data checks (read only):

```bash
php artisan dashboard:verify
php artisan reports:verify
php artisan salary:verify
php artisan expenses:verify
php artisan timer:verify
```

## Screenshots

[Dashboard](docs/screenshots/Dashboard.png)
[Transactions](docs/screenshots/Transactions.png)
[Session Timer](docs/screenshots/SessionTimer.png)
[Expenses](docs/screenshots/Expenses.png)
[Reports](docs/screenshots/Reports.png)

## Group members and contributions

| Member | Contributions |
|---|---|
| Jan Grace Pepito | Planning, System design, UI Design, Developer, documentation and presentation |

## Documentation

Design notes for each module are in the `docs/` folder.

## License

For academic use.
