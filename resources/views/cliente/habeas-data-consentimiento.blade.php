<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Autorización de Datos Personales · {{ $restaurante }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@24,400,0,0" />
</head>
<body class="min-h-screen bg-[#150f0d] text-[#f5ece8] flex items-center justify-center p-4 font-sans antialiased">
    <main class="w-full max-w-lg rounded-3xl bg-[#1f1714] border border-[#3a2a24] shadow-2xl p-6 sm:p-8 space-y-6">
        <header class="flex items-center gap-3 border-b border-[#3a2a24] pb-4">
            <div class="w-11 h-11 rounded-2xl bg-[#e0442e]/15 text-[#e0442e] flex items-center justify-center shrink-0">
                <span class="material-symbols-outlined text-[24px]">verified_user</span>
            </div>
            <div>
                <h1 class="text-lg font-extrabold text-white leading-tight">Autorización Habeas Data</h1>
                <p class="text-xs text-[#b8a39a]">{{ $restaurante }} · Ley Estatutaria 1581 de 2012</p>
            </div>
        </header>

        @if(session('habeas_estado') === 'aceptado')
            <div class="rounded-2xl bg-emerald-500/15 border border-emerald-500/40 p-5 space-y-2 text-center">
                <span class="material-symbols-outlined text-[36px] text-emerald-400">check_circle</span>
                <h2 class="text-base font-extrabold text-white">¡Gracias, {{ explode(' ', $cliente->nombre)[0] }}!</h2>
                <p class="text-xs text-emerald-200 leading-relaxed">
                    Tu autorización quedó registrada correctamente el {{ $cliente->fecha_autorizacion_datos?->format('d/m/Y H:i') }}.
                    Ya puedes disfrutar de tus puntos de fidelidad y notificaciones según tus preferencias.
                </p>
            </div>
        @elseif(session('habeas_estado') === 'rechazado')
            <div class="rounded-2xl bg-amber-500/15 border border-amber-500/40 p-5 space-y-2 text-center">
                <span class="material-symbols-outlined text-[36px] text-amber-400">block</span>
                <h2 class="text-base font-extrabold text-white">Preferencia registrada</h2>
                <p class="text-xs text-amber-200 leading-relaxed">
                    Respetamos tu decisión. No te enviaremos promociones ni mensajes comerciales por WhatsApp o correo electrónico.
                </p>
            </div>
        @else
            <div class="space-y-4">
                <p class="text-sm text-[#e8dcd6]">
                    Hola <strong class="text-white">{{ $cliente->nombre }}</strong>, solicitamos tu autorización directa para el tratamiento de tus datos personales conforme a la <strong>Ley 1581 de 2012</strong>:
                </p>

                <div class="rounded-2xl bg-[#16100e] border border-[#32241f] p-4 text-xs text-[#c7b3aa] leading-relaxed space-y-2">
                    <p>
                        <strong>Finalidades:</strong> Prestación del servicio gastronómico, emisión de facturación electrónica, gestión de pedidos/reservas, programa de puntos de fidelidad y envío de comunicaciones según los canales que autorices abajo.
                    </p>
                    <p>
                        <strong>Tus derechos:</strong> Como titular puedes conocer, actualizar, rectificar o revocar esta autorización en cualquier momento solicitándolo al restaurante.
                    </p>
                </div>

                @if($cliente->acepta_tratamiento_datos)
                    <div class="rounded-xl bg-emerald-500/10 border border-emerald-500/30 px-3.5 py-2.5 text-xs text-emerald-300 flex items-center gap-2">
                        <span class="material-symbols-outlined text-[18px]">verified</span>
                        <span>Actualmente tienes autorización activa desde el {{ $cliente->fecha_autorizacion_datos?->format('d/m/Y H:i') }}. Puedes actualizar o revocar tus preferencias abajo.</span>
                    </div>
                @endif

                <form method="POST" action="{{ $urlGuardar }}" class="space-y-4">
                    @csrf

                    <div class="space-y-3 pt-1">
                        <label class="flex items-start gap-3 p-3 rounded-2xl bg-[#271d19] border border-[#3e2d27] cursor-pointer">
                            <input
                                type="checkbox"
                                name="acepta_tratamiento_datos"
                                value="1"
                                @checked(old('acepta_tratamiento_datos', $cliente->acepta_tratamiento_datos))
                                class="mt-0.5 rounded border-[#6b5248] text-[#e0442e] focus:ring-[#e0442e] h-5 w-5"
                            />
                            <span class="text-xs font-bold text-white leading-snug">
                                Acepto expresamente la política de privacidad y autorizo el tratamiento de mis datos personales (Ley 1581 de 2012). *
                            </span>
                        </label>
                        @error('acepta_tratamiento_datos')
                            <p class="text-xs text-rose-400 font-semibold">{{ $message }}</p>
                        @enderror

                        <label class="flex items-start gap-3 px-3 py-2 cursor-pointer">
                            <input
                                type="checkbox"
                                name="autoriza_whatsapp"
                                value="1"
                                @checked(old('autoriza_whatsapp', true))
                                class="mt-0.5 rounded border-[#6b5248] text-[#e0442e] focus:ring-[#e0442e] h-4 w-4"
                            />
                            <span class="text-xs text-[#d5c4bc]">
                                Autorizo recibir estado de pedidos, cupones y promociones por <strong>WhatsApp</strong> ({{ $cliente->telefono ?: 'sin número' }}).
                            </span>
                        </label>

                        <label class="flex items-start gap-3 px-3 py-2 cursor-pointer">
                            <input
                                type="checkbox"
                                name="autoriza_email"
                                value="1"
                                @checked(old('autoriza_email', ! empty($cliente->email)))
                                class="mt-0.5 rounded border-[#6b5248] text-[#e0442e] focus:ring-[#e0442e] h-4 w-4"
                            />
                            <span class="text-xs text-[#d5c4bc]">
                                Autorizo recibir facturación electrónica y boletines por <strong>correo electrónico</strong>{{ $cliente->email ? " ({$cliente->email})" : '' }}.
                            </span>
                        </label>
                    </div>

                    <div class="pt-3 grid grid-cols-1 sm:grid-cols-2 gap-2.5 border-t border-[#3a2a24]">
                        <button
                            type="submit"
                            name="decision"
                            value="rechazar"
                            class="rounded-2xl border border-[#4a3730] bg-[#261c18] py-3 text-xs font-bold text-[#c7b3aa] hover:bg-[#332621] cursor-pointer"
                        >
                            No autorizo
                        </button>
                        <button
                            type="submit"
                            name="decision"
                            value="aceptar"
                            class="rounded-2xl bg-[#e0442e] py-3 text-xs font-black text-white shadow-lg hover:brightness-110 cursor-pointer flex items-center justify-center gap-1.5"
                        >
                            <span class="material-symbols-outlined text-[18px]">check_circle</span>
                            Aceptar y Guardar
                        </button>
                    </div>
                </form>
            </div>
        @endif
    </main>
</body>
</html>
