<?php

/*
| The staff menu. An entry is shown only when the database says the user holds
| its permission in the current church (has_permission; "a|b" means either
| of two). "route" is missing
| until the screen is built; the entry then shows the phase it arrives in.
| "active" names the routes on which the entry is shown as the current one.
| "platform" entries are for platform admins only, "conference" entries for
| the users of a conference (part 43), with or without a church.
| "group" is the heading the entry sits under; entries of one group are kept
| together here, and a heading shows only when the user sees an entry of it.
*/
return [
    ['label' => 'Home', 'route' => 'home'],

    ['group' => 'Members', 'label' => 'People', 'permission' => 'members.view', 'route' => 'people.index', 'active' => ['people.index', 'people.create', 'people.import', 'people.show', 'people.edit', 'people.statement']],
    ['group' => 'Members', 'label' => 'Households', 'permission' => 'members.view', 'route' => 'households.index', 'active' => 'households.*'],
    ['group' => 'Members', 'label' => 'Groups', 'permission' => 'members.view', 'route' => 'groups.index', 'active' => 'groups.*'],
    ['group' => 'Members', 'label' => 'Membership transfers', 'permission' => 'members.view|members.manage', 'route' => 'member-transfers'],

    ['group' => 'Collections', 'label' => 'Issue a receipt', 'permission' => 'receipts.create', 'route' => 'receipts.create'],
    ['group' => 'Collections', 'label' => 'Quick receipt', 'permission' => 'receipts.create', 'route' => 'receipts.quick'],
    ['group' => 'Collections', 'label' => 'Receipts', 'permission' => 'receipts.view', 'route' => 'receipts.index', 'active' => ['receipts.index', 'receipts.show']],
    ['group' => 'Collections', 'label' => 'Gifts sent by members', 'permission' => 'receipts.create', 'route' => 'member-gifts'],
    ['group' => 'Collections', 'label' => 'Collection batches', 'permission' => 'receipts.create|batches.close', 'route' => 'batches.index'],
    ['group' => 'Collections', 'label' => 'Teller Sabbath close', 'permission' => 'receipts.create|tellers.supervise', 'route' => 'teller-day'],
    ['group' => 'Collections', 'label' => 'My daily collection', 'permission' => 'receipts.create', 'route' => 'my-collection'],
    ['group' => 'Collections', 'label' => 'Tellers and approvals', 'permission' => 'tellers.supervise|teller_closes.approve|transfers.approve|receipts.void.approve', 'route' => 'approvals'],
    ['group' => 'Collections', 'label' => 'Sabbath close', 'permission' => 'sabbath.close', 'route' => 'sabbaths'],
    ['group' => 'Collections', 'label' => 'Pledges', 'permission' => 'pledges.manage|receipts.create', 'route' => 'pledges'],

    ['group' => 'Payments', 'label' => 'Expense requests', 'permission' => 'expenses.request|expenses.approve', 'route' => 'expenses.index'],
    ['group' => 'Payments', 'label' => 'Payment vouchers', 'permission' => 'payments.create|payments.approve|remittances.manage', 'route' => 'payments.index', 'active' => 'payments.*'],
    ['group' => 'Payments', 'label' => 'Payer floats', 'permission' => 'transfers.create|transfers.approve|payments.create|payments.approve', 'route' => 'floats'],
    ['group' => 'Payments', 'label' => 'Remittance', 'permission' => 'remittances.manage|payments.approve', 'route' => 'remittance'],
    ['group' => 'Payments', 'label' => 'Payroll', 'permission' => 'payroll.view|payroll.manage|payroll.approve', 'route' => 'payroll.index', 'active' => 'payroll.*'],
    ['group' => 'Payments', 'label' => 'Payees and expense categories', 'permission' => 'payments.create|remittances.manage|settings.manage|ledger.post', 'route' => 'payees'],

    ['group' => 'Bank and funds', 'label' => 'Transfers and banking', 'permission' => 'transfers.create|transfers.approve', 'route' => 'transfers'],
    ['group' => 'Bank and funds', 'label' => 'Account statements', 'permission' => 'ledger.view|transfers.create|transfers.approve|receipts.create', 'route' => 'statements'],
    ['group' => 'Bank and funds', 'label' => 'Reconciliation', 'permission' => 'bank.reconcile', 'route' => 'reconciliation'],
    ['group' => 'Bank and funds', 'label' => 'Fund balances', 'permission' => 'ledger.view', 'route' => 'funds'],
    ['group' => 'Bank and funds', 'label' => 'Moves between funds', 'permission' => 'funds.transfer.request|funds.transfer.approve', 'route' => 'fund-moves'],

    ['group' => 'Books and budgets', 'label' => 'Budgets', 'permission' => 'budgets.manage|budgets.approve|budgets.view', 'route' => 'budgets.index', 'active' => 'budgets.*'],
    ['group' => 'Books and budgets', 'label' => 'Fixed assets', 'permission' => 'assets.view|assets.manage', 'route' => 'assets.index', 'active' => 'assets.*'],
    ['group' => 'Books and budgets', 'label' => 'Month close', 'permission' => 'ledger.close_period', 'route' => 'month-close'],
    ['group' => 'Books and budgets', 'label' => 'Opening balances', 'permission' => 'opening_balances.enter|opening_balances.sign_off', 'route' => 'opening-balances'],

    ['group' => 'Reports', 'label' => 'Treasurer report', 'permission' => 'ledger.view', 'route' => 'reports.treasurer'],
    ['group' => 'Reports', 'label' => 'Current balances', 'permission' => 'ledger.view', 'route' => 'reports.balances'],
    ['group' => 'Reports', 'label' => 'Reports', 'permission' => 'ledger.view|receipts.print|receipts.create', 'route' => 'reports.index', 'active' => ['reports.index', 'reports.show', 'reports.receipts']],
    ['group' => 'Reports', 'label' => 'Campaign reports', 'permission' => 'ledger.view|pledges.manage', 'route' => 'campaigns.index', 'active' => 'campaigns.*'],
    ['group' => 'Reports', 'label' => 'Conference reports', 'conference' => true, 'route' => 'conference.index', 'active' => 'conference.*'],
    ['group' => 'Reports', 'label' => 'Audit log', 'permission' => 'audit.view', 'route' => 'audit'],

    ['group' => 'Member app and messages', 'label' => 'Chat with members', 'permission' => 'members.chat', 'route' => 'member-chat'],
    ['group' => 'Member app and messages', 'label' => 'Member app sign-ups', 'permission' => 'members.portal', 'route' => 'member-signups'],
    ['group' => 'Member app and messages', 'label' => 'Receipt messages', 'permission' => 'receipts.view', 'route' => 'receipt-messages'],
    ['group' => 'Member app and messages', 'label' => 'Receipt SMS for many people', 'permission' => 'members.manage|notifications.manage', 'route' => 'people.receipt-sms'],
    ['group' => 'Member app and messages', 'label' => 'SMS to many people', 'permission' => 'sms.bulk', 'route' => 'bulk-sms'],
    ['group' => 'Member app and messages', 'label' => 'Message wording', 'permission' => 'notifications.templates', 'route' => 'settings.messages'],

    ['group' => 'Setup', 'label' => 'Ready to start', 'permission' => 'settings.manage|users.manage|opening_balances.enter|opening_balances.sign_off', 'route' => 'go-live'],
    ['group' => 'Setup', 'label' => 'Church settings', 'permission' => 'settings.manage', 'route' => 'settings.church'],
    ['group' => 'Setup', 'label' => 'Users and roles', 'permission' => 'users.manage', 'route' => 'users.index', 'active' => ['users.*', 'roles.*']],
    ['group' => 'Setup', 'label' => 'Money accounts', 'permission' => 'settings.manage', 'route' => 'money-accounts.index'],
    ['group' => 'Setup', 'label' => 'Giving setup', 'permission' => 'giving.setup|giving.view', 'route' => 'giving-setup'],
    ['group' => 'Setup', 'label' => 'Chart of accounts', 'permission' => 'accounts.manage|accounts.view', 'route' => 'ledger-accounts'],
    ['group' => 'Setup', 'label' => 'Subscription and invoices', 'permission' => 'billing.view', 'route' => 'billing'],

    ['group' => 'Platform', 'label' => 'Churches and subscriptions', 'platform' => true, 'route' => 'platform.churches', 'active' => 'platform.churches*'],
    ['group' => 'Platform', 'label' => 'Conferences and their users', 'platform' => true, 'route' => 'platform.conferences'],
    ['group' => 'Platform', 'label' => 'Service packages', 'platform' => true, 'route' => 'platform.packages'],
    ['group' => 'Platform', 'label' => 'Invoices to churches', 'platform' => true, 'route' => 'platform.invoices', 'active' => 'platform.invoices*'],
    ['group' => 'Platform', 'label' => 'WhatsApp wordings', 'platform' => true, 'route' => 'platform.whatsapp'],
    ['group' => 'Platform', 'label' => 'Server check', 'platform' => true, 'route' => 'platform.server'],
];
