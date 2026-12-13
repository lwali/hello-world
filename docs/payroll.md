# Payroll

Payroll is under **Payroll** in the menu (`/payroll`). It is for the workers a local church pays itself (a guard, a cleaner, a secretary, a Bible worker) and helpers who get an allowance. Pastors are paid by the conference and are not on a church's payroll. The database side is part 46 (`database/sql/046_payroll.sql`), described in `database/sql/README.md`.

## How it works

- **Who.** The Treasurer and the Assistant Treasurer keep the workers and prepare the month's pay (`payroll.manage`). The Treasurer and the Pastor / Elder approve it (`payroll.approve`), never the person who prepared or sent it. Those roles and the Auditor read it (`payroll.view`). Pay is private: the Administrator, the Clerk and tellers see no worker and no pay, on the screens or in the database. Any of the three permissions can be ticked for another role under Users and roles.
- **Workers and pay items** (`/payroll/workers`). A worker has a month's pay (or a helper's allowance), the church fund and department that pay, how they are paid, and the items they get every month. A pay item is an allowance (added to the pay), a deduction (taken from it) or something the church pays on top (its own share to a pension fund). Each is a fixed amount, a percentage of the basic pay or a percentage of the gross pay. A deduction or contribution says who it is paid to (a payee, added under Payees and expense categories), or that the church keeps it (an advance repaid). A new church gets a starting list: transport, housing and other allowance, PAYE, the pension fund's two shares at 10%, and advance repaid.
- **Statutory payments are optional.** A worker gets only the items ticked for them. A worker with none ticked is paid their pay in full, and a pay run with no deductions makes one expense request, for the workers' pay, and nothing for a tax office or a pension fund.
- **PAYE is typed.** Ghala does not work out income tax from the tax bands. PAYE is a deduction whose amount the Treasurer writes for each worker, on the worker or in the month's pay run.
- **The month's pay run.** One a month. "Prepare the pay run" works out a line for every worker at work in that month. While it is a draft, a worker's amounts for that month can be changed, a worker added or left out, or the whole run worked out again. It is then sent for approval. The approver approves it or sends it back with a reason.
- **Paying.** Approving the run makes expense requests that are already approved: one for the workers' net pay, and one for each payee the run owes (what was taken from pay for a tax office or a pension fund, and what the church adds). They are paid under Payment vouchers like any other request: prepared by one person, approved by another, paid from a money account, and refused if the fund would go below zero. One voucher can pay all the workers, or one voucher each. Pay is an expense of the fund on the day it is paid.
- **Cancelling.** A draft or a sent run can be cancelled. An approved run can be cancelled by an approver, with a reason, as long as no voucher has paid or is waiting to pay it; its requests are cancelled with it.
- **Papers.** The pay sheet (with a signature column) as Excel and PDF, each worker's payslip as PDF, and the Payroll summary of a period: month by month, worker by worker, and what each pay item came to.

## What is not built (to consider for a future version)

- PAYE worked out from the tax bands, and other statutory amounts kept up to date by the platform.
- More than one pay run in a month (a bonus, camp meeting allowances as a run of their own).
- Pay for part of a month worked out from the days worked.
- Payslips sent to the worker by SMS, WhatsApp, email or in the member app; all payslips of a run in one file.
- Leave, overtime and loans to workers with their repayments tracked.
- The monthly returns the tax office and the pension funds ask for, in their own layouts.
- A bank file to pay all the workers in one upload.
