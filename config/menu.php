<?php

/*
| The staff menu. An entry is shown only when the database says the user holds
| its permission in the current church (has_permission). "route" is null until
| the screen is built; the entry then shows the phase it arrives in.
| "platform" entries are for platform admins only.
*/
return [
    ['label' => 'Home', 'route' => 'home'],

    ['label' => 'People', 'permission' => 'members.view', 'phase' => 1],
    ['label' => 'Receipts', 'permission' => 'receipts.view', 'phase' => 2],
    ['label' => 'Issue a receipt', 'permission' => 'receipts.create', 'phase' => 2],
    ['label' => 'Teller day close', 'permission' => 'batches.close', 'phase' => 2],
    ['label' => 'Supervise tellers', 'permission' => 'tellers.supervise', 'phase' => 2],
    ['label' => 'Sabbath close', 'permission' => 'sabbath.close', 'phase' => 2],
    ['label' => 'Transfers and banking', 'permission' => 'transfers.create', 'phase' => 3],
    ['label' => 'Reconciliation', 'permission' => 'bank.reconcile', 'phase' => 3],
    ['label' => 'Expense requests', 'permission' => 'expenses.request', 'phase' => 4],
    ['label' => 'Payment vouchers', 'permission' => 'payments.create', 'phase' => 4],
    ['label' => 'Remittance', 'permission' => 'remittances.manage', 'phase' => 4],
    ['label' => 'Month close', 'permission' => 'ledger.close_period', 'phase' => 5],
    ['label' => 'Reports', 'permission' => 'ledger.view', 'phase' => 6],
    ['label' => 'Budgets', 'permission' => 'budgets.manage', 'phase' => 6],
    ['label' => 'Users and roles', 'permission' => 'users.manage', 'phase' => 1],
    ['label' => 'Church settings', 'permission' => 'settings.manage', 'phase' => 1],
    ['label' => 'Audit log', 'permission' => 'audit.view', 'phase' => 6],

    ['label' => 'Churches and subscriptions', 'platform' => true, 'phase' => 1],
];
