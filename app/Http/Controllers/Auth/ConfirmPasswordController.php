<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\SecurityEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Reautenticação antes de ações sensíveis (troca de papel, desativação).
 * Usada pelo middleware 'password.confirm'. Vale por auth.password_timeout.
 */
class ConfirmPasswordController extends Controller
{
    public function show(): View
    {
        return view('auth.confirm-password');
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'string', 'current_password:web'],
        ]);

        $request->session()->passwordConfirmed();
        SecurityEvent::record('password.confirmed', $request->user());

        return redirect()->intended(route('app.dashboard'));
    }
}
