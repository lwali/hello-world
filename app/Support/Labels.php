<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/** The words the screens use for the database's fixed lists. */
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

    public const WEEKDAY = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Sabbath'];

    public const SUBSCRIPTION_STATUS = [
        'trial' => 'Trial', 'active' => 'Active', 'past_due' => 'Payment overdue', 'suspended' => 'Suspended',
        'cancelled' => 'Cancelled', 'expired' => 'Expired', 'lapsed' => 'Ended', 'scheduled' => 'Not started yet',
    ];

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

    /** One word per idea (the glossary in the database README). */
    public const RECEIPT_STATUS = [
        'draft' => 'Draft', 'issued' => 'Issued', 'void_requested' => 'Waiting for approval', 'voided' => 'Voided',
    ];

    public const BATCH_STATUS = ['open' => 'Open', 'counted' => 'Counted', 'posted' => 'Counted', 'deposited' => 'Banked'];

    public const TRANSFER_STATUS = [
        'pending_approval' => 'Waiting for approval', 'posted' => 'Done', 'rejected' => 'Refused',
        'cancelled' => 'Withdrawn', 'reversed' => 'Voided',
    ];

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

    public const MESSAGE_STATUS = [
        'held' => 'Held until the day is closed', 'queued' => 'Waiting to be sent', 'sending' => 'Being sent', 'sent' => 'Sent',
        'delivered' => 'Delivered', 'failed' => 'Failed', 'cancelled' => 'Cancelled',
    ];

    public const CHANNEL = ['sms' => 'SMS', 'email' => 'Email', 'whatsapp' => 'WhatsApp'];

    public const PLEDGE_FREQUENCY = [
        'once' => 'Once', 'weekly' => 'Weekly', 'monthly' => 'Monthly', 'quarterly' => 'Quarterly', 'yearly' => 'Yearly',
    ];

    public const PLEDGE_STATUS = ['active' => 'Active', 'fulfilled' => 'Fulfilled', 'cancelled' => 'Withdrawn'];

    public const MESSAGE_EVENT = ['receipt_issued' => 'A receipt is issued', 'receipt_voided' => 'A receipt is voided after its message went out'];

    public const MESSAGE_AUDIENCE = ['giver' => 'The giver', 'contact' => 'A parent, guardian or other contact'];

    /** What one line of money_account_statement() is, in the screen's words. */
    public static function statementWhat(object $line): string
    {
        if ($line->transfer_kind !== null) {
            return self::TRANSFER_KIND[$line->transfer_kind].($line->what === 'reversal' ? ' reversed' : '');
        }

        return self::STATEMENT_SOURCE[$line->what] ?? ucfirst(str_replace('_', ' ', $line->what));
    }

    public static function money(mixed $amount): string
    {
        return number_format((float) $amount, 2);
    }

    /** Who gave, for a receipt row that carries the person's names. */
    public static function giver(object $receipt): string
    {
        return match ($receipt->payer_type) {
            'person' => self::name($receipt).(($receipt->member_number ?? null) ? " ({$receipt->member_number})" : ''),
            'anonymous' => $receipt->payer_name ?: 'No name (loose offering)',
            default => (string) ($receipt->payer_name ?: ucfirst($receipt->payer_type)),
        };
    }

    /** A moment, shown in the church's own time zone. */
    public static function time(?string $moment, string $timezone, string $format = 'j M Y H:i'): string
    {
        return $moment ? Carbon::parse($moment)->timezone($timezone)->format($format) : '';
    }

    public static function date(?string $date): string
    {
        return $date ? date('D j M Y', strtotime($date)) : '';
    }

    public static function name(object $person): string
    {
        return trim(implode(' ', array_filter([
            $person->first_name ?? null, $person->middle_name ?? null, $person->last_name ?? null,
        ], fn ($part) => trim((string) $part) !== '')));
    }
}
