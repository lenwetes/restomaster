<?php

use App\Models\Cliente;
use App\Models\CrmConversacion;
use App\Models\Pedido;
use App\Models\Reserva;
use App\Services\Ai\CrmChatOrchestratorService;
use App\Services\HabeasDataService;
use App\Services\ReservaService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] class extends Component
{
    public ?int $conversacionId = null;

    public string $busqueda = '';

    public string $filtro = 'activas'; // activas | esperando_humano | whatsapp | web | cerradas

    public string $mensajeTexto = '';

    // Pre-reserva rápida desde el chat
    public bool $mostrarFormReserva = false;

    public string $reservaFecha = '';

    public string $reservaHora = '19:30';

    public int $reservaPersonas = 2;

    public function mount(): void
    {
        $this->reservaFecha = now()->toDateString();

        $chatQuery = (int) request()->query('chat', 0);
        if ($chatQuery > 0 && CrmConversacion::whereKey($chatQuery)->exists()) {
            $this->seleccionarConversacion($chatQuery);

            return;
        }

        $primera = CrmConversacion::where('estado', '!=', 'cerrada')
            ->latest('ultimo_mensaje_at')
            ->first()
            ?? CrmConversacion::latest('ultimo_mensaje_at')->first();

        if ($primera) {
            $this->seleccionarConversacion($primera->id);
        }
    }

    public function seleccionarConversacion(int $id): void
    {
        $this->conversacionId = $id;
        $conv = CrmConversacion::find($id);
        if ($conv && $conv->no_leidos_staff > 0) {
            $conv->update(['no_leidos_staff' => 0]);
        }
    }

    public function enviarMensaje(?string $textoRapido = null): void
    {
        $texto = trim($textoRapido ?? $this->mensajeTexto);
        if (! $this->conversacionId || $texto === '') {
            return;
        }

        $conv = CrmConversacion::findOrFail($this->conversacionId);
        app(CrmChatOrchestratorService::class)->enviarMensajeStaff($conv, $texto, (int) Auth::id());
        $this->mensajeTexto = '';
    }

    public function alternarModo(string $modo): void
    {
        if (! $this->conversacionId || ! in_array($modo, ['ia', 'humano'], true)) {
            return;
        }

        $conv = CrmConversacion::findOrFail($this->conversacionId);
        app(CrmChatOrchestratorService::class)->alternarModoAtencion($conv, $modo, (int) Auth::id());

        $this->dispatch('notificacion', [
            'mensaje' => $modo === 'humano' ? 'Tomaste el control humano del chat.' : 'Asistente IA reactivado para este chat.',
            'tipo' => 'info',
        ]);
    }

    public function cambiarEstadoChat(string $estado): void
    {
        if (! $this->conversacionId || ! in_array($estado, ['activa', 'cerrada'], true)) {
            return;
        }

        $conv = CrmConversacion::findOrFail($this->conversacionId);
        $conv->update(['estado' => $estado]);
    }

    public function confirmarPreReserva(int $reservaId): void
    {
        $this->authorize('confirmar', Reserva::class);

        try {
            $reserva = Reserva::findOrFail($reservaId);
            app(ReservaService::class)->confirmar($reserva, Auth::user());

            $this->dispatch('notificacion', [
                'mensaje' => "Pre-reservación #{$reserva->id} confirmada y notificación automática enviada al cliente.",
                'tipo' => 'success',
            ]);
        } catch (\Throwable $e) {
            $this->dispatch('notificacion', [
                'mensaje' => $e->getMessage(),
                'tipo' => 'error',
            ]);
        }
    }

    public function rechazarPreReserva(int $reservaId): void
    {
        $this->authorize('cancelar', Reserva::class);

        try {
            $reserva = Reserva::findOrFail($reservaId);
            app(ReservaService::class)->cancelar($reserva, 'Sin disponibilidad en el horario solicitado.');

            $this->dispatch('notificacion', [
                'mensaje' => "Pre-reservación #{$reserva->id} rechazada y aviso enviado al cliente.",
                'tipo' => 'warning',
            ]);
        } catch (\Throwable $e) {
            $this->dispatch('notificacion', [
                'mensaje' => $e->getMessage(),
                'tipo' => 'error',
            ]);
        }
    }

    public function crearPreReservaRapida(): void
    {
        if (! $this->conversacionId) {
            return;
        }

        $this->validate([
            'reservaFecha' => 'required|date|after_or_equal:today',
            'reservaHora' => 'required|date_format:H:i',
            'reservaPersonas' => 'required|integer|min:1|max:30',
        ]);

        $conv = CrmConversacion::with('cliente')->findOrFail($this->conversacionId);
        $telefono = $conv->cliente?->telefono ?: ($conv->canal === 'whatsapp' ? $conv->identificador_remoto : 'Canal Web');

        $reserva = app(ReservaService::class)->crear([
            'sucursal_id' => Auth::user()?->sucursal_id,
            'cliente_id' => $conv->cliente_id,
            'nombre_contacto' => $conv->cliente?->nombre ?: $conv->nombre_contacto,
            'telefono_contacto' => $telefono,
            'fecha' => $this->reservaFecha,
            'hora_llegada' => $this->reservaHora,
            'personas' => $this->reservaPersonas,
            'notas' => "Pre-reservación creada desde pantalla Chats en Vivo. [conv:{$conv->id}]",
        ], 'ia_concierge');

        $this->mostrarFormReserva = false;
        $this->dispatch('notificacion', [
            'mensaje' => "Pre-reservación #{$reserva->id} registrada. Confírmala cuando asignes la mesa.",
            'tipo' => 'success',
        ]);
    }

    public function enviarSolicitudHabeasData(int $clienteId): void
    {
        $cliente = Cliente::findOrFail($clienteId);
        $res = app(HabeasDataService::class)->enviarSolicitudWhatsApp($cliente, Auth::user()?->sucursal_id, Auth::user());

        $this->dispatch('notificacion', [
            'mensaje' => $res['mensaje'],
            'tipo' => $res['enviado'] ? 'success' : 'warning',
        ]);
    }

    public function with(): array
    {
        $query = CrmConversacion::query()->with('cliente');

        if ($this->filtro === 'esperando_humano') {
            $query->where('estado', 'esperando_humano');
        } elseif ($this->filtro === 'whatsapp') {
            $query->where('canal', 'whatsapp')->where('estado', '!=', 'cerrada');
        } elseif ($this->filtro === 'web') {
            $query->where('canal', 'web')->where('estado', '!=', 'cerrada');
        } elseif ($this->filtro === 'cerradas') {
            $query->where('estado', 'cerrada');
        } else {
            $query->where('estado', '!=', 'cerrada');
        }

        if (trim($this->busqueda) !== '') {
            $q = '%'.trim($this->busqueda).'%';
            $query->where(function ($sub) use ($q) {
                $sub->where('nombre_contacto', 'like', $q)
                    ->orWhere('identificador_remoto', 'like', $q)
                    ->orWhere('ultimo_mensaje_texto', 'like', $q);
            });
        }

        $conversaciones = $query->orderByDesc('no_leidos_staff')
            ->latest('ultimo_mensaje_at')
            ->limit(60)
            ->get();

        $activa = $this->conversacionId
            ? CrmConversacion::with(['cliente', 'mensajes' => fn ($q) => $q->orderBy('id')])->find($this->conversacionId)
            : null;

        $pedidosRecientes = collect();
        $reservasCliente = collect();
        $clienteActivo = $activa?->cliente;

        if ($activa) {
            $telefono = $clienteActivo?->telefono ?: ($activa->canal === 'whatsapp' ? $activa->identificador_remoto : null);

            if ($clienteActivo) {
                $pedidosRecientes = Pedido::where('cliente_id', $clienteActivo->id)
                    ->latest('id')
                    ->limit(3)
                    ->get();
            }

            $reservasCliente = Reserva::with('mesas')
                ->where(function ($sub) use ($activa, $clienteActivo, $telefono) {
                    $sub->where('notas', 'like', "%[conv:{$activa->id}]%");
                    if ($clienteActivo) {
                        $sub->orWhere('cliente_id', $clienteActivo->id);
                    }
                    if (! empty($telefono)) {
                        $sub->orWhere('telefono_contacto', $telefono);
                    }
                })
                ->whereIn('estado', ['solicitada', 'confirmada', 'llego'])
                ->orderByRaw("CASE WHEN estado = 'solicitada' THEN 0 ELSE 1 END")
                ->orderBy('fecha')
                ->limit(5)
                ->get();
        }

        return [
            'conversaciones' => $conversaciones,
            'activa' => $activa,
            'clienteActivo' => $clienteActivo,
            'pedidosRecientes' => $pedidosRecientes,
            'reservasCliente' => $reservasCliente,
            'totalNoLeidos' => CrmConversacion::where('estado', '!=', 'cerrada')->sum('no_leidos_staff'),
            'preReservasGlobales' => Reserva::where('estado', 'solicitada')->count(),
        ];
    }
}; ?>

<div wire:poll.5s.visible class="h-[calc(100vh-4.5rem)] flex flex-col bg-surface text-on-surface overflow-hidden">
    <!-- Barra Superior de Comunicación Rápida (Chats ↔ Pedidos ↔ Reservas) -->
    <div class="px-4 py-2.5 bg-surface-container-low border-b border-surface-container-highest flex items-center justify-between gap-3 shrink-0 flex-wrap">
        <div class="flex items-center gap-2.5">
            <div class="w-9 h-9 rounded-xl bg-primary/15 text-primary flex items-center justify-center">
                <span class="material-symbols-outlined text-[20px]">forum</span>
            </div>
            <div>
                <div class="flex items-center gap-2">
                    <h1 class="text-sm sm:text-base font-extrabold text-on-surface">Chats en Vivo</h1>
                    @if($totalNoLeidos > 0)
                        <span class="px-2 py-0.5 rounded-full text-[10px] font-black bg-rose-500 text-white">
                            {{ $totalNoLeidos }} sin leer
                        </span>
                    @endif
                </div>
                <p class="text-[11px] text-on-surface-variant">Atención omnicanal conectada a Pedidos y Reservas</p>
            </div>
        </div>

        <div class="flex items-center gap-2 flex-wrap">
            <a href="{{ route('pos') }}" wire:navigate class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-primary text-on-primary text-xs font-bold shadow-sm hover:brightness-110">
                <span class="material-symbols-outlined text-[16px]">point_of_sale</span>
                <span>Pedidos POS</span>
            </a>
            <a href="{{ route('reservas', ['estado' => 'solicitadas_pendientes']) }}" wire:navigate class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-surface-container hover:bg-surface-container-high text-on-surface border border-surface-container-highest text-xs font-bold">
                <span class="material-symbols-outlined text-[16px] text-amber-500">event_seat</span>
                <span>Pre-reservas</span>
                @if($preReservasGlobales > 0)
                    <span class="px-1.5 py-0.5 rounded-full bg-amber-500 text-black text-[10px] font-black">{{ $preReservasGlobales }}</span>
                @endif
            </a>
            <a href="{{ route('delivery') }}" wire:navigate class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-surface-container hover:bg-surface-container-high text-on-surface border border-surface-container-highest text-xs font-bold">
                <span class="material-symbols-outlined text-[16px]">two_wheeler</span>
                <span>Delivery</span>
            </a>
            @if(Auth::user()?->isAdmin() || Auth::user()?->isGerente() || Auth::user()?->isCajero())
                <a href="{{ route('crm') }}" wire:navigate class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-xl text-xs font-bold text-on-surface-variant hover:text-on-surface">
                    <span class="material-symbols-outlined text-[16px]">tune</span>
                    <span class="hidden sm:inline">CRM</span>
                </a>
            @endif
        </div>
    </div>

    <!-- Grid 3 Columnas: Bandeja | Hilo Activo | Puente Pedidos & Reservas -->
    <div class="flex-1 grid grid-cols-1 lg:grid-cols-12 min-h-0 overflow-hidden">
        <!-- Columna 1: Bandeja de Conversaciones -->
        <aside class="lg:col-span-3 border-r border-surface-container-highest bg-surface-container-lowest flex flex-col min-h-0">
            <div class="p-3 border-b border-surface-container-highest space-y-2">
                <div class="relative">
                    <span class="material-symbols-outlined text-[16px] text-on-surface-variant absolute left-3 top-1/2 -translate-y-1/2">search</span>
                    <input
                        type="text"
                        wire:model.live.debounce.300ms="busqueda"
                        placeholder="Buscar cliente o teléfono..."
                        class="w-full pl-9 pr-3 py-2 rounded-xl bg-surface-container-low border border-surface-container-highest text-xs text-on-surface focus:outline-none focus:ring-2 focus:ring-primary/40"
                    />
                </div>
                <div class="flex gap-1 flex-wrap">
                    @foreach(['activas' => 'Activas', 'esperando_humano' => 'Humano', 'whatsapp' => 'WhatsApp', 'web' => 'Web', 'cerradas' => 'Cerradas'] as $k => $lbl)
                        <button
                            type="button"
                            wire:click="$set('filtro', '{{ $k }}')"
                            class="px-2 py-1 rounded-lg text-[10px] font-bold transition-colors cursor-pointer {{ $filtro === $k ? 'bg-primary text-on-primary' : 'bg-surface-container text-on-surface-variant hover:text-on-surface' }}"
                        >
                            {{ $lbl }}
                        </button>
                    @endforeach
                </div>
            </div>

            <div class="flex-1 overflow-y-auto divide-y divide-surface-container-highest/60">
                @forelse($conversaciones as $conv)
                    <button
                        type="button"
                        wire:click="seleccionarConversacion({{ $conv->id }})"
                        class="w-full text-left p-3 transition-colors cursor-pointer {{ $conversacionId === $conv->id ? 'bg-primary/10 border-l-4 border-primary' : 'hover:bg-surface-container-low' }}"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-xs font-extrabold text-on-surface truncate">{{ $conv->nombre_contacto }}</span>
                            <span class="text-[10px] font-mono text-on-surface-variant shrink-0">
                                {{ $conv->ultimo_mensaje_at?->format('H:i') }}
                            </span>
                        </div>
                        <p class="text-[11px] text-on-surface-variant truncate mt-0.5">
                            {{ $conv->ultimo_mensaje_texto ?: 'Sin mensajes aún' }}
                        </p>
                        <div class="flex items-center justify-between mt-1.5">
                            <div class="flex items-center gap-1">
                                <span class="px-1.5 py-0.5 rounded text-[9px] font-black uppercase {{ $conv->canal === 'whatsapp' ? 'bg-emerald-500/15 text-emerald-400' : 'bg-sky-500/15 text-sky-400' }}">
                                    {{ $conv->canal }}
                                </span>
                                <span class="px-1.5 py-0.5 rounded text-[9px] font-bold {{ $conv->modo_atencion === 'humano' ? 'bg-amber-500/15 text-amber-400' : 'bg-surface-container text-on-surface-variant' }}">
                                    {{ $conv->modo_atencion === 'humano' ? 'Humano' : 'IA' }}
                                </span>
                            </div>
                            @if($conv->no_leidos_staff > 0)
                                <span class="w-5 h-5 rounded-full bg-rose-500 text-white text-[10px] font-black flex items-center justify-center">
                                    {{ $conv->no_leidos_staff }}
                                </span>
                            @endif
                        </div>
                    </button>
                @empty
                    <div class="p-6 text-center text-xs text-on-surface-variant">
                        No hay conversaciones en este filtro.
                    </div>
                @endforelse
            </div>
        </aside>

        <!-- Columna 2: Hilo de Conversación en Vivo -->
        <section class="lg:col-span-6 flex flex-col min-h-0 bg-surface/60">
            @if($activa)
                <!-- Header Chat Activo -->
                <div class="px-4 py-3 bg-surface-container-low border-b border-surface-container-highest flex items-center justify-between gap-2 shrink-0">
                    <div class="min-w-0">
                        <div class="flex items-center gap-2">
                            <h2 class="text-sm font-extrabold text-on-surface truncate">{{ $activa->nombre_contacto }}</h2>
                            <span class="px-2 py-0.5 rounded-full text-[10px] font-black uppercase {{ $activa->canal === 'whatsapp' ? 'bg-emerald-500/15 text-emerald-400' : 'bg-sky-500/15 text-sky-400' }}">
                                {{ $activa->canal }}
                            </span>
                        </div>
                        <p class="text-[11px] text-on-surface-variant font-mono truncate">{{ $activa->identificador_remoto }}</p>
                    </div>

                    <div class="flex items-center gap-1.5 shrink-0">
                        @if($activa->modo_atencion === 'ia')
                            <button type="button" wire:click="alternarModo('humano')" class="px-2.5 py-1.5 rounded-xl bg-amber-500/15 hover:bg-amber-500/25 text-amber-400 border border-amber-500/30 text-[11px] font-bold cursor-pointer">
                                Tomar Control
                            </button>
                        @else
                            <button type="button" wire:click="alternarModo('ia')" class="px-2.5 py-1.5 rounded-xl bg-emerald-500/15 hover:bg-emerald-500/25 text-emerald-400 border border-emerald-500/30 text-[11px] font-bold cursor-pointer">
                                Devolver a IA
                            </button>
                        @endif

                        @if($activa->estado !== 'cerrada')
                            <button type="button" wire:click="cambiarEstadoChat('cerrada')" class="px-2.5 py-1.5 rounded-xl bg-surface-container hover:bg-surface-container-high text-on-surface-variant text-[11px] font-bold cursor-pointer">
                                Cerrar
                            </button>
                        @else
                            <button type="button" wire:click="cambiarEstadoChat('activa')" class="px-2.5 py-1.5 rounded-xl bg-primary/15 text-primary text-[11px] font-bold cursor-pointer">
                                Reabrir
                            </button>
                        @endif
                    </div>
                </div>

                <!-- Mensajes -->
                <div class="flex-1 overflow-y-auto p-4 space-y-3">
                    @foreach($activa->mensajes as $m)
                        @php $esCliente = $m->emisor === 'cliente'; @endphp
                        <div class="flex {{ $esCliente ? 'justify-start' : 'justify-end' }}">
                            <div class="max-w-[82%] rounded-2xl px-3.5 py-2.5 text-xs shadow-xs {{ $esCliente ? 'bg-surface-container border border-surface-container-highest text-on-surface rounded-tl-xs' : ($m->emisor === 'bot' ? 'bg-amber-500/15 border border-amber-500/30 text-on-surface rounded-tr-xs' : 'bg-primary text-on-primary rounded-tr-xs') }}">
                                <div class="text-[9px] font-black uppercase tracking-wider opacity-70 mb-1">
                                    {{ $esCliente ? 'Cliente' : ($m->emisor === 'bot' ? 'Bot IA' : 'Equipo RestoMaster') }}
                                </div>
                                <p class="whitespace-pre-line leading-relaxed">{{ $m->contenido }}</p>
                                <span class="block text-[9px] font-mono text-right opacity-65 mt-1">{{ $m->created_at?->format('H:i') }}</span>
                            </div>
                        </div>
                    @endforeach
                </div>

                <!-- Respuestas Rápidas + Input -->
                <div class="p-3 bg-surface-container-low border-t border-surface-container-highest space-y-2 shrink-0">
                    <div class="flex gap-1.5 flex-wrap">
                        @foreach(['¡Hola! Ya estamos revisando tu solicitud.', 'Tu pedido ya está en preparación 🍳', '¡Tu mesa está confirmada, te esperamos! 🎉'] as $rapida)
                            <button type="button" wire:click="enviarMensaje('{{ $rapida }}')" class="px-2.5 py-1 rounded-lg bg-surface-container hover:bg-surface-container-high border border-surface-container-highest text-[10px] font-semibold text-on-surface-variant hover:text-on-surface cursor-pointer">
                                {{ $rapida }}
                            </button>
                        @endforeach
                    </div>

                    <form wire:submit.prevent="enviarMensaje" class="flex items-center gap-2">
                        <input
                            type="text"
                            wire:model="mensajeTexto"
                            placeholder="Escribe una respuesta al cliente..."
                            class="flex-1 px-3.5 py-2.5 rounded-xl bg-surface-container border border-surface-container-highest text-xs text-on-surface focus:outline-none focus:ring-2 focus:ring-primary/40"
                        />
                        <button type="submit" class="px-4 py-2.5 rounded-xl bg-primary text-on-primary text-xs font-extrabold shadow-sm hover:brightness-110 flex items-center gap-1 cursor-pointer">
                            <span class="material-symbols-outlined text-[16px]">send</span>
                            <span>Enviar</span>
                        </button>
                    </form>
                </div>
            @else
                <div class="flex-1 flex flex-col items-center justify-center p-8 text-center text-on-surface-variant space-y-2">
                    <span class="material-symbols-outlined text-5xl opacity-30">forum</span>
                    <p class="text-sm font-bold text-on-surface">Selecciona una conversación</p>
                    <p class="text-xs max-w-xs">Aquí podrás atender clientes de WhatsApp y Web en vivo, tomar pedidos directo al POS y confirmar pre-reservaciones en 1 clic.</p>
                </div>
            @endif
        </section>

        <!-- Columna 3: Puente Operativo Rápido (Pedidos & Reservas) -->
        <aside class="lg:col-span-3 border-l border-surface-container-highest bg-surface-container-lowest overflow-y-auto p-3.5 space-y-4">
            @if($activa)
                @php
                    $telPos = $clienteActivo?->telefono ?: ($activa->canal === 'whatsapp' ? $activa->identificador_remoto : '');
                    $urlPos = route('pos', array_filter([
                        'cliente_id' => $clienteActivo?->id,
                        'nombre' => $clienteActivo?->nombre ?: $activa->nombre_contacto,
                        'telefono' => $telPos,
                    ]));
                @endphp

                <!-- Tarjeta 1: Puente Directo a Pedidos / POS -->
                <div class="rounded-2xl bg-surface-container-low border border-surface-container-highest p-3 space-y-2.5">
                    <div class="flex items-center justify-between">
                        <span class="text-[11px] font-black uppercase tracking-wider text-on-surface-variant flex items-center gap-1">
                            <span class="material-symbols-outlined text-[15px] text-primary">point_of_sale</span>
                            Pedidos & POS
                        </span>
                    </div>

                    <a href="{{ $urlPos }}" wire:navigate class="w-full py-2.5 px-3 rounded-xl bg-primary text-on-primary text-xs font-extrabold flex items-center justify-center gap-1.5 shadow-sm hover:brightness-110">
                        <span class="material-symbols-outlined text-[16px]">add_shopping_cart</span>
                        <span>Tomar Pedido en POS</span>
                    </a>

                    @if($pedidosRecientes->isNotEmpty())
                        <div class="space-y-1.5 pt-1">
                            <span class="text-[10px] font-bold text-on-surface-variant">Últimos pedidos:</span>
                            @foreach($pedidosRecientes as $ped)
                                <div class="p-2 rounded-xl bg-surface-container border border-surface-container-highest text-[11px] flex items-center justify-between">
                                    <div>
                                        <p class="font-bold text-on-surface">#{{ $ped->codigo ?? $ped->id }}</p>
                                        <p class="text-[10px] text-on-surface-variant uppercase">{{ $ped->estado }}</p>
                                    </div>
                                    <span class="font-mono font-extrabold text-primary">${{ number_format((float) $ped->total, 0, ',', '.') }}</span>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>

                <!-- Tarjeta 2: Pre-reservaciones y Reservas del Cliente -->
                <div class="rounded-2xl bg-surface-container-low border border-surface-container-highest p-3 space-y-2.5">
                    <div class="flex items-center justify-between">
                        <span class="text-[11px] font-black uppercase tracking-wider text-on-surface-variant flex items-center gap-1">
                            <span class="material-symbols-outlined text-[15px] text-amber-500">event_seat</span>
                            Reservas del Cliente
                        </span>
                        <button type="button" wire:click="$toggle('mostrarFormReserva')" class="text-[10px] font-bold text-primary hover:underline cursor-pointer">
                            + Pre-reserva
                        </button>
                    </div>

                    @if($mostrarFormReserva)
                        <form wire:submit.prevent="crearPreReservaRapida" class="p-2.5 rounded-xl bg-surface-container border border-surface-container-highest space-y-2">
                            <input type="date" wire:model="reservaFecha" class="w-full rounded-lg bg-surface-container-low border border-surface-container-highest px-2 py-1.5 text-xs text-on-surface" />
                            <div class="grid grid-cols-2 gap-1.5">
                                <input type="time" wire:model="reservaHora" class="rounded-lg bg-surface-container-low border border-surface-container-highest px-2 py-1.5 text-xs text-on-surface" />
                                <input type="number" min="1" max="30" wire:model="reservaPersonas" class="rounded-lg bg-surface-container-low border border-surface-container-highest px-2 py-1.5 text-xs text-on-surface" placeholder="Pax" />
                            </div>
                            <button type="submit" class="w-full py-1.5 rounded-lg bg-amber-600 text-white text-xs font-bold cursor-pointer">
                                Guardar Pre-reserva
                            </button>
                        </form>
                    @endif

                    @forelse($reservasCliente as $res)
                        <div class="p-2.5 rounded-xl bg-surface-container border {{ $res->estado === 'solicitada' ? 'border-amber-500/40' : 'border-surface-container-highest' }} space-y-2">
                            <div class="flex items-center justify-between text-xs">
                                <span class="font-extrabold text-on-surface">Reserva #{{ $res->id }}</span>
                                <span class="px-1.5 py-0.5 rounded text-[9px] font-black uppercase {{ $res->estado === 'solicitada' ? 'bg-amber-500/20 text-amber-400' : 'bg-emerald-500/20 text-emerald-400' }}">
                                    {{ $res->estado === 'solicitada' ? 'Pre-reserva' : $res->estado }}
                                </span>
                            </div>
                            <p class="text-[11px] text-on-surface-variant">
                                📅 {{ $res->fecha?->format('d/m/Y') }} · ⏰ {{ substr((string) $res->hora_llegada, 0, 5) }} · 👥 {{ $res->personas }} pax
                            </p>
                            @if($res->estado === 'solicitada')
                                <div class="grid grid-cols-2 gap-1.5 pt-1">
                                    <button type="button" wire:click="confirmarPreReserva({{ $res->id }})" class="py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-500 text-white text-[11px] font-bold cursor-pointer">
                                        ✓ Confirmar
                                    </button>
                                    <button type="button" wire:click="rechazarPreReserva({{ $res->id }})" class="py-1.5 rounded-lg bg-rose-600/20 hover:bg-rose-600/30 text-rose-400 border border-rose-500/30 text-[11px] font-bold cursor-pointer">
                                        ✕ Rechazar
                                    </button>
                                </div>
                            @endif
                        </div>
                    @empty
                        <p class="text-[11px] text-on-surface-variant">Sin pre-reservas o reservas activas.</p>
                    @endforelse
                </div>

                <!-- Tarjeta 3: Estado Habeas Data del Cliente -->
                @if($clienteActivo)
                    <div class="rounded-2xl bg-surface-container-low border border-surface-container-highest p-3 space-y-2">
                        <span class="text-[11px] font-black uppercase tracking-wider text-on-surface-variant flex items-center gap-1">
                            <span class="material-symbols-outlined text-[15px] text-emerald-400">verified_user</span>
                            Habeas Data (Ley 1581)
                        </span>
                        @if($clienteActivo->acepta_tratamiento_datos)
                            <p class="text-[11px] text-emerald-400 font-bold">✓ Autorizado por el cliente</p>
                        @else
                            <p class="text-[11px] text-amber-400">Pendiente de aceptación del cliente.</p>
                            @if(! empty($clienteActivo->telefono))
                                <button type="button" wire:click="enviarSolicitudHabeasData({{ $clienteActivo->id }})" class="w-full py-1.5 rounded-lg bg-amber-500/15 hover:bg-amber-500/25 text-amber-300 border border-amber-500/30 text-[11px] font-bold cursor-pointer">
                                    Enviar solicitud por WhatsApp
                                </button>
                            @endif
                        @endif
                    </div>
                @endif
            @endif
        </aside>
    </div>
</div>
