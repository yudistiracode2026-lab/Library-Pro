<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A staff account still on its starting password can only choose a new one
 * or sign out. The attendance desk is left alone: a desk already signed in
 * must go on recording visits.
 */
class EnsurePasswordChanged
{
    private const ALLOWED = ['sandi', 'sandi.update', 'logout', 'home', 'cover', 'presensi.*', 'staf.kunjungan.desk', 'staf.kunjungan.scan'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->must_change_password && ! $request->routeIs(...self::ALLOWED)) {
            return redirect()->route('sandi');
        }

        return $next($request);
    }
}
