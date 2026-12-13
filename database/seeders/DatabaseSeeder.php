<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * A small demo: two test churches and one user per role, for developers and
 * for the automated tests. It is not Mikocheni's test data (that is Phase 1)
 * and it never runs on a live system.
 *
 * Runs through the owner connection, as the platform operator does when a
 * church is first brought on. Everyone's password is DEMO_PASSWORD.
 */
class DatabaseSeeder extends Seeder
{
    public const DEMO_PASSWORD = 'ghala-demo-2026';

    public const CONFERENCE = '00000000-0000-4000-8000-0000000000c1';

    public const CHURCH_A = '00000000-0000-4000-8000-00000000aaaa';

    public const CHURCH_B = '00000000-0000-4000-8000-00000000bbbb';

    /** username => [id, full name, role in church A, role in church B] */
    public const USERS = [
        'admin' => ['00000000-0000-4000-8000-0000000000a1', 'Amina Administrator', 'Administrator', null],
        'treasurer' => ['00000000-0000-4000-8000-0000000000a2', 'Tumaini Treasurer', 'Treasurer', null],
        'assistant' => ['00000000-0000-4000-8000-0000000000a3', 'Asha Assistant', 'Assistant Treasurer', null],
        'teller1' => ['00000000-0000-4000-8000-0000000000a4', 'Tatu Teller', 'Receiver / Teller', null],
        'teller2' => ['00000000-0000-4000-8000-0000000000a5', 'Thomas Teller', 'Receiver / Teller', null],
        'clerk' => ['00000000-0000-4000-8000-0000000000a6', 'Kelvin Clerk', 'Clerk', null],
        'pastor' => ['00000000-0000-4000-8000-0000000000a7', 'Paulo Pastor', 'Pastor / Elder', 'Pastor / Elder'],
        'admin-b' => ['00000000-0000-4000-8000-0000000000a8', 'Bahati Administrator', null, 'Administrator'],
        'platform' => ['00000000-0000-4000-8000-0000000000a9', 'Platform Operator', null, null],
        'nochurch' => ['00000000-0000-4000-8000-0000000000aa', 'Nuru Nochurch', null, null],
        // reads the Demo Conference's reports across both churches (part 43); a user of no church
        'conference' => ['00000000-0000-4000-8000-0000000000ab', 'Consolata Conference', null, null],
    ];

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('The demo data is never loaded on a live system.');
        }

        $db = DB::connection(config('database.owner_connection'));

        $db->transaction(function () use ($db) {
            $db->insert("insert into organizations (id, level, name, short_name) values (?, 'conference', 'Demo Conference', 'DEMO') on conflict do nothing", [self::CONFERENCE]);

            $db->insert(
                "insert into churches (id, name, code, conference_id, country_code, currency_code, timezone, default_language) values
                    (?, 'Mikocheni SDA (demo)', 'mikocheni-demo', ?, 'TZ', 'TZS', 'Africa/Dar_es_Salaam', 'sw'),
                    (?, 'Second Church (demo)', 'second-demo',    ?, 'TZ', 'TZS', 'Africa/Dar_es_Salaam', 'en')
                 on conflict do nothing",
                [self::CHURCH_A, self::CONFERENCE, self::CHURCH_B, self::CONFERENCE]
            );

            $hash = Hash::make(self::DEMO_PASSWORD);

            foreach (self::USERS as $username => [$id, $name]) {
                $db->insert(
                    'insert into users (id, username, email, full_name, password_hash, must_change_password, is_platform_admin)
                     values (?, ?, ?, ?, ?, false, ?) on conflict do nothing',
                    [$id, $username, "{$username}@example.org", $name, $hash, $username === 'platform' ? 'true' : 'false']
                );
            }

            // The database's own onboarding: roles, chart of accounts, first fiscal
            // year, a safe and a cash drawer, and the first Administrator. The
            // Administrator records no money (part 26), so each demo church's
            // first drawer is put in a teller's or the other user's name below.
            $db->select('select onboard_church(?, ?)', [self::CHURCH_A, self::USERS['admin'][0]]);
            $db->select('select onboard_church(?, ?)', [self::CHURCH_B, self::USERS['admin-b'][0]]);

            foreach (self::USERS as [$id, , $roleA, $roleB]) {
                foreach ([self::CHURCH_A => $roleA, self::CHURCH_B => $roleB] as $church => $role) {
                    if ($role === null) {
                        continue;
                    }
                    $db->insert('insert into church_users (church_id, user_id) values (?, ?) on conflict do nothing', [$church, $id]);
                    $db->insert(
                        'insert into church_user_roles (church_id, user_id, role_id)
                         select church_id, ?, id from roles where church_id = ? and name = ? on conflict do nothing',
                        [$id, $church, $role]
                    );
                }
            }

            // as the platform admin would under Conferences and their users
            $db->insert('insert into organization_users (organization_id, user_id) values (?, ?) on conflict do nothing', [self::CONFERENCE, self::USERS['conference'][0]]);

            // as the Administrator would under Money accounts: a teller for the first drawer
            $db->update("update money_accounts set custodian_user_id = ? where church_id = ? and name = 'Cash drawer 1'", [self::USERS['teller1'][0], self::CHURCH_A]);
            $db->update("update money_accounts set custodian_user_id = ? where church_id = ? and name = 'Cash drawer 1'", [self::USERS['pastor'][0], self::CHURCH_B]);

            $db->insert(
                "insert into people (id, church_id, first_name, last_name, date_of_birth, phone_mobile, email, membership_status) values
                    ('00000000-0000-4000-8000-000000000e01', ?, 'Grace',  'Mushi',  '1985-03-01', '+255712000001', 'grace@example.org', 'member'),
                    ('00000000-0000-4000-8000-000000000e02', ?, 'Baraka', 'Mushi',  '2015-06-10', null, null, 'non_member'),
                    ('00000000-0000-4000-8000-000000000e03', ?, 'Neema',  'Kileo',  '1990-01-01', '+255712000003', null, 'member')
                 on conflict do nothing",
                [self::CHURCH_A, self::CHURCH_A, self::CHURCH_B]
            );
        });
    }
}
