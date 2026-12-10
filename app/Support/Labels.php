<?php

namespace App\Support;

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

    public static function name(object $person): string
    {
        return trim(implode(' ', array_filter([
            $person->first_name ?? null, $person->middle_name ?? null, $person->last_name ?? null,
        ], fn ($part) => trim((string) $part) !== '')));
    }
}
