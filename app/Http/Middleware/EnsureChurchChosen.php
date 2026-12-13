<?php

namespace App\Http\Middleware;

use App\Conference\Conferences;
use App\Member\MemberSession;
use App\Tenancy\ChurchContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Staff screens need a church. A user with one church goes straight in; a user
 * with several chooses; a user who must change their password does that first.
 */
class EnsureChurchChosen
{
    public function __construct(private ChurchContext $context, private MemberSession $member, private Conferences $conferences) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user->must_change_password) {
            return redirect()->route('password.change');
        }

        if ($request->session()->has('church_id')) {
            return $next($request);
        }

        $churches = $this->context->churchesFor($user->id);

        if (count($churches) === 1) {
            $request->session()->put('church_id', array_key_first($churches));

            return redirect($request->fullUrl());   // start again with the church set on the database
        }

        if (count($churches) > 1) {
            return redirect()->route('church.choose');
        }

        // No church: a platform admin still gets the frame, and so does a
        // conference user, who reads across churches and works in none.
        if ($user->is_platform_admin || $this->conferences->any()) {
            return $next($request);
        }

        // A login that is only a member belongs in the member app; anyone else is told.
        return redirect()->route($this->member->isMember($user->id) ? 'member.home' : 'church.choose');
    }
}
