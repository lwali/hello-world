<?php

namespace Tests\Support;

use Database\Seeders\DatabaseSeeder as Demo;

/**
 * The Phase 1 tests write through the screens, and the screens commit. This
 * puts the demo churches back as the seeder left them, as the platform
 * operator (the owner connection, with no user set).
 */
trait Phase1Data
{
    public const GRACE = '00000000-0000-4000-8000-000000000e01';

    public const BARAKA = '00000000-0000-4000-8000-000000000e02';

    public const NEEMA = '00000000-0000-4000-8000-000000000e03';

    protected function tearDown(): void
    {
        $this->owner()->unprepared("
            delete from notification_contacts;
            delete from group_memberships;
            delete from groups;
            delete from group_types where name like 'P1 %';
            delete from group_roles where name like 'P1 %';
            delete from household_members;
            update households set head_person_id = null;
            delete from households;
            delete from marriages;
            delete from parent_child;
            delete from membership_events;
            delete from people where id not in ('".self::GRACE."', '".self::BARAKA."', '".self::NEEMA."');
            update people set membership_status = case id when '".self::BARAKA."' then 'non_member' else 'member' end::membership_status_type,
                              is_archived = false, date_of_death = null, marital_status = null, notes = null, last_name = case id when '".self::NEEMA."' then 'Kileo' else 'Mushi' end;
            delete from money_account_users;
            delete from money_accounts where name like 'P1 %';
            update money_accounts set custodian_user_id = null where custodian_user_id in (select id from users where username like 'p1-%');
            delete from church_user_roles where user_id in (select id from users where username like 'p1-%');
            delete from church_users where user_id in (select id from users where username like 'p1-%');
            delete from users where username like 'p1-%';
            delete from roles where name like 'P1 %';
            delete from church_sms_sender_ids where church_id in ('".Demo::CHURCH_A."', '".Demo::CHURCH_B."');
            delete from church_settings where key in ('receipt.footer', 'sms.low_credit_threshold');
            update church_settings set value = '\"teller_close\"' where key = 'notifications.send_mode';
            update church_users set is_active = true, end_date = null;
        ");

        parent::tearDown();
    }
}
