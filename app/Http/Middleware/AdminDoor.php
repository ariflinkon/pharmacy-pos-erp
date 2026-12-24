<?php

namespace App\Http\Middleware;

use App\Support\Fail;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The super admin. A session of its own, made only by the main website for somebody who is an administrator there. */
final class AdminDoor
{
    public function handle(Request $request, Closure $next): mixed
    {
        if (! $request->isMethod('GET') && $request->header('X-PH') !== '1') {
            throw Fail::denied();
        }
        $token = (string) $request->cookie(Enter::ADMIN);
        $row = $token === '' ? null : DB::table('admin_sessions')->where('token', hash('sha256', $token))->where('expires_at', '>', now())->first();
        $row !== null || throw new Fail('SIGN_IN', 'আবার প্রবেশ করুন।', 'Sign in again.', 401);
        $request->attributes->set('admin', $row->name);

        return $next($request);
    }
}
