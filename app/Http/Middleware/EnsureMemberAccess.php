<?php

namespace App\Http\Middleware;

use App\Member\MemberSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The member app's screens need a church where the login is a member. A login
 * with one goes straight in; one with several chooses; one with none yet (a
 * sign-up the office still has to look at) is told to wait.
 */
class EnsureMemberAccess
{
    public function __construct(private MemberSession $member) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->member->open() !== null) {
            return $next($request);
        }

        return redirect()->route(count($this->member->churches()) > 1 ? 'member.church' : 'member.waiting');
    }
}
