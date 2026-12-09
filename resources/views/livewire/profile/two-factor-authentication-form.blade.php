<?php

use App\Services\TwoFactorService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Livewire\Volt\Component;

new class extends Component
{
    public bool $habilitado = false;

    public bool $enProcesoActivacion = false;

    public string $secretoTemporal = '';

    public string $qrSvg = '';

    public string $codigoConfirmacion = '';

    public string $passwordConfirmacion = '';

    /** @var list<string> */
    public array $codigosRecuperacionMostrados = [];

    public ?string $mensajeEstado = null;

    public string $tipoEstado = 'success';

    public function mount(): void
    {
        $user = Auth::user();
        $this->habilitado = $user ? $user->hasTwoFactorEnabled() : false;
    }

    public function iniciarActivacion(TwoFactorService $twoFactor): void
    {
        $user = Auth::user();
        if (! $user) {
            return;
        }

        $this->secretoTemporal = $twoFactor->generarSecreto();
        $this->qrSvg = $twoFactor->generarQrSvg($user, $this->secretoTemporal);
        $this->codigoConfirmacion = '';
        $this->enProcesoActivacion = true;
        $this->mensajeEstado = null;
    }

    public function confirmarActivacion(TwoFactorService $twoFactor): void
    {
        $this->validate([
            'codigoConfirmacion' => ['required', 'string', 'size:6'],
        ], [
            'codigoConfirmacion.required' => 'Ingresa el código de 6 dígitos generado por tu app.',
            'codigoConfirmacion.size' => 'El código debe tener exactamente 6 dígitos.',
        ]);

        if (! $twoFactor->verificarCodigo($this->secretoTemporal, $this->codigoConfirmacion)) {
            $this->addError('codigoConfirmacion', 'El código ingresado es inválido o expiró. Intenta nuevamente.');

            return;
        }

        $user = Auth::user();
        if (! $user) {
            return;
        }

        $codigos = $twoFactor->generarCodigosRecuperacion();
        $user->forceFill([
            'two_factor_secret' => $this->secretoTemporal,
            'two_factor_recovery_codes' => $codigos,
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->habilitado = true;
        $this->enProcesoActivacion = false;
        $this->secretoTemporal = '';
        $this->qrSvg = '';
        $this->codigoConfirmacion = '';
        $this->codigosRecuperacionMostrados = $codigos;
        $this->mensajeEstado = 'Autenticación en dos pasos (2FA) activada. Guarda tus códigos de recuperación en un lugar seguro.';
        $this->tipoEstado = 'success';
    }

    public function regenerarCodigos(TwoFactorService $twoFactor): void
    {
        $this->validate([
            'passwordConfirmacion' => ['required', 'string'],
        ]);

        $user = Auth::user();
        if (! $user || ! Hash::check($this->passwordConfirmacion, (string) $user->password)) {
            $this->addError('passwordConfirmacion', 'La contraseña actual no es correcta.');

            return;
        }

        $codigos = $twoFactor->generarCodigosRecuperacion();
        $user->forceFill([
            'two_factor_recovery_codes' => $codigos,
        ])->save();

        $this->passwordConfirmacion = '';
        $this->codigosRecuperacionMostrados = $codigos;
        $this->mensajeEstado = 'Nuevos códigos de recuperación generados. Los anteriores han sido invalidados.';
        $this->tipoEstado = 'success';
    }

    public function desactivar(): void
    {
        $this->validate([
            'passwordConfirmacion' => ['required', 'string'],
        ]);

        $user = Auth::user();
        if (! $user || ! Hash::check($this->passwordConfirmacion, (string) $user->password)) {
            $this->addError('passwordConfirmacion', 'La contraseña actual no es correcta.');

            return;
        }

        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();

        $this->habilitado = false;
        $this->enProcesoActivacion = false;
        $this->passwordConfirmacion = '';
        $this->codigosRecuperacionMostrados = [];
        $this->mensajeEstado = 'Autenticación en dos pasos (2FA) desactivada correctamente.';
        $this->tipoEstado = 'info';
    }
}; ?>

<section class="space-y-5">
    <header class="flex items-start justify-between gap-4">
        <div class="flex items-start gap-3">
            <div class="w-10 h-10 rounded-xl bg-secondary/15 border border-secondary/30 flex items-center justify-center text-secondary shrink-0">
                <span class="material-symbols-outlined text-[22px]" aria-hidden="true">shield_lock</span>
            </div>
            <div>
                <div class="flex items-center gap-2 flex-wrap">
                    <h2 class="text-base font-extrabold text-on-surface">Autenticación en Dos Pasos (2FA TOTP)</h2>
                    <span class="rounded-full px-2.5 py-0.5 text-[11px] font-bold border {{ $habilitado ? 'bg-emerald-500/15 text-emerald-400 border-emerald-500/30' : 'bg-amber-500/15 text-amber-400 border-amber-500/30' }}">
                        {{ $habilitado ? 'ACTIVO' : 'INACTIVO' }}
                    </span>
                </div>
                <p class="mt-1 text-xs text-on-surface-variant">
                    Protege tu cuenta con un código temporal de 6 dígitos (Google Authenticator, Authy o 1Password). Altamente recomendado para Administradores y Gerentes.
                </p>
            </div>
        </div>
    </header>

    @if ($mensajeEstado)
        <div class="rounded-2xl p-3.5 text-xs font-bold border {{ $tipoEstado === 'success' ? 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30' : 'bg-secondary/15 text-secondary border-secondary/30' }}">
            {{ $mensajeEstado }}
        </div>
    @endif

    @if (! $habilitado && ! $enProcesoActivacion)
        <div>
            <button
                type="button"
                wire:click="iniciarActivacion"
                wire:loading.attr="disabled"
                class="min-h-[44px] inline-flex items-center gap-2 rounded-xl bg-primary hover:bg-primary-container px-4 py-2.5 text-xs font-black text-on-primary shadow-sm transition-all cursor-pointer disabled:opacity-50"
            >
                <span class="material-symbols-outlined text-[18px]" aria-hidden="true">qr_code_2</span>
                <span>Activar 2FA con App Autenticadora</span>
            </button>
        </div>
    @endif

    @if ($enProcesoActivacion)
        <div class="rounded-2xl border border-surface-container-highest bg-surface-container p-5 space-y-4">
            <p class="text-xs font-semibold text-on-surface">
                1. Escanea este código QR con tu app autenticadora o ingresa la clave manual:
            </p>
            <div class="flex flex-col sm:flex-row items-center gap-5">
                <div class="p-3 bg-white rounded-2xl shrink-0">
                    <img src="{{ $qrSvg }}" alt="Código QR para configurar 2FA" class="w-44 h-44" />
                </div>
                <div class="space-y-3 flex-1 w-full">
                    <div>
                        <span class="block text-[11px] font-bold uppercase text-on-surface-variant">Clave manual (Base32):</span>
                        <code class="mt-1 block rounded-xl bg-surface-container-lowest border border-surface-container-highest px-3 py-2 text-xs font-mono font-bold text-primary break-all select-all">
                            {{ $secretoTemporal }}
                        </code>
                    </div>
                    <div>
                        <label for="codigo-confirmacion-2fa" class="block text-xs font-bold text-on-surface mb-1">
                            2. Ingresa el código de 6 dígitos para confirmar:
                        </label>
                        <div class="flex items-center gap-2">
                            <input
                                id="codigo-confirmacion-2fa"
                                type="text"
                                inputmode="numeric"
                                maxlength="6"
                                wire:model="codigoConfirmacion"
                                placeholder="000000"
                                class="w-36 rounded-xl border border-surface-container-highest bg-surface-container-lowest px-3 py-2.5 text-center font-mono text-base font-black tracking-widest text-on-surface"
                            />
                            <button
                                type="button"
                                wire:click="confirmarActivacion"
                                wire:loading.attr="disabled"
                                class="min-h-[44px] rounded-xl bg-secondary px-4 py-2.5 text-xs font-black text-on-secondary hover:brightness-110 cursor-pointer disabled:opacity-50"
                            >
                                Confirmar 2FA
                            </button>
                        </div>
                        @error('codigoConfirmacion')
                            <p class="mt-1 text-xs font-bold text-rose-400">{{ $message }}</p>
                        @enderror
                    </div>
                </div>
            </div>
        </div>
    @endif

    @if (! empty($codigosRecuperacionMostrados))
        <div class="rounded-2xl border border-amber-500/30 bg-amber-500/10 p-4 space-y-2">
            <p class="text-xs font-black text-amber-300">
                Códigos de recuperación (guárdalos ahora; cada uno es de un solo uso):
            </p>
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-2">
                @foreach ($codigosRecuperacionMostrados as $codigo)
                    <code class="rounded-lg bg-surface-container-lowest px-2.5 py-1.5 text-center text-xs font-mono font-bold text-on-surface border border-surface-container-highest select-all">
                        {{ $codigo }}
                    </code>
                @endforeach
            </div>
        </div>
    @endif

    @if ($habilitado)
        <div class="rounded-2xl border border-surface-container-highest bg-surface-container p-4 space-y-3">
            <label for="password-confirm-2fa" class="block text-xs font-bold text-on-surface">
                Confirma tu contraseña actual para regenerar códigos o desactivar 2FA:
            </label>
            <div class="flex flex-col sm:flex-row gap-2">
                <input
                    id="password-confirm-2fa"
                    type="password"
                    wire:model="passwordConfirmacion"
                    placeholder="Contraseña actual"
                    class="flex-1 rounded-xl border border-surface-container-highest bg-surface-container-lowest px-3 py-2.5 text-xs text-on-surface"
                />
                <button
                    type="button"
                    wire:click="regenerarCodigos"
                    wire:loading.attr="disabled"
                    class="min-h-[44px] rounded-xl bg-surface-container-high hover:bg-surface-container-highest px-4 py-2.5 text-xs font-bold text-on-surface border border-outline-variant/30 cursor-pointer disabled:opacity-50"
                >
                    Regenerar códigos
                </button>
                <button
                    type="button"
                    wire:click="desactivar"
                    wire:loading.attr="disabled"
                    class="min-h-[44px] rounded-xl bg-rose-500/15 hover:bg-rose-500/25 px-4 py-2.5 text-xs font-black text-rose-400 border border-rose-500/30 cursor-pointer disabled:opacity-50"
                >
                    Desactivar 2FA
                </button>
            </div>
            @error('passwordConfirmacion')
                <p class="text-xs font-bold text-rose-400">{{ $message }}</p>
            @enderror
        </div>
    @endif
</section>
