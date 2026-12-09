<x-guest-layout>
    <div class="w-full max-w-md my-6 px-4" x-data="{ modoRecuperacion: false }">
        <div class="bg-[#1a120e]/95 backdrop-blur-2xl border border-[#432f26] rounded-[36px] shadow-2xl p-7 sm:p-9 relative overflow-hidden text-[#f5e8e2]">
            <div class="absolute top-0 left-0 right-0 h-1.5 bg-gradient-to-r from-[#e0442e] via-[#e8a020] to-[#2eb8b4]"></div>

            <div class="text-center space-y-2 pb-5 border-b border-[#432f26]/60">
                <div class="inline-flex items-center justify-center w-14 h-14 rounded-2xl bg-[#261a15] border border-[#2eb8b4]/30 text-[#2eb8b4] mb-1">
                    <span class="material-symbols-outlined text-[28px]" aria-hidden="true">shield_lock</span>
                </div>
                <h1 class="text-xl font-black text-white tracking-tight">Verificación en Dos Pasos (2FA)</h1>
                <p class="text-xs text-[#c4a89e]" x-show="!modoRecuperacion">
                    Ingresa el código de 6 dígitos de tu aplicación autenticadora (Google Authenticator, Authy o 1Password).
                </p>
                <p class="text-xs text-[#c4a89e]" x-show="modoRecuperacion" x-cloak>
                    Ingresa uno de tus códigos de recuperación de un solo uso (formato XXXX-XXXX).
                </p>
            </div>

            <form method="POST" action="{{ route('two-factor.verify') }}" class="mt-6 space-y-4">
                @csrf

                <div x-show="!modoRecuperacion">
                    <label for="two-factor-code" class="block text-xs font-extrabold uppercase tracking-wider text-[#c4a89e] font-mono mb-1.5">
                        Código de 6 dígitos
                    </label>
                    <input
                        id="two-factor-code"
                        name="code"
                        type="text"
                        inputmode="numeric"
                        autocomplete="one-time-code"
                        maxlength="6"
                        autofocus
                        placeholder="000000"
                        class="w-full px-4 py-3.5 rounded-2xl border border-[#432f26] bg-[#261a15] text-center text-2xl font-mono font-black tracking-[0.4em] text-white placeholder-[#7a5a52] focus:border-[#2eb8b4] focus:ring-0"
                    />
                </div>

                <div x-show="modoRecuperacion" x-cloak>
                    <label for="two-factor-recovery" class="block text-xs font-extrabold uppercase tracking-wider text-[#c4a89e] font-mono mb-1.5">
                        Código de recuperación
                    </label>
                    <input
                        id="two-factor-recovery"
                        name="recovery_code"
                        type="text"
                        autocomplete="off"
                        placeholder="ABCD-1234"
                        class="w-full px-4 py-3.5 rounded-2xl border border-[#432f26] bg-[#261a15] text-center text-lg font-mono font-black uppercase tracking-widest text-white placeholder-[#7a5a52] focus:border-[#e8a020] focus:ring-0"
                    />
                </div>

                @error('code')
                    <p class="text-xs text-rose-400 font-bold flex items-center gap-1">
                        <span class="material-symbols-outlined text-[15px]" aria-hidden="true">error</span>
                        <span>{{ $message }}</span>
                    </p>
                @enderror

                <button
                    type="submit"
                    class="w-full min-h-[48px] py-3.5 px-4 rounded-2xl bg-[#e0442e] hover:bg-[#b8301d] text-white font-black text-sm shadow-xl shadow-[#e0442e]/30 transition-all cursor-pointer"
                >
                    Verificar e Ingresar
                </button>
            </form>

            <div class="mt-5 pt-4 border-t border-[#432f26]/60 flex items-center justify-between text-xs">
                <button
                    type="button"
                    @click="modoRecuperacion = !modoRecuperacion"
                    class="text-[#2eb8b4] hover:underline font-bold cursor-pointer"
                    x-text="modoRecuperacion ? 'Usar código de autenticador' : 'Usar código de recuperación'"
                ></button>
                <a href="{{ route('login') }}" class="text-[#c4a89e] hover:text-white font-bold">
                    Volver al login
                </a>
            </div>
        </div>
    </div>
</x-guest-layout>
