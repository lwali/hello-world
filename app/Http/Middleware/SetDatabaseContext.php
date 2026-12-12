<?php

namespace App\Http\Middleware;

use App\Auth\Permissions;
use App\Member\MemberSession;
use App\Support\Language;
use App\Tenancy\ChurchContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Wraps each signed-in staff request in one database transaction and sets the
 * church, the user and the client address on it. The request's work is
 * committed when it succeeds and rolled back when it ends in an error.
 * It also sets the language of the request (English or Swahili).
 *
 * A member app request does its work on the member connection (MemberSession
 * opens it); that work is kept or undone here in the same way.
 */
class SetDatabaseContext
{
    public function __construct(private ChurchContext $context, private Permissions $permissions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            Language::apply($request, false);

            // a sign-up or sign-in may have opened the member's work on the way
            $response = $next($request);
            MemberSession::finish(($response->exception ?? null) === null && $response->getStatusCode() < 500);

            return $response;
        }

        $churchId = $request->hasSession() ? $request->session()->get('church_id') : null;

        // The church in the session is only a request: the database confirms
        // the user still belongs to it before it is used.
        if ($churchId !== null && ! array_key_exists($churchId, $this->context->churchesFor($user->getAuthIdentifier()))) {
            $request->session()->forget('church_id');
            $churchId = null;
        }

        $this->permissions->forget();

        $db = DB::connection('staff');
        $db->beginTransaction();

        try {
            $this->context->apply('staff', $churchId, $user->getAuthIdentifier(), $request->ip());
            Language::apply($request, true);     // the user's own language, else the church's

            $response = $next($request);
        } catch (Throwable $e) {
            $db->rollBack(0);
            MemberSession::finish(false);
            $this->context->forget();

            throw $e;
        }

        if (($response->exception ?? null) !== null || $response->getStatusCode() >= 500) {
            $db->rollBack(0);
            MemberSession::finish(false);
        } else {
            while ($db->transactionLevel() > 0) {
                $db->commit();
            }
            MemberSession::finish(true);
        }

        $this->context->forget();

        return $response;
    }
}
