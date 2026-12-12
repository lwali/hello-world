<?php

namespace App\Member;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The member app's side of a request.
 *
 * Everything a member sees or does goes through the "member" connection (the
 * database role member_app), which reads only the v_my_* views and runs only
 * the member functions. This opens that connection's transaction for the
 * request and tells the database who is signed in and in which church; the
 * SetDatabaseContext middleware commits it, or rolls it back on an error.
 *
 * The password check and the session are the sign-in service's (App\Auth),
 * shared with the staff app, as part 9 of the database describes.
 */
class MemberSession
{
    /** The session key of the church the member is looking at. */
    public const CHURCH = 'member_church_id';

    /**
     * Open the request's work as the signed-in member and return the frame
     * (member_frame(), part 38), or null when the login has no member access
     * in a church yet, or has several and has not chosen.
     */
    public function open(): ?object
    {
        $user = Auth::id();

        if ($user === null) {
            return null;
        }

        $db = DB::connection('member');

        // Already inside a transaction: a test set the church and member itself.
        if ($db->transactionLevel() === 0) {
            $db->beginTransaction();
            $this->tell(null, $user);

            // The church in the session is only a request: the database says
            // where this login is a member.
            $mine = array_column($db->select('select church_id from member_churches()'), 'church_id');
            $church = session(self::CHURCH);

            if (! in_array($church, $mine, true)) {
                $church = count($mine) === 1 ? $mine[0] : null;
                $church === null ? session()->forget(self::CHURCH) : session()->put(self::CHURCH, $church);
            }

            $this->tell($church, $user);
        }

        return $db->selectOne('select * from member_frame()');
    }

    /** @return list<object{church_id: string, church_name: string, person_name: string}> */
    public function churches(): array
    {
        $this->open();

        return DB::connection('member')->select('select church_id, church_name, person_name from member_churches()');
    }

    /** Does this login have member access anywhere? Asked before the member's own request is open. */
    public function isMember(string $userId): bool
    {
        $db = DB::connection('member');

        return $db->transaction(function () use ($db, $userId) {
            $db->select("select set_config('app.current_church_id', '', true), set_config('app.current_user_id', ?, true)", [$userId]);

            return $db->scalar('select count(*) from member_churches()') > 0;
        });
    }

    /** End the request's work: keep it, or undo it when the request failed. */
    public static function finish(bool $keep): void
    {
        $db = DB::connection('member');

        if ($db->transactionLevel() === 0) {
            return;
        }

        if ($keep) {
            while ($db->transactionLevel() > 0) {
                $db->commit();
            }
        } else {
            $db->rollBack(0);
        }
    }

    private function tell(?string $church, string $user): void
    {
        DB::connection('member')->select(
            "select set_config('app.current_church_id', ?, true),
                    set_config('app.current_user_id', ?, true),
                    set_config('app.client_ip', ?, true)",
            [$church ?? '', $user, (string) request()->ip()]
        );
    }
}
