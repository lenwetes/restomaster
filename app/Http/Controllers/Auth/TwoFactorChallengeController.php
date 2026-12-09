<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\TwoFactorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\View\View;

class TwoFactorChallengeController extends Controller
{
    public function create(): View|RedirectResponse
    {
        if (! $this->tieneRetoPendiente()) {
            return redirect()->route('login')
                ->with('status', 'Tu sesión de verificación 2FA expiró. Inicia sesión nuevamente.');
        }

        return view('auth.two-factor-challenge');
    }

    public function store(Request $request, TwoFactorService $twoFactor): RedirectResponse
    {
        if (! $this->tieneRetoPendiente()) {
            return redirect()->route('login')
                ->withErrors(['form.email' => 'Tu sesión de verificación 2FA expiró. Inicia sesión nuevamente.']);
        }

        $validated = $request->validate([
            'code' => ['nullable', 'string', 'max:20'],
            'recovery_code' => ['nullable', 'string', 'max:30'],
        ]);

        $userId = (int) Session::get('two_factor:id');
        $remember = (bool) Session::get('two_factor:remember', false);

        /** @var User|null $user */
        $user = User::with('role')->where('activo', true)->find($userId);

        if (! $user || ! $user->hasTwoFactorEnabled()) {
            $this->limpiarReto();

            return redirect()->route('login');
        }

        $valido = false;
        $code = trim((string) ($validated['code'] ?? ''));
        $recoveryCode = trim((string) ($validated['recovery_code'] ?? ''));

        if ($code !== '') {
            $valido = $twoFactor->verificarCodigo((string) $user->two_factor_secret, $code);
        } elseif ($recoveryCode !== '') {
            $valido = $twoFactor->consumirCodigoRecuperacion($user, $recoveryCode);
        }

        if (! $valido) {
            return back()->withErrors([
                'code' => 'El código de verificación o de recuperación es inválido.',
            ]);
        }

        $this->limpiarReto();
        Auth::login($user, $remember);
        Session::regenerate();

        $roleSlug = $user->role?->slug;
        if ($roleSlug === 'mesero') {
            return redirect()->route('pos');
        }
        if (in_array($roleSlug, ['cocina', 'barra'], true)) {
            return redirect()->route('cocina');
        }
        if (in_array($roleSlug, ['delivery', 'repartidor'], true)) {
            return redirect()->route('delivery');
        }

        return redirect()->intended(route('dashboard', absolute: false));
    }

    private function tieneRetoPendiente(): bool
    {
        $userId = Session::get('two_factor:id');
        $expiresAt = (int) Session::get('two_factor:expires_at', 0);

        if (! $userId || $expiresAt < now()->timestamp) {
            $this->limpiarReto();

            return false;
        }

        return true;
    }

    private function limpiarReto(): void
    {
        Session::forget(['two_factor:id', 'two_factor:remember', 'two_factor:expires_at']);
    }
}
