<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Rules\NotGuessable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/** Staff replace their starting password right after signing in with it. */
class StartingPasswordController extends Controller
{
    public function edit(Request $request): Response|RedirectResponse
    {
        return $request->user()->must_change_password ? Inertia::render('auth/sandi-baru') : to_route('dashboard');
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->must_change_password, 403);

        $data = $request->validate(
            ['password' => ['required', 'confirmed', Password::defaults(), new NotGuessable($user)]],
            attributes: ['password' => 'kata sandi baru'],
        );
        $user->forceFill(['password' => $data['password'], 'must_change_password' => false])->save();

        return to_route('dashboard')->with('success', 'Kata sandi diganti. Pakai kata sandi baru ini saat masuk berikutnya.');
    }
}
