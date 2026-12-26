<?php

namespace App\Http\Middleware;

use App\Services\Shop\Customers;
use App\Services\Shop\Devices;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Ends a reader's sessions after "sign out everywhere" or "sign out there", or after the account was deleted, as EnsureSessionIsCurrent does for staff. */
class EnsureReaderIsCurrent
{
    public function handle(Request $request, Closure $next): Response
    {
        $session = $request->hasSession() ? $request->session() : null;
        $hash = $session?->get('reader_hash');
        if ($session !== null && is_string($hash) && Customers::ready()) {
            try {
                $epoch = DB::table('reader_profiles')->where('email_hash', $hash)->value('epoch');
                $ended = $epoch !== null && (int) $epoch === (int) $session->get('reader_epoch', 0) && ! Devices::isOn($session, $hash);
            } catch (QueryException $e) {
                // The news must open whatever happens to the shop's part of the database.
                report($e);
                [$epoch, $ended] = [null, true];
            }
            // No account any more, or signed out everywhere. Sessions from before this check hold no number: the first one.
            if ($ended || $epoch === null || (int) $epoch !== (int) $session->get('reader_epoch', 0)) {
                Customers::signOut($session);
            }
        }

        return $next($request);
    }
}
