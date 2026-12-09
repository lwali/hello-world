<?php

namespace Tests\Feature;

use App\Tenancy\ChurchContext;
use Database\Seeders\DatabaseSeeder as Demo;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ConnectionsAndIsolationTest extends TestCase
{
    public function test_each_connection_logs_in_as_its_own_database_role(): void
    {
        foreach (['staff' => 'app_user', 'member' => 'member_app', 'worker' => 'notification_worker'] as $connection => $role) {
            $row = DB::connection($connection)->selectOne(
                "select pg_has_role(current_user, ?, 'MEMBER') as member,
                        (select rolsuper from pg_roles where rolname = current_user) as super,
                        (select count(*) from pg_auth_members m join pg_roles r on r.oid = m.member where r.rolname = current_user) as memberships",
                [$role]
            );

            $this->assertTrue($row->member, "{$connection} is not a member of {$role}");
            $this->assertFalse($row->super, "{$connection} must not be a superuser");
            $this->assertSame(1, $row->memberships, "{$connection} must belong to {$role} only");
        }
    }

    public function test_the_staff_login_cannot_change_the_schema(): void
    {
        $this->expectException(QueryException::class);

        DB::connection('staff')->statement('create table public.sneaky (id int)');
    }

    public function test_without_a_church_the_staff_login_sees_no_church_data(): void
    {
        $this->assertSame(0, DB::connection('staff')->table('people')->count());
        $this->assertSame(0, DB::connection('staff')->table('church_users')->count());
    }

    public function test_inside_a_church_only_that_churchs_rows_are_seen(): void
    {
        $a = $this->asUser('admin', fn () => DB::connection('staff')->table('people')->pluck('church_id')->unique()->values()->all());
        $b = $this->asUser('admin-b', fn () => DB::connection('staff')->table('people')->pluck('church_id')->unique()->values()->all(), Demo::CHURCH_B);

        $this->assertSame([Demo::CHURCH_A], $a);
        $this->assertSame([Demo::CHURCH_B], $b);
    }

    public function test_the_church_and_user_end_with_the_transaction(): void
    {
        $inside = $this->asUser('admin', fn () => DB::connection('staff')->scalar('select current_church_id()'));
        $this->assertSame(Demo::CHURCH_A, $inside);

        // same connection, next piece of work: nothing is left behind
        $this->assertNull(DB::connection('staff')->scalar('select current_church_id()'));
        $this->assertNull(DB::connection('staff')->scalar('select current_app_user_id()'));
        $this->assertSame(0, DB::connection('staff')->table('people')->count());
    }

    public function test_the_church_cannot_be_set_outside_a_transaction(): void
    {
        $this->expectException(\LogicException::class);

        app(ChurchContext::class)->apply('staff', Demo::CHURCH_A, $this->userId('admin'));
    }

    public function test_a_web_request_leaves_nothing_on_the_connection(): void
    {
        $this->signedIn('teller1')->get('/')->assertOk();

        $this->assertSame(0, DB::connection('staff')->transactionLevel());
        $this->assertNull(DB::connection('staff')->scalar('select current_church_id()'));
    }

    public function test_the_message_sender_login_cannot_read_church_records(): void
    {
        $this->expectException(QueryException::class);

        DB::connection('worker')->table('receipts')->count();
    }

    public function test_the_staff_login_cannot_claim_messages(): void
    {
        $this->expectException(QueryException::class);

        DB::connection('staff')->select('select * from claim_notifications(1)');
    }
}
