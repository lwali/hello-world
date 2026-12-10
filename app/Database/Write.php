<?php

namespace App\Database;

use App\Exceptions\DatabaseRefusal;
use App\Support\Language;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Writes plain records (people, groups, users of a church ...) where the
 * database allows it. The work runs in a savepoint, so when the database
 * refuses, the request's transaction stays usable and the screen shows why.
 * The database's answer is final; nothing here decides what is allowed.
 */
class Write
{
    /** What to say when a named rule of the schema is broken (English here, Swahili in lang/sw.json). @translated */
    private const RULES = [
        'people_member_number_uq' => 'Another person already has that member number.',
        'people_death_after_birth_ck' => 'The date of death is before the date of birth.',
        'marriages_one_current_a' => 'One of them is already in a marriage that has not ended. End that marriage first.',
        'marriages_one_current_b' => 'One of them is already in a marriage that has not ended. End that marriage first.',
        'marriages_church_id_spouse_a_id_spouse_b_id_marriage_date_key' => 'This marriage is already recorded.',
        'parent_child_pkey' => 'This parent and child are already linked.',
        'household_members_one_primary' => 'This person already has a main household. Take them out of it first.',
        'group_memberships_active_uq' => 'This person already holds that role in the group.',
        'groups_church_id_parent_group_id_name_key' => 'Another group already has that name.',
        'group_types_church_id_name_key' => 'That kind of group already exists.',
        'group_roles_church_id_name_key' => 'That group role already exists.',
        'users_username_key' => 'That username is taken.',
        'users_email_key' => 'Another login already uses that email address.',
        'roles_church_id_name_key' => 'Another role already has that name.',
        'money_accounts_church_id_name_key' => 'Another money account already has that name.',
        'church_sms_sender_ids_sender_id_check' => 'A sender ID is at most 11 letters, digits, spaces, dots or hyphens.',
    ];

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @throws DatabaseRefusal
     */
    public static function run(Closure $work, string $connection = 'staff')
    {
        try {
            return DB::connection($connection)->transaction($work);
        } catch (QueryException $e) {
            throw new DatabaseRefusal(self::explain($e), 0, $e);
        }
    }

    public static function explain(QueryException $e): string
    {
        $message = DatabaseFunction::message($e);
        $state = (string) $e->getCode();

        foreach (self::RULES as $rule => $text) {
            if (str_contains($message, '"'.$rule.'"')) {
                return __($text);
            }
        }

        return match (true) {
            str_contains($message, 'row-level security policy "subscription_') => __('This church has no active platform subscription; it can only read its records.'),
            str_contains($message, 'row-level security') => __('That is not allowed for this church.'),
            str_starts_with($message, 'Family tree cycle') => __('That would make a person their own ancestor.'),
            $state === '23505' => __('That is already recorded.'),
            $state === '23503' && str_contains($message, 'is still referenced') => __('It is in use and cannot be removed.'),
            $state === '23503' => __('It refers to a record that does not exist in this church.'),
            $state === '23502' => __('A required value is missing.'),
            $state === '22P02', $state === '22007', $state === '22008' => __('One of the values is not in the right form (check dates and numbers).'),
            default => Language::refusal($message),
        };
    }
}
