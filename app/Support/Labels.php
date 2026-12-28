<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * The words the screens use for the database's fixed lists. They are written
 * here in English; Labels::of() and Labels::all() give them in the user's
 * language, and lang/sw.json holds the Swahili for each.
 *
 * @translated-all  (php artisan language:check reads every list in this class)
 */
class Labels
{
    public const MEMBERSHIP_STATUS = [
        'member' => 'Member',
        'non_member' => 'Not a member (child, visitor, attender)',
        'transferred_out' => 'Transferred out',
        'removed' => 'Removed',
        'deceased' => 'Deceased',
    ];

    public const MEMBERSHIP_STATUS_SHORT = [
        'member' => 'Member',
        'non_member' => 'Not a member',
        'transferred_out' => 'Transferred out',
        'removed' => 'Removed',
        'deceased' => 'Deceased',
    ];

    public const MEMBERSHIP_EVENT = [
        'baptism' => 'Baptism',
        'profession_of_faith' => 'Profession of faith',
        'transfer_in' => 'Transfer in',
        'transfer_out' => 'Transfer out',
        'removal' => 'Removal',
        'reinstatement' => 'Reinstatement',
        'death' => 'Death',
    ];

    public const MEMBER_TRANSFER_STATUS = [
        'requested' => 'Asked for', 'letter_sent' => 'Letter granted', 'accepted' => 'Accepted',
        'rejected' => 'Declined', 'cancelled' => 'Taken back',
    ];

    public const GENDER = ['male' => 'Male', 'female' => 'Female'];

    public const MARITAL_STATUS = [
        'single' => 'Single', 'married' => 'Married', 'widowed' => 'Widowed',
        'divorced' => 'Divorced', 'separated' => 'Separated',
    ];

    public const PARENT_CHILD = [
        'biological' => 'Parent', 'adoptive' => 'Adoptive parent', 'step' => 'Step-parent',
        'foster' => 'Foster parent', 'guardian' => 'Guardian',
    ];

    public const MARRIAGE_END = [
        'death' => 'Death', 'divorce' => 'Divorce', 'annulment' => 'Annulment', 'separation' => 'Separation',
    ];

    public const HOUSEHOLD_ROLE = [
        'head' => 'Head', 'spouse' => 'Spouse', 'child' => 'Child', 'relative' => 'Relative', 'other' => 'Other',
    ];

    public const CONTACT_RELATIONSHIP = [
        'parent' => 'Parent', 'guardian' => 'Guardian', 'spouse' => 'Spouse', 'sponsor' => 'Sponsor', 'other' => 'Other',
    ];

    public const MONEY_ACCOUNT_KIND = [
        'cash_drawer' => 'Cash drawer (teller)', 'safe' => 'Safe', 'petty_cash' => 'Petty cash (payer)',
        'bank' => 'Bank account', 'mobile_money' => 'Mobile money',
    ];

    public const CHURCH_TYPE = ['church' => 'Church', 'company' => 'Company', 'group' => 'Group'];

    public const LANGUAGE = ['sw' => 'Swahili', 'en' => 'English'];

    /** The levels above the churches that the platform admin adds (part 43). */
    public const ORGANIZATION_LEVEL = [
        'conference' => 'Conference', 'field' => 'Field or mission', 'union' => 'Union', 'district' => 'District',
    ];

    public const WEEKDAY = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Sabbath'];

    public const SUBSCRIPTION_STATUS = [
        'trial' => 'Trial', 'active' => 'Active', 'past_due' => 'Payment overdue', 'suspended' => 'Suspended',
        'cancelled' => 'Cancelled', 'expired' => 'Expired', 'lapsed' => 'Ended', 'scheduled' => 'Not started yet',
    ];

    public const INVOICE_STATUS = [
        'issued' => 'Not paid', 'part_paid' => 'Paid in part', 'paid' => 'Paid', 'cancelled' => 'Cancelled',
    ];

    public const PLATFORM_PAYMENT_METHOD = [
        'bank' => 'Bank', 'mobile_money' => 'Mobile money', 'cash' => 'Cash', 'cheque' => 'Cheque',
        'gateway' => 'Paid online', 'other' => 'Another way',
    ];

    public const BILLING_PERIOD = ['month' => 'Monthly', 'quarter' => 'Quarterly', 'year' => 'Yearly', 'one_off' => 'One-off'];

    public const SETUP_ITEM = [
        'roles' => 'Roles',
        'chart_of_accounts' => 'Chart of accounts',
        'funds' => 'Funds',
        'giving_categories' => 'Giving categories',
        'fiscal_year_today' => 'A fiscal year that covers today',
        'cash_drawer_with_custodian' => 'A cash drawer in a teller\'s name',
        'safe' => 'A safe',
        'administrator' => 'An active Administrator',
        'platform_subscription' => 'A current platform subscription',
    ];

    public const PAYMENT_METHOD = [
        'cash' => 'Cash', 'mobile_money' => 'Mobile money', 'bank_transfer' => 'Bank transfer or deposit',
        'cheque' => 'Cheque', 'card' => 'Card', 'other' => 'Other',
    ];

    /**
     * The ways of paying a teller can choose on a new receipt: cash, mobile money or the bank.
     * PAYMENT_METHOD keeps the rest, for receipts already issued and for paying out.
     */
    public const RECEIPT_METHOD = ['cash' => 'Cash', 'mobile_money' => 'Mobile money', 'bank_transfer' => 'Bank'];

    /** One word per idea (the glossary in the database README). */
    public const RECEIPT_STATUS = [
        'draft' => 'Draft', 'issued' => 'Issued', 'void_requested' => 'Waiting for approval', 'voided' => 'Voided',
    ];

    public const BATCH_STATUS = ['open' => 'Open', 'counted' => 'Counted', 'posted' => 'Counted', 'deposited' => 'Banked'];

    public const TRANSFER_STATUS = [
        'pending_approval' => 'Waiting for approval', 'posted' => 'Done', 'rejected' => 'Refused',
        'cancelled' => 'Withdrawn', 'reversed' => 'Voided',
    ];

    /** A teller's Sabbath close (part 61). */
    public const CLOSE_STATUS = ['pending_approval' => 'Waiting for approval', 'approved' => 'Approved', 'rejected' => 'Sent back'];

    public const TRANSFER_KIND = [
        'bank_deposit' => 'Deposit to the bank', 'bank_withdrawal' => 'Withdrawal from the bank',
        'teller_close' => 'Teller hand-over', 'float_issue' => 'Float to a payer', 'float_return' => 'Float returned',
        'internal' => 'Transfer',
    ];

    /** The kinds asked for on the Transfers and banking screen. */
    public const TRANSFER_KIND_ASK = ['bank_deposit' => 'Deposit to the bank', 'bank_withdrawal' => 'Withdrawal from the bank'];

    /** What a line of an account statement is, from the ledger's source. */
    public const STATEMENT_SOURCE = [
        'receipt' => 'Receipt', 'receipt_void' => 'Receipt voided', 'payment' => 'Payment', 'payment_void' => 'Payment voided',
        'transfer' => 'Transfer', 'reversal' => 'Reversal', 'fund_transfer' => 'Move between funds',
        'opening_balance' => 'Opening balance', 'manual' => 'Journal entry', 'year_end' => 'Year end',
    ];

    /** How a line of a loaded bank or mobile money statement came to be matched (v_statement_lines, part 34). */
    public const MATCHED_HOW = [
        'reference' => 'by the same reference', 'close_reference' => 'by a close reference',
        'confirmed' => 'chosen by hand', 'charge' => 'recorded as a charge',
    ];

    /** What the statement is matched to (v_bank_records). */
    public const BANK_RECORD = ['receipt' => 'Receipt', 'transfer' => 'Transfer', 'payment' => 'Payment voucher'];

    /** One word per idea: an expense request and a voucher wait, are approved, are paid. */
    public const REQUEST_STATUS = [
        'draft' => 'Draft', 'submitted' => 'Waiting for approval', 'approved' => 'Approved', 'rejected' => 'Refused',
        'paid' => 'Paid', 'cancelled' => 'Withdrawn',
    ];

    public const PAYMENT_STATUS = [
        'draft' => 'Sent back', 'pending_approval' => 'Waiting for approval', 'approved' => 'Approved, not yet paid',
        'paid' => 'Paid', 'voided' => 'Voided',
    ];

    public const PAYMENT_KIND = [
        'expense' => 'Expense', 'remittance' => 'Remittance', 'advance' => 'Advance', 'refund' => 'Refund', 'other' => 'Other',
    ];

    public const PAYEE_KIND = [
        'supplier' => 'Supplier', 'person' => 'Person', 'organization' => 'Organization', 'employee' => 'Church worker', 'other' => 'Other',
    ];

    public const ACCOUNT_TYPE = [
        'asset' => 'What the church has', 'liability' => 'What the church owes', 'equity' => 'Fund balances', 'income' => 'Income', 'expense' => 'Expenses',
    ];

    public const GIVING_KIND = [
        'tithe' => 'Tithe', 'offering' => 'Offering', 'donation' => 'Donation', 'pledge_payment' => 'Pledge payment', 'other' => 'Other',
    ];

    public const FUND_CLASS = [
        'conference' => 'Held for the conference', 'local_unrestricted' => 'Church budget', 'local_restricted' => 'Set aside for a purpose',
    ];

    /** A step in a document's approval trail. */
    public const TRAIL_ACTION = [
        'submitted' => 'Sent for approval', 'approved' => 'Approved', 'rejected' => 'Refused', 'returned' => 'Sent back',
        'commented' => 'Note', 'paid' => 'Paid', 'voided' => 'Voided', 'cancelled' => 'Withdrawn', 'reversed' => 'Voided',
    ];

    public const MESSAGE_STATUS = [
        'held' => 'Held until the Sabbath close is approved', 'queued' => 'Waiting to be sent', 'sending' => 'Being sent', 'sent' => 'Sent',
        'delivered' => 'Delivered', 'failed' => 'Failed', 'cancelled' => 'Cancelled',
    ];

    /** What became of a receipt message, as the list shows it (v_receipt_messages, part 55). */
    public const RECEIPT_MESSAGE_STATE = [
        'held' => 'Held until the Sabbath close is approved', 'waiting' => 'Waiting to be sent', 'sending' => 'Being sent', 'sent' => 'Sent, no delivery report yet',
        'delivered' => 'Delivered', 'not_delivered' => 'Not delivered', 'failed' => 'Failed', 'cancelled' => 'Cancelled',
    ];

    public const CHANNEL = ['sms' => 'SMS', 'email' => 'Email', 'whatsapp' => 'WhatsApp'];

    /** Why someone stays as they are when receipt SMS is switched on for many (receipt_sms_audience, part 52). */
    public const RECEIPT_SMS_STAYS = [
        'already' => 'who have it on already', 'no_phone' => 'with no mobile phone on record', 'bad_phone' => 'with a number that is not a phone number',
        'opted_out' => 'who asked for no SMS', 'switched_off' => 'for whom it was switched off before',
    ];

    /** Why someone was left out of an SMS to many people (bulk_sms_audience, part 33). */
    public const SMS_LEFT_OUT = [
        'no_phone' => 'with no mobile phone on record', 'bad_phone' => 'with a number that is not a phone number',
        'opted_out' => 'who asked for no SMS', 'no_name' => 'with no name in the list', 'duplicate' => 'with a phone already in the list',
    ];

    public const PLEDGE_FREQUENCY = [
        'once' => 'Once', 'weekly' => 'Weekly', 'monthly' => 'Monthly', 'quarterly' => 'Quarterly', 'yearly' => 'Yearly',
    ];

    /** What the audit log calls a line: a record was added, changed or deleted. */
    public const AUDIT_ACTION = ['INSERT' => 'Added', 'UPDATE' => 'Changed', 'DELETE' => 'Deleted'];

    /** The database's tables in the words of the screens, for the audit log. A table not listed is shown by its own name. */
    public const AUDIT_TABLE = [
        'people' => 'Person', 'households' => 'Household', 'household_members' => 'Household member',
        'groups' => 'Group', 'group_memberships' => 'Group membership', 'membership_events' => 'Membership event',
        'parent_child' => 'Parent and child', 'marriages' => 'Marriage', 'member_logins' => 'Member app login',
        'receipts' => 'Receipt', 'receipt_lines' => 'Receipt line', 'collection_batches' => 'Collection batch',
        'teller_day_closures' => 'Teller Sabbath close', 'sabbath_closures' => 'Sabbath close', 'void_requests' => 'Void request',
        'pledges' => 'Pledge', 'pledge_campaigns' => 'Pledge campaign', 'receipt_print_runs' => 'Receipt print run',
        'money_transfers' => 'Transfer', 'fund_transfers' => 'Move between funds', 'money_accounts' => 'Money account',
        'statement_imports' => 'Statement loaded', 'statement_lines' => 'Statement line', 'statement_layouts' => 'Statement columns',
        'expense_requests' => 'Expense request', 'expense_request_lines' => 'Expense request line', 'expense_categories' => 'Expense category',
        'payments' => 'Payment voucher', 'payment_lines' => 'Payment voucher line', 'payment_line_voids' => 'Voided voucher line', 'payees' => 'Payee',
        'journal_entries' => 'Ledger entry', 'ledger_accounts' => 'Ledger account', 'funds' => 'Fund',
        'fiscal_years' => 'Fiscal year', 'accounting_periods' => 'Month of the books',
        'opening_balances' => 'Opening balances', 'opening_balance_lines' => 'Opening balance line',
        'fixed_assets' => 'Fixed asset', 'asset_categories' => 'Asset category', 'asset_checks' => 'Check of an asset',
        'budgets' => 'Budget', 'budget_lines' => 'Budget line', 'budget_line_periods' => 'Budget line month', 'conference_goals' => 'Conference goal',
        'giving_categories' => 'Giving', 'giving_category_allocations' => 'Split of a giving',
        'church_users' => 'User of the church', 'church_user_roles' => 'Role of a user', 'roles' => 'Role', 'role_permissions' => 'Permission of a role',
        'church_settings' => 'Church setting', 'church_subscriptions' => 'Subscription', 'notification_templates' => 'Message wording',
        'bulk_sms' => 'SMS to many people', 'sms_credit_ledger' => 'SMS credit',
        'whatsapp_templates' => 'WhatsApp wording', 'whatsapp_credit_ledger' => 'WhatsApp units', 'notification_preferences' => 'How receipt messages come', 'notification_contacts' => 'Person told about giving',
    ];

    /** The fixed asset register (part 44). */
    public const ASSET_STATUS = ['in_use' => 'In use', 'in_repair' => 'In repair', 'lost' => 'Lost', 'disposed' => 'Disposed of'];

    public const ASSET_CONDITION = ['good' => 'Good', 'fair' => 'Fair', 'poor' => 'Poor'];

    /** Payroll (part 46): a pay item, how it is worked out, a worker, how a worker is paid, where a pay run stands. */
    public const PAY_ITEM_KIND = ['allowance' => 'Allowance', 'deduction' => 'Deduction', 'employer' => 'Paid by the church on top'];

    public const PAY_ITEM_CALC = ['fixed' => 'A fixed amount', 'percent_basic' => 'A percentage of the basic pay', 'percent_gross' => 'A percentage of the gross pay'];

    public const WORKER_KIND = ['employee' => 'Employed worker', 'allowance' => 'Helper on an allowance'];

    public const WORKER_PAY_METHOD = ['cash' => 'Cash', 'bank_transfer' => 'Bank transfer', 'mobile_money' => 'Mobile money', 'cheque' => 'Cheque'];

    public const PAY_RUN_STATE = [
        'draft' => 'Draft', 'submitted' => 'Waiting for approval', 'approved' => 'Approved, to be paid', 'part_paid' => 'Partly paid',
        'paid' => 'Paid', 'cancelled' => 'Cancelled',
    ];

    public const ASSET_ACQUIRED = ['bought' => 'Bought', 'donated' => 'Donated', 'built' => 'Built by the church', 'other' => 'Other'];

    public const ASSET_DISPOSAL = ['sold' => 'Sold', 'given_away' => 'Given away', 'scrapped' => 'Scrapped'];

    public const BUDGET_STATUS = ['draft' => 'Draft', 'approved' => 'Approved, in force', 'superseded' => 'Replaced by a later version'];

    public const PLEDGE_STATUS = ['active' => 'Active', 'fulfilled' => 'Fulfilled', 'cancelled' => 'Withdrawn'];

    /** A gift a member entered in the member app (member_collections.status), in the member's and the office's words. */
    public const MEMBER_GIFT_STATUS = ['pending' => 'Waiting for a teller', 'verified' => 'Received', 'rejected' => 'Not accepted', 'cancelled' => 'Taken back'];

    public const MEMBER_LOGIN_STATUS = ['active' => 'In use', 'suspended' => 'Suspended', 'revoked' => 'Taken away'];

    public const MEMBER_LOGIN_SOURCE = ['office' => 'Given by the office', 'self_signup' => 'Signed up alone'];

    public const SIGNUP_STATUS = [
        'office_review' => 'Waiting for the office', 'linked' => 'Linked by itself', 'already_linked' => 'Already had access',
        'completed' => 'Linked by the office', 'rejected' => 'Turned down',
    ];

    public const MESSAGE_EVENT = ['receipt_issued' => 'A receipt is issued', 'receipt_voided' => 'A receipt is voided after its message went out'];

    public const MESSAGE_AUDIENCE = ['giver' => 'The giver', 'contact' => 'A parent, guardian or other contact'];

    /**
     * One word of a list above, in the user's language (lang/sw.json holds the
     * Swahili for every word in this file). Null when the list has no such key.
     */
    public static function of(string $list, mixed $key): ?string
    {
        $text = constant(self::class.'::'.$list)[$key ?? ''] ?? null;

        return $text === null ? null : __($text);
    }

    /** A whole list in the user's language, for a select. */
    public static function all(string $list): array
    {
        return array_map(fn ($text) => __($text), constant(self::class.'::'.$list));
    }

    /** What one line of money_account_statement() is, in the screen's words. */
    public static function statementWhat(object $line): string
    {
        if ($line->transfer_kind !== null) {
            $kind = self::of('TRANSFER_KIND', $line->transfer_kind);

            return $line->what === 'reversal' ? __(':what reversed', ['what' => $kind]) : $kind;
        }

        return self::of('STATEMENT_SOURCE', $line->what) ?? ucfirst(str_replace('_', ' ', $line->what));
    }

    /** A name with the church's own name for it, where it has written one: "Tithe / Zaka". */
    public static function local(?string $name, ?string $local): string
    {
        return $local !== null && $local !== '' && $local !== $name ? "{$name} / {$local}" : (string) $name;
    }

    /**
     * What a voucher is for. A remittance the database described itself (part 30 writes
     * "Remittance to the conference, <period>" in English) is named in the user's language;
     * the period is shown beside it. Anything a person wrote is shown as written.
     */
    public static function voucherTitle(object $voucher): string
    {
        return $voucher->kind === 'remittance' && str_starts_with((string) $voucher->description, 'Remittance to the conference, ')
            ? __('Remittance to the conference') : (string) $voucher->description;
    }

    public static function money(mixed $amount): string
    {
        return number_format((float) $amount, 2);
    }

    /** An amount as paper receipts in East Africa write it: 5,800/- in shillings, cents only where there are any. */
    public static function slipMoney(mixed $amount, ?string $currency): string
    {
        $shillings = in_array(trim((string) $currency), ['TZS', 'KES', 'UGX'], true);
        $whole = round((float) $amount, 2) === round((float) $amount);

        return number_format((float) $amount, $shillings && $whole ? 0 : 2).($shillings ? '/-' : ' '.trim((string) $currency));
    }

    /** When a gift was received, for paper: with the time when the receipt was issued the same day, else the day alone. */
    public static function receivedAt(string $receiptDate, ?string $issuedAt, string $timezone): string
    {
        $issued = $issuedAt === null ? null : Carbon::parse($issuedAt)->setTimezone($timezone);

        return $issued?->toDateString() === $receiptDate ? $issued->format('Y-m-d H:i:s') : $receiptDate;
    }

    /** Who gave, for a receipt row that carries the person's names. */
    public static function giver(object $receipt): string
    {
        return match ($receipt->payer_type) {
            'person' => self::name($receipt).(($receipt->member_number ?? null) ? " ({$receipt->member_number})" : ''),
            'anonymous' => $receipt->payer_name ?: __('No name (loose offering)'),
            default => (string) ($receipt->payer_name ?: ucfirst($receipt->payer_type)),
        };
    }

    /** A moment, shown in the church's own time zone. */
    public static function time(?string $moment, string $timezone, string $format = 'j M Y H:i'): string
    {
        return $moment ? Carbon::parse($moment)->timezone($timezone)->translatedFormat($format) : '';
    }

    /** A date with its weekday, in the user's language: "Sat 12 Dec 2026". */
    public static function date(?string $date): string
    {
        return $date ? Carbon::parse($date)->translatedFormat('D j M Y') : '';
    }

    /** A date without its weekday: "12 Dec 2026". */
    public static function day(?string $date, string $format = 'j M Y'): string
    {
        return $date ? Carbon::parse($date)->translatedFormat($format) : '';
    }

    public static function name(object $person): string
    {
        return trim(implode(' ', array_filter([
            $person->first_name ?? null, $person->middle_name ?? null, $person->last_name ?? null,
        ], fn ($part) => trim((string) $part) !== '')));
    }
}
