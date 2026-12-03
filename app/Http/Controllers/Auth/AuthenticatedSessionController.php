<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\Visit;
use App\Services\MemberDevices;
use App\Support\PresenceCode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    /**
     * The sign-in page for everyone: members with their NIT/NIP, library
     * staff with their NIP and staff password. A phone registered for
     * attendance shows its owner's QR here.
     */
    public function create(Request $request, MemberDevices $devices): Response
    {
        $member = $devices->memberFor($request);

        return Inertia::render('auth/login', [
            'attendance' => $member ? [
                'name' => $member->name,
                'qr' => PresenceCode::payload($member),
                'purposes' => Visit::PURPOSES,
            ] : null,
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Sign in, then go to the page asked for or to the account's own portal.
     */
    public function store(LoginRequest $request, MemberDevices $devices): RedirectResponse
    {
        $request->authenticate();
        $request->session()->regenerate();

        $user = $request->user();
        if ($request->boolean('device') && $user->member) {
            $devices->register($user->member);
        }

        // A member sent here from a staff page would only meet a 403 there.
        if (! $user->isStaff() && Str::is(['staf', 'staf/*'], trim((string) parse_url((string) $request->session()->get('url.intended'), PHP_URL_PATH), '/'))) {
            $request->session()->forget('url.intended');
        }

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $staff = (bool) $request->user()?->isStaff();

        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return $staff ? to_route('login') : redirect('/');
    }
}
