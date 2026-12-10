<?php

use App\Models\Cliente;
use App\Models\DireccionCliente;
use App\Models\MovimientoPuntos;
use App\Models\VipInvitacion;
use App\Services\ClienteService;
use App\Services\ClubVipService;
use App\Services\FidelizacionService;
use Illuminate\Support\Facades\Auth;
use Livewire\Volt\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    public string $busqueda = '';

    public string $filtroTier = 'todos';

    public bool $filtroAlergias = false;

    public ?int $clienteSeleccionadoId = null;

    public function updatedBusqueda(): void
    {
        $this->resetPage();
    }

    public function updatedFiltroTier(): void
    {
        $this->resetPage();
    }

    public string $pestanaActiva = 'directorio'; // directorio, club_vip

    public string $subPestanaVip = 'elegibles'; // elegibles, pendientes, activos, suspendidos

    public string $motivoRechazo = '';

    public bool $mostrarModalInvitarVip = false;

    public ?int $clienteAInvitarId = null;

    public string $canalInvitacion = 'whatsapp';

    public ?string $urlInvitacionGenerada = null;

    public function setPestana(string $pestana): void
    {
        $this->pestanaActiva = $pestana;
        $this->resetPage();
    }

    public function setSubPestanaVip(string $sub): void
    {
        $this->subPestanaVip = $sub;
        $this->resetPage();
    }

    // Modales
    public bool $mostrarModalNuevo = false;

    public bool $mostrarModalEditar = false;

    public bool $mostrarModalPuntos = false;

    public bool $mostrarModalDireccion = false;

    // Form Nuevo Cliente
    public array $nuevo = [
        'nombre' => '',
        'telefono' => '',
        'email' => '',
        'documento' => '',
        'tier' => 'ocasional',
        'puntos_fidelidad' => 0,
        'alergias' => '',
        'preferencias' => '',
        'notas' => '',
        'direccion' => '',
        'referencia_apto' => '',
        'barrio_ciudad' => 'Medellín',
        'notas_entrega' => '',
        'acepta_tratamiento_datos' => false,
        'autoriza_whatsapp' => true,
        'autoriza_email' => true,
    ];

    // Form Edición
    public array $edicion = [
        'nombre' => '',
        'telefono' => '',
        'email' => '',
        'documento' => '',
        'tier' => 'ocasional',
        'alergias' => '',
        'preferencias' => '',
        'notas' => '',
        'acepta_tratamiento_datos' => false,
        'autoriza_whatsapp' => true,
        'autoriza_email' => true,
    ];

    // Form Ajuste Puntos
    public int $puntosAjuste = 100;

    public string $tipoAjuste = 'suma'; // 'suma' o 'resta'

    public string $motivoAjuste = 'Cortesía de fidelización / Ajuste manual';

    // Form Nueva Dirección
    public array $nuevaDireccion = [
        'etiqueta' => 'Entrega',
        'direccion' => '',
        'referencia_apto' => '',
        'barrio_ciudad' => 'El Poblado, Medellín',
        'telefono_contacto' => '',
        'notas_entrega' => '',
        'es_predeterminada' => false,
    ];

    public function mount(): void
    {
        $primerCliente = Cliente::where('activo', true)->orderByDesc('total_gastado')->first();
        if ($primerCliente) {
            $this->clienteSeleccionadoId = $primerCliente->id;
        }
    }

    public function seleccionarCliente(int $id): void
    {
        $this->clienteSeleccionadoId = $id;
    }

    public function abrirModalNuevo(): void
    {
        $this->nuevo = [
            'nombre' => '',
            'telefono' => '',
            'email' => '',
            'documento' => '',
            'tier' => 'ocasional',
            'puntos_fidelidad' => 0,
            'alergias' => '',
            'preferencias' => '',
            'notas' => '',
            'direccion' => '',
            'referencia_apto' => '',
            'barrio_ciudad' => 'Medellín',
            'notas_entrega' => '',
            'acepta_tratamiento_datos' => false,
            'autoriza_whatsapp' => true,
            'autoriza_email' => true,
        ];
        $this->mostrarModalNuevo = true;
    }

    public function guardarNuevo(): void
    {
        $this->authorize('create', Cliente::class);

        $this->validate([
            'nuevo.nombre' => 'required|string|min:3',
            'nuevo.telefono' => 'nullable|string|max:20',
            'nuevo.email' => 'nullable|email',
            'nuevo.tier' => 'required|in:ocasional,frecuente,vip,regular,gold,black',
        ]);

        // Ley 1581 de 2012: el personal nunca marca autorización en nombre del cliente.
        // El cliente siempre inicia pendiente hasta que acepte desde su WhatsApp.
        $datosCrear = array_merge($this->nuevo, [
            'acepta_tratamiento_datos' => false,
            'autoriza_whatsapp' => false,
            'autoriza_email' => false,
            'canal_autorizacion_datos' => null,
        ]);

        try {
            $cliente = app(ClienteService::class)->crear($datosCrear);
            $this->clienteSeleccionadoId = $cliente->id;
            $this->mostrarModalNuevo = false;

            $mensajeExito = 'Cliente registrado exitosamente.';
            if (! empty($cliente->telefono)) {
                $envio = app(\App\Services\HabeasDataService::class)->enviarSolicitudWhatsApp(
                    $cliente,
                    Auth::user()?->sucursal_id,
                    Auth::user()
                );
                if ($envio['enviado']) {
                    $mensajeExito = 'Cliente registrado. Se envió la solicitud de autorización Habeas Data a su WhatsApp.';
                }
            }

            $this->dispatch('notificacion', ['mensaje' => $mensajeExito, 'tipo' => 'success']);
        } catch (\Exception $e) {
            $this->addError('nuevo.telefono', $e->getMessage());
        }
    }

    public function abrirModalEditar(): void
    {
        if (! $this->clienteSeleccionadoId) {
            return;
        }

        $cliente = Cliente::findOrFail($this->clienteSeleccionadoId);
        $this->edicion = [
            'nombre' => $cliente->nombre,
            'telefono' => $cliente->telefono ?? '',
            'email' => $cliente->email ?? '',
            'documento' => $cliente->documento ?? '',
            'tier' => $cliente->tier,
            'alergias' => $cliente->alergias ?? '',
            'preferencias' => $cliente->preferencias ?? '',
            'notas' => $cliente->notas ?? '',
            'acepta_tratamiento_datos' => (bool) $cliente->acepta_tratamiento_datos,
            'autoriza_whatsapp' => $cliente->autoriza_whatsapp ?? true,
            'autoriza_email' => $cliente->autoriza_email ?? true,
        ];
        $this->mostrarModalEditar = true;
    }

    public function guardarEdicion(): void
    {
        $cliente = Cliente::findOrFail($this->clienteSeleccionadoId);
        $this->authorize('update', $cliente);

        $this->validate([
            'edicion.nombre' => 'required|string|min:3',
            'edicion.telefono' => 'nullable|string|max:20',
            'edicion.email' => 'nullable|email',
            'edicion.tier' => 'required|in:ocasional,frecuente,vip,regular,gold,black',
        ]);

        // Preservar los flags de consentimiento: solo el propio cliente puede modificarlos.
        $datosEditar = array_diff_key($this->edicion, array_flip([
            'acepta_tratamiento_datos',
            'autoriza_whatsapp',
            'autoriza_email',
            'fecha_autorizacion_datos',
            'canal_autorizacion_datos',
        ]));
        $telefonoAntes = $cliente->telefono;

        try {
            $clienteActualizado = app(ClienteService::class)->actualizar($cliente, $datosEditar);
            $this->mostrarModalEditar = false;

            $mensaje = 'Cliente actualizado.';
            if (empty($telefonoAntes) && ! empty($clienteActualizado->telefono) && ! $clienteActualizado->acepta_tratamiento_datos) {
                $envio = app(\App\Services\HabeasDataService::class)->enviarSolicitudWhatsApp(
                    $clienteActualizado,
                    Auth::user()?->sucursal_id,
                    Auth::user()
                );
                if ($envio['enviado']) {
                    $mensaje = 'Cliente actualizado y solicitud Habeas Data enviada a su WhatsApp.';
                }
            }

            $this->dispatch('notificacion', ['mensaje' => $mensaje, 'tipo' => 'success']);
        } catch (\Exception $e) {
            $this->addError('edicion.telefono', $e->getMessage());
        }
    }

    public function enviarSolicitudHabeasData(int $clienteId): void
    {
        $cliente = Cliente::findOrFail($clienteId);
        $this->authorize('update', $cliente);

        $res = app(\App\Services\HabeasDataService::class)->enviarSolicitudWhatsApp(
            $cliente,
            Auth::user()?->sucursal_id,
            Auth::user()
        );

        $this->dispatch('notificacion', [
            'mensaje' => $res['mensaje'],
            'tipo' => $res['enviado'] ? 'success' : 'warning',
        ]);
    }

    public function abrirModalPuntos(): void
    {
        $this->puntosAjuste = 100;
        $this->tipoAjuste = 'suma';
        $this->motivoAjuste = 'Ajuste manual de fidelización';
        $this->mostrarModalPuntos = true;
    }

    public function ejecutarAjustePuntos(): void
    {
        $this->authorize('ajustarPuntos', Cliente::class);

        $this->validate([
            'puntosAjuste' => 'required|integer|min:1|max:100000',
            'tipoAjuste' => 'required|in:suma,resta',
            'motivoAjuste' => 'required|string|min:4',
        ]);

        $cliente = Cliente::findOrFail($this->clienteSeleccionadoId);
        $puntos = $this->tipoAjuste === 'suma' ? $this->puntosAjuste : -$this->puntosAjuste;

        app(FidelizacionService::class)->ajustarPuntos($cliente, $puntos, $this->motivoAjuste, Auth::user());
        $this->mostrarModalPuntos = false;
        $this->dispatch('notificacion', ['mensaje' => 'Puntos actualizados correctamente.', 'tipo' => 'success']);
    }

    public function abrirModalDireccion(): void
    {
        $cliente = Cliente::findOrFail($this->clienteSeleccionadoId);
        $this->nuevaDireccion = [
            'etiqueta' => 'Entrega',
            'direccion' => '',
            'referencia_apto' => '',
            'barrio_ciudad' => 'El Poblado, Medellín',
            'telefono_contacto' => $cliente->telefono,
            'notas_entrega' => '',
            'es_predeterminada' => false,
        ];
        $this->mostrarModalDireccion = true;
    }

    public function guardarDireccion(): void
    {
        $this->validate([
            'nuevaDireccion.direccion' => 'required|string|min:5',
        ]);

        $cliente = Cliente::findOrFail($this->clienteSeleccionadoId);
        $this->authorize('update', $cliente);

        app(ClienteService::class)->agregarDireccion($cliente, $this->nuevaDireccion);
        $this->mostrarModalDireccion = false;
        $this->dispatch('notificacion', ['mensaje' => 'Dirección agregada exitosamente.', 'tipo' => 'success']);
    }

    public function abrirModalInvitarVip(int $clienteId): void
    {
        $this->authorize('invitar', Cliente::class);
        $this->clienteAInvitarId = $clienteId;
        $this->canalInvitacion = 'whatsapp';
        $this->urlInvitacionGenerada = null;
        $this->mostrarModalInvitarVip = true;
    }

    public function enviarInvitacionVip(): void
    {
        $this->authorize('invitar', Cliente::class);
        $cliente = Cliente::findOrFail($this->clienteAInvitarId);

        $invitacion = app(ClubVipService::class)->generarInvitacion($cliente, Auth::user(), $this->canalInvitacion);
        $this->urlInvitacionGenerada = route('vip.registro', ['token' => $invitacion->token_plano]);

        $this->dispatch('notificacion', ['mensaje' => "Invitación generada para {$cliente->nombre}.", 'tipo' => 'success']);
    }

    public function aprobarVip(int $clienteId): void
    {
        $this->authorize('aprobar', Cliente::class);
        $cliente = Cliente::findOrFail($clienteId);

        app(ClubVipService::class)->aprobarVip($cliente, Auth::user());
        $this->dispatch('notificacion', ['mensaje' => "Membresía VIP aprobada para {$cliente->nombre}!", 'tipo' => 'success']);
    }

    public function rechazarVip(int $clienteId, string $motivo): void
    {
        $this->authorize('rechazar', Cliente::class);
        $cliente = Cliente::findOrFail($clienteId);

        app(ClubVipService::class)->rechazarVip($cliente, Auth::user(), $motivo ?: 'No cumple con los criterios de membresía.');
        $this->dispatch('notificacion', ['mensaje' => "Postulación de {$cliente->nombre} rechazada.", 'tipo' => 'info']);
    }

    public function suspenderVip(int $clienteId): void
    {
        $this->authorize('suspender', Cliente::class);
        $cliente = Cliente::findOrFail($clienteId);

        app(ClubVipService::class)->suspenderVip($cliente, Auth::user(), 'Suspendido administrativamente');
        $this->dispatch('notificacion', ['mensaje' => "Membresía VIP de {$cliente->nombre} suspendida.", 'tipo' => 'warning']);
    }

    public function reactivarVip(int $clienteId): void
    {
        $this->authorize('reactivar', Cliente::class);
        $cliente = Cliente::findOrFail($clienteId);

        app(ClubVipService::class)->reactivarVip($cliente, Auth::user());
        $this->dispatch('notificacion', ['mensaje' => "Membresía VIP de {$cliente->nombre} reactivada.", 'tipo' => 'success']);
    }

    public function with(): array
    {
        $query = Cliente::with(['direcciones', 'direccionPredeterminada'])->where('activo', true);

        if ($this->busqueda !== '') {
            $t = trim($this->busqueda);
            $query->where(function ($q) use ($t) {
                $q->where('telefono', 'like', "%{$t}%")
                    ->orWhere('nombre', 'like', "%{$t}%")
                    ->orWhere('documento', 'like', "%{$t}%");
            });
        }

        if ($this->filtroTier !== 'todos') {
            $query->where('tier', $this->filtroTier);
        }

        if ($this->filtroAlergias) {
            $query->whereNotNull('alergias')->where('alergias', '!=', '');
        }

        $clientes = $query->orderByDesc('total_gastado')->paginate(25);

        $clienteSeleccionado = null;
        $historialPuntos = collect();
        $ultimosPedidos = collect();

        if ($this->clienteSeleccionadoId) {
            $clienteSeleccionado = Cliente::with(['direcciones', 'pedidos.items'])->find($this->clienteSeleccionadoId);
            if ($clienteSeleccionado) {
                $historialPuntos = MovimientoPuntos::where('cliente_id', $clienteSeleccionado->id)->latest()->take(6)->get();
                $ultimosPedidos = $clienteSeleccionado->pedidos()->latest()->take(4)->get();
            }
        }

        // Datos Club VIP
        $elegiblesVip = Cliente::where('vip_estado', Cliente::VIP_ESTADO_ELEGIBLE)->orderByDesc('total_gastado')->get();
        $pendientesVip = Cliente::where('vip_estado', Cliente::VIP_ESTADO_PENDIENTE)->latest()->get();
        $activosVip = Cliente::where('vip_estado', Cliente::VIP_ESTADO_ACTIVO)->orderByDesc('total_gastado')->get();
        $suspendidosVip = Cliente::where('vip_estado', Cliente::VIP_ESTADO_SUSPENDIDO)->get();
        $totalElegibles = $elegiblesVip->count();
        $totalPendientes = $pendientesVip->count();

        // KPIs Globales
        $totalRegistrados = Cliente::where('activo', true)->count();
        $totalVip = Cliente::where('vip_estado', Cliente::VIP_ESTADO_ACTIVO)
            ->orWhereIn('tier', [Cliente::TIER_VIP, 'black', 'imperial', 'gold', 'oro'])
            ->count();
        $puntosTotales = (int) Cliente::where('activo', true)->sum('puntos_fidelidad');
        $respaldoCanjesCop = $puntosTotales * 10;

        return [
            'clientes' => $clientes,
            'clienteSeleccionado' => $clienteSeleccionado,
            'historialPuntos' => $historialPuntos,
            'ultimosPedidos' => $ultimosPedidos,
            'totalRegistrados' => $totalRegistrados,
            'totalVip' => $totalVip,
            'puntosTotales' => $puntosTotales,
            'respaldoCanjesCop' => $respaldoCanjesCop,
            'elegiblesVip' => $elegiblesVip,
            'pendientesVip' => $pendientesVip,
            'activosVip' => $activosVip,
            'suspendidosVip' => $suspendidosVip,
            'totalElegibles' => $totalElegibles,
            'totalPendientes' => $totalPendientes,
            'consumoMinimoVip' => app(ClubVipService::class)->obtenerConsumoMinimo(),
        ];
    }
}; ?>

<div class="space-y-6">
    <!-- Header de Módulo y Acciones de Cabecera (Aura Gastro Expressive OS) -->
    <header class="flex flex-col lg:flex-row lg:items-end justify-between gap-4">
        <div>
            <div class="flex items-center gap-2">
                <span class="px-2.5 py-0.5 rounded-full bg-primary-fixed text-on-primary-fixed font-bold text-[11px] uppercase tracking-wider border border-primary-fixed-dim">
                    Módulo Fidelización Haute
                </span>
                <span class="text-on-surface-variant text-xs">•</span>
                <span class="text-xs font-semibold text-secondary flex items-center gap-1">
                    <span class="w-1.5 h-1.5 rounded-full bg-secondary animate-pulse"></span>
                    CLI-01 · Sincronizado Central
                </span>
            </div>
            <h1 class="text-2xl font-extrabold tracking-tight text-on-surface mt-1">
                Clientes & Club Gourmet VIP
            </h1>
            <p class="text-xs text-on-surface-variant max-w-2xl mt-0.5">
                Directorio de comensales frecuentes, preferencias gastronómicas, direcciones delivery y programa de fidelización.
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <!-- Selector de Modo / Pestañas Principales -->
            <div class="inline-flex rounded-2xl bg-surface-container-low p-1 border border-outline-variant/30">
                <button
                    wire:click="setPestana('directorio')"
                    class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl text-xs font-bold transition-all {{ $pestanaActiva === 'directorio' ? 'bg-primary text-on-primary shadow-sm' : 'text-on-surface-variant hover:text-on-surface' }}"
                >
                    <span class="material-symbols-outlined text-[18px]">group</span>
                    <span>Directorio</span>
                </button>
                @can('viewAny', App\Models\Cliente::class)
                    <button
                        wire:click="setPestana('club_vip')"
                        class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl text-xs font-bold transition-all {{ $pestanaActiva === 'club_vip' ? 'bg-amber-500 text-stone-900 shadow-sm' : 'text-on-surface-variant hover:text-on-surface' }}"
                    >
                        <span class="material-symbols-outlined text-[18px]">stars</span>
                        <span>⭐ Club VIP</span>
                        @if($totalPendientes > 0)
                            <span class="px-1.5 py-0.2 rounded-full bg-error text-white text-[10px] font-black animate-pulse">
                                {{ $totalPendientes }}
                            </span>
                        @elseif($totalElegibles > 0)
                            <span class="px-1.5 py-0.2 rounded-full bg-amber-400 text-stone-900 text-[10px] font-bold">
                                {{ $totalElegibles }}
                            </span>
                        @endif
                    </button>
                @endcan
            </div>

            <button
                wire:click="abrirModalNuevo"
                class="inline-flex items-center gap-2 rounded-2xl bg-primary px-5 py-3 text-xs font-black text-on-primary shadow-md shadow-primary/25 hover:bg-primary-container active:scale-95 transition-all"
            >
                <span class="material-symbols-outlined text-[20px]">person_add</span>
                <span>+ Nuevo Comensal</span>
            </button>
        </div>
    </header>

    <!-- 4 Bento Cards de KPIs en Porcelana Luminous y Blanco Puro -->
    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
        <!-- KPI 1: Total Clientes -->
        <div class="rounded-3xl bg-surface-container-lowest p-5 border border-outline-variant/20 shadow-sm flex flex-col justify-between">
            <div class="flex items-start justify-between">
                <span class="text-[11px] font-bold uppercase tracking-wider text-on-surface-variant">Total Comensales</span>
                <div class="w-9 h-9 rounded-xl bg-surface-container-high flex items-center justify-center text-primary">
                    <span class="material-symbols-outlined text-[20px]">group</span>
                </div>
            </div>
            <div class="mt-4 flex items-baseline gap-2">
                <span class="text-3xl font-extrabold tracking-tight text-on-surface">{{ number_format($totalRegistrados) }}</span>
                <span class="inline-flex items-center gap-0.5 px-2 py-0.5 rounded-full bg-secondary/15 text-secondary text-[11px] font-bold">
                    <span class="material-symbols-outlined text-[14px]">arrow_upward</span> Activos
                </span>
            </div>
            <div class="mt-3 pt-2.5 border-t border-outline-variant/15 flex items-center justify-between text-xs text-on-surface-variant">
                <span>Historial en sede</span>
                <span class="text-on-surface font-bold">El Poblado MDE-01</span>
            </div>
        </div>

        <!-- KPI 2: Nivel VIP / Imperial -->
        <div class="rounded-3xl bg-surface-container-lowest p-5 border border-outline-variant/20 shadow-sm flex flex-col justify-between">
            <div class="flex items-start justify-between">
                <span class="text-[11px] font-bold uppercase tracking-wider text-on-surface-variant">Club VIP & Imperial</span>
                <div class="w-9 h-9 rounded-xl bg-primary-fixed flex items-center justify-center text-primary">
                    <span class="material-symbols-outlined text-[20px]">stars</span>
                </div>
            </div>
            <div class="mt-4 flex items-baseline gap-2">
                <span class="text-3xl font-extrabold tracking-tight text-primary">{{ number_format($totalVip) }}</span>
                <span class="text-xs font-semibold text-on-surface-variant">Comensales Elite</span>
            </div>
            <div class="mt-3 pt-2.5 border-t border-outline-variant/15 flex items-center justify-between text-xs text-on-surface-variant">
                <span>Ticket promedio VIP</span>
                <span class="text-secondary font-bold">$180.000+ COP</span>
            </div>
        </div>

        <!-- KPI 3: Puntos de Lealtad Activos -->
        <div class="rounded-3xl bg-surface-container-lowest p-5 border border-outline-variant/20 shadow-sm flex flex-col justify-between">
            <div class="flex items-start justify-between">
                <span class="text-[11px] font-bold uppercase tracking-wider text-on-surface-variant">Puntos en Circulación</span>
                <div class="w-9 h-9 rounded-xl bg-tertiary-fixed flex items-center justify-center text-tertiary">
                    <span class="material-symbols-outlined text-[20px]">loyalty</span>
                </div>
            </div>
            <div class="mt-4 flex items-baseline gap-2">
                <span class="text-3xl font-extrabold tracking-tight text-on-surface">{{ number_format($puntosTotales) }}</span>
                <span class="text-xs font-bold text-tertiary">pts activos</span>
            </div>
            <div class="mt-3 pt-2.5 border-t border-outline-variant/15 flex items-center justify-between text-xs text-on-surface-variant">
                <span>Respaldo en canjes</span>
                <span class="text-on-surface font-bold">$ {{ number_format($respaldoCanjesCop) }} COP</span>
            </div>
        </div>

        <!-- KPI 4: Frecuencia & Retorno -->
        <div class="rounded-3xl bg-surface-container-lowest p-5 border border-outline-variant/20 shadow-sm flex flex-col justify-between">
            <div class="flex items-start justify-between">
                <span class="text-[11px] font-bold uppercase tracking-wider text-on-surface-variant">Tasa de Recompra</span>
                <div class="w-9 h-9 rounded-xl bg-secondary/15 flex items-center justify-center text-secondary">
                    <span class="material-symbols-outlined text-[20px]">repeat</span>
                </div>
            </div>
            <div class="mt-4 flex items-baseline gap-2">
                <span class="text-3xl font-extrabold tracking-tight text-secondary">78.4%</span>
                <span class="inline-flex items-center gap-0.5 px-2 py-0.5 rounded-full bg-secondary/15 text-secondary text-[11px] font-bold">
                    +4.2% mes
                </span>
            </div>
            <div class="mt-3 pt-2.5 border-t border-outline-variant/15 flex items-center justify-between text-xs text-on-surface-variant">
                <span>Ciclo promedio</span>
                <span class="text-on-surface font-bold">Cada 14 días</span>
            </div>
        </div>
    </div>

    @if($pestanaActiva === 'club_vip')
        <!-- ========================================== -->
        <!-- PANTALLA GESTIÓN CLUB VIP EXCLUSIVO        -->
        <!-- ========================================== -->
        <div class="space-y-6">
            <!-- Barra Superior Sub-Pestañas VIP -->
            <div class="bg-surface-container-lowest rounded-3xl p-4 border border-outline-variant/20 shadow-sm flex flex-wrap items-center justify-between gap-3">
                <div class="flex items-center gap-2 overflow-x-auto pb-1 scrollbar-none">
                    <button
                        wire:click="setSubPestanaVip('elegibles')"
                        class="px-4 py-2 rounded-2xl text-xs font-extrabold flex items-center gap-2 transition-all {{ $subPestanaVip === 'elegibles' ? 'bg-amber-500 text-stone-900 shadow-md' : 'bg-surface-container-low text-on-surface-variant hover:text-on-surface' }}"
                    >
                        <span class="material-symbols-outlined text-[18px]">verified</span>
                        <span>Elegibles por Consumo</span>
                        <span class="px-2 py-0.5 rounded-full text-[10px] font-black {{ $subPestanaVip === 'elegibles' ? 'bg-stone-900 text-amber-400' : 'bg-surface-container-high text-on-surface' }}">
                            {{ $totalElegibles }}
                        </span>
                    </button>

                    <button
                        wire:click="setSubPestanaVip('pendientes')"
                        class="px-4 py-2 rounded-2xl text-xs font-extrabold flex items-center gap-2 transition-all {{ $subPestanaVip === 'pendientes' ? 'bg-primary text-on-primary shadow-md' : 'bg-surface-container-low text-on-surface-variant hover:text-on-surface' }}"
                    >
                        <span class="material-symbols-outlined text-[18px]">pending_actions</span>
                        <span>Por Confirmar / Aprobar</span>
                        <span class="px-2 py-0.5 rounded-full text-[10px] font-black {{ $subPestanaVip === 'pendientes' ? 'bg-white text-primary' : 'bg-surface-container-high text-on-surface' }}">
                            {{ $totalPendientes }}
                        </span>
                    </button>

                    <button
                        wire:click="setSubPestanaVip('activos')"
                        class="px-4 py-2 rounded-2xl text-xs font-extrabold flex items-center gap-2 transition-all {{ $subPestanaVip === 'activos' ? 'bg-emerald-600 text-white shadow-md' : 'bg-surface-container-low text-on-surface-variant hover:text-on-surface' }}"
                    >
                        <span class="material-symbols-outlined text-[18px]">stars</span>
                        <span>Membresías Activas</span>
                        <span class="px-2 py-0.5 rounded-full text-[10px] font-black {{ $subPestanaVip === 'activos' ? 'bg-emerald-950 text-emerald-200' : 'bg-surface-container-high text-on-surface' }}">
                            {{ $activosVip->count() }}
                        </span>
                    </button>

                    <button
                        wire:click="setSubPestanaVip('suspendidos')"
                        class="px-4 py-2 rounded-2xl text-xs font-extrabold flex items-center gap-2 transition-all {{ $subPestanaVip === 'suspendidos' ? 'bg-stone-700 text-white shadow-md' : 'bg-surface-container-low text-on-surface-variant hover:text-on-surface' }}"
                    >
                        <span class="material-symbols-outlined text-[18px]">pause_circle</span>
                        <span>Suspendidos</span>
                        <span class="px-2 py-0.5 rounded-full text-[10px] font-black {{ $subPestanaVip === 'suspendidos' ? 'bg-stone-900 text-stone-300' : 'bg-surface-container-high text-on-surface' }}">
                            {{ $suspendidosVip->count() }}
                        </span>
                    </button>
                </div>

                <div class="text-xs font-medium text-on-surface-variant flex items-center gap-1.5">
                    <span class="material-symbols-outlined text-[16px] text-amber-500">info</span>
                    <span>Criterio actual: <strong>$ {{ number_format($consumoMinimoVip) }} COP</strong> en los últimos 60 días</span>
                </div>
            </div>

            <!-- Contenido según Sub-Pestaña VIP -->
            @if($subPestanaVip === 'elegibles')
                <div class="rounded-3xl bg-surface-container-lowest p-6 border border-outline-variant/20 shadow-sm space-y-4">
                    <div class="flex items-center justify-between pb-3 border-b border-outline-variant/15">
                        <div>
                            <h3 class="text-base font-extrabold text-on-surface flex items-center gap-2">
                                <span class="material-symbols-outlined text-amber-500">workspace_premium</span>
                                Comensales Elegibles para Ingresar al Club VIP
                            </h3>
                            <p class="text-xs text-on-surface-variant mt-0.5">
                                Clientes con historial de compra igual o superior a $ {{ number_format($consumoMinimoVip) }} COP en la ventana de 60 días. Invítalos a completar su registro VIP.
                            </p>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                        @forelse($elegiblesVip as $elegible)
                            <div class="rounded-2xl bg-surface-container-low p-4 border border-outline-variant/20 flex flex-col justify-between space-y-4 hover:border-amber-500/40 transition-colors">
                                <div>
                                    <div class="flex items-start justify-between">
                                        <div>
                                            <h4 class="text-sm font-extrabold text-on-surface">{{ $elegible->nombre }}</h4>
                                            <span class="text-xs text-on-surface-variant font-mono">{{ $elegible->telefono }}</span>
                                        </div>
                                        <span class="px-2 py-0.5 rounded-full bg-amber-500/15 text-amber-700 dark:text-amber-400 text-[10px] font-black border border-amber-500/30">
                                            Elegible
                                        </span>
                                    </div>

                                    <div class="mt-3 grid grid-cols-2 gap-2 text-xs bg-surface-container-lowest p-2.5 rounded-xl border border-outline-variant/15">
                                        <div>
                                            <span class="text-[10px] text-on-surface-variant uppercase font-bold block">Consumo 60d</span>
                                            <span class="font-black text-amber-600 dark:text-amber-400 font-mono">$ {{ number_format($elegible->total_gastado) }}</span>
                                        </div>
                                        <div>
                                            <span class="text-[10px] text-on-surface-variant uppercase font-bold block">Visitas</span>
                                            <span class="font-bold text-on-surface">{{ $elegible->visitas_count }} pedidos</span>
                                        </div>
                                    </div>

                                    <div class="mt-2 flex items-center gap-2 text-[11px] text-on-surface-variant">
                                        <span class="flex items-center gap-1 {{ $elegible->autoriza_whatsapp ? 'text-emerald-500 font-bold' : 'text-stone-400' }}">
                                            <span class="material-symbols-outlined text-[14px]">chat</span> WA
                                        </span>
                                        <span>•</span>
                                        <span class="flex items-center gap-1 {{ $elegible->autoriza_email ? 'text-emerald-500 font-bold' : 'text-stone-400' }}">
                                            <span class="material-symbols-outlined text-[14px]">mail</span> Email
                                        </span>
                                    </div>
                                </div>

                                <button
                                    wire:click="abrirModalInvitarVip({{ $elegible->id }})"
                                    class="w-full py-2.5 rounded-xl bg-amber-500 hover:bg-amber-400 text-stone-900 text-xs font-black shadow-sm active:scale-95 transition-all flex items-center justify-center gap-2"
                                >
                                    <span class="material-symbols-outlined text-[18px]">send</span>
                                    <span>Enviar Invitación VIP</span>
                                </button>
                            </div>
                        @empty
                            <div class="col-span-full py-12 text-center text-on-surface-variant">
                                <span class="material-symbols-outlined text-4xl mb-2">person_search</span>
                                <p class="text-xs font-bold text-on-surface">No hay comensales con estatus elegible pendiente de invitar.</p>
                                <p class="text-[11px] mt-0.5">A medida que los clientes superen el consumo mínimo en caja o delivery, se listarán automáticamente aquí.</p>
                            </div>
                        @endforelse
                    </div>
                </div>
            @elseif($subPestanaVip === 'pendientes')
                <div class="rounded-3xl bg-surface-container-lowest p-6 border border-outline-variant/20 shadow-sm space-y-4">
                    <div class="pb-3 border-b border-outline-variant/15">
                        <h3 class="text-base font-extrabold text-on-surface flex items-center gap-2">
                            <span class="material-symbols-outlined text-primary">fact_check</span>
                            Comensales con Registro Completado — Pendientes de Aprobación
                        </h3>
                        <p class="text-xs text-on-surface-variant mt-0.5">
                            Estos comensales recibieron la invitación y completaron su formulario con contraseña y fecha de nacimiento. Revisa sus datos y confirma su membresía.
                        </p>
                    </div>

                    <div class="space-y-3">
                        @forelse($pendientesVip as $pendiente)
                            <div class="p-4 rounded-2xl bg-surface-container-low border border-outline-variant/20 flex flex-col md:flex-row items-start md:items-center justify-between gap-4">
                                <div class="space-y-1">
                                    <div class="flex items-center gap-2">
                                        <h4 class="text-sm font-extrabold text-on-surface">{{ $pendiente->nombre }}</h4>
                                        <span class="px-2 py-0.5 rounded-full bg-primary/15 text-primary text-[10px] font-black border border-primary/30">
                                            Formulario Enviado
                                        </span>
                                    </div>
                                    <div class="flex flex-wrap items-center gap-3 text-xs text-on-surface-variant">
                                        <span class="font-mono">📱 {{ $pendiente->telefono }}</span>
                                        <span>•</span>
                                        <span class="font-mono">✉️ {{ $pendiente->email }}</span>
                                        <span>•</span>
                                        <span>🎂 Cumpleaños: <strong>{{ $pendiente->fecha_nacimiento?->format('d/m/Y') ?? 'No registrada' }}</strong></span>
                                        <span>•</span>
                                        <span>Total: <strong>$ {{ number_format($pendiente->total_gastado) }}</strong></span>
                                    </div>
                                </div>

                                <div class="flex items-center gap-2 w-full md:w-auto">
                                    <button
                                        wire:click="aprobarVip({{ $pendiente->id }})"
                                        class="flex-1 md:flex-initial px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white text-xs font-black active:scale-95 transition-all flex items-center justify-center gap-1.5 shadow-sm"
                                    >
                                        <span class="material-symbols-outlined text-[18px]">verified</span>
                                        <span>Aprobar Membresía VIP</span>
                                    </button>
                                    <button
                                        wire:click="rechazarVip({{ $pendiente->id }}, 'No cumple los requisitos')"
                                        class="px-3 py-2 rounded-xl bg-surface-container-high hover:bg-error/20 text-error text-xs font-bold transition-all flex items-center gap-1"
                                    >
                                        <span class="material-symbols-outlined text-[16px]">close</span>
                                        <span>Rechazar</span>
                                    </button>
                                </div>
                            </div>
                        @empty
                            <div class="py-12 text-center text-on-surface-variant">
                                <span class="material-symbols-outlined text-4xl mb-2">task_alt</span>
                                <p class="text-xs font-bold text-on-surface">No hay postulaciones VIP pendientes de confirmación.</p>
                            </div>
                        @endforelse
                    </div>
                </div>
            @elseif($subPestanaVip === 'activos')
                <div class="rounded-3xl bg-surface-container-lowest p-6 border border-outline-variant/20 shadow-sm space-y-4">
                    <div class="pb-3 border-b border-outline-variant/15 flex items-center justify-between">
                        <div>
                            <h3 class="text-base font-extrabold text-on-surface flex items-center gap-2">
                                <span class="material-symbols-outlined text-emerald-500">stars</span>
                                Padrón Oficial de Miembros VIP Activos ({{ $activosVip->count() }})
                            </h3>
                            <p class="text-xs text-on-surface-variant mt-0.5">
                                Clientes con membresía vigente, acceso a promociones exclusivas y atención preferencial.
                            </p>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                        @forelse($activosVip as $vip)
                            <div class="rounded-2xl bg-surface-container-low p-4 border border-outline-variant/20 space-y-3">
                                <div class="flex items-start justify-between">
                                    <div>
                                        <h4 class="text-sm font-extrabold text-on-surface flex items-center gap-1.5">
                                            {{ $vip->nombre }}
                                            <span class="material-symbols-outlined text-amber-500 text-[18px]">verified</span>
                                        </h4>
                                        <span class="text-xs text-on-surface-variant font-mono">{{ $vip->telefono }}</span>
                                    </div>
                                    <span class="px-2 py-0.5 rounded-full bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 text-[10px] font-black border border-emerald-500/30">
                                        Activo
                                    </span>
                                </div>

                                <div class="grid grid-cols-2 gap-2 text-xs bg-surface-container-lowest p-2.5 rounded-xl border border-outline-variant/15">
                                    <div>
                                        <span class="text-[10px] text-on-surface-variant uppercase font-bold block">Puntos Acumulados</span>
                                        <span class="font-black text-on-surface font-mono">{{ number_format($vip->puntos_fidelidad) }} pts</span>
                                    </div>
                                    <div>
                                        <span class="text-[10px] text-on-surface-variant uppercase font-bold block">Cumpleaños</span>
                                        <span class="font-bold text-on-surface">{{ $vip->fecha_nacimiento?->format('d/m') ?? 'N/D' }}</span>
                                    </div>
                                </div>

                                <div class="pt-2 flex items-center justify-between border-t border-outline-variant/15 text-xs">
                                    <span class="text-[11px] text-on-surface-variant">VIP desde: {{ $vip->vip_desde?->format('d/m/Y') ?? 'N/D' }}</span>
                                    <button
                                        wire:click="suspenderVip({{ $vip->id }})"
                                        class="text-xs font-bold text-error hover:underline flex items-center gap-1"
                                    >
                                        <span class="material-symbols-outlined text-[14px]">pause</span>
                                        Suspender
                                    </button>
                                </div>
                            </div>
                        @empty
                            <div class="col-span-full py-12 text-center text-on-surface-variant">
                                <p class="text-xs font-bold text-on-surface">No hay miembros VIP activos en el momento.</p>
                            </div>
                        @endforelse
                    </div>
                </div>
            @elseif($subPestanaVip === 'suspendidos')
                <div class="rounded-3xl bg-surface-container-lowest p-6 border border-outline-variant/20 shadow-sm space-y-4">
                    <div class="pb-3 border-b border-outline-variant/15">
                        <h3 class="text-base font-extrabold text-on-surface flex items-center gap-2">
                            <span class="material-symbols-outlined text-stone-500">pause_circle</span>
                            Membresías VIP Suspendidas
                        </h3>
                    </div>

                    <div class="space-y-3">
                        @forelse($suspendidosVip as $susp)
                            <div class="p-4 rounded-2xl bg-surface-container-low border border-outline-variant/20 flex items-center justify-between">
                                <div>
                                    <h4 class="text-sm font-extrabold text-on-surface">{{ $susp->nombre }}</h4>
                                    <span class="text-xs text-on-surface-variant font-mono">{{ $susp->telefono }}</span>
                                </div>
                                <button
                                    wire:click="reactivarVip({{ $susp->id }})"
                                    class="px-4 py-2 rounded-xl bg-primary text-on-primary text-xs font-black active:scale-95 transition-all"
                                >
                                    Reactivar Membresía
                                </button>
                            </div>
                        @empty
                            <div class="py-12 text-center text-on-surface-variant">
                                <p class="text-xs font-bold text-on-surface">No hay miembros VIP suspendidos.</p>
                            </div>
                        @endforelse
                    </div>
                </div>
            @endif
        </div>
    @else
        <!-- ========================================== -->
        <!-- PANTALLA DIRECTORIO GENERAL DE COMENSALES  -->
        <!-- ========================================== -->
    <!-- Barra de Búsqueda y Filtros de Segmentación -->
    <div class="bg-surface-container-lowest rounded-3xl p-5 border border-outline-variant/20 shadow-sm space-y-3">
        <div class="flex flex-col md:flex-row items-center gap-3">
            <div class="relative flex-1 w-full">
                <span class="material-symbols-outlined absolute left-4 top-1/2 -translate-y-1/2 text-on-surface-variant text-[22px]">search</span>
                <input
                    type="text"
                    wire:model.live.debounce.250ms="busqueda"
                    class="w-full h-12 pl-12 pr-10 rounded-2xl border border-outline-variant/30 bg-surface-container-low text-xs text-on-surface font-medium placeholder:text-on-surface-variant/70 focus:border-primary focus:ring-0 transition-colors"
                    placeholder="Buscar comensal por Teléfono (+57 3...), Nombre, Cédula / DNI..."
                />
                @if($busqueda)
                    <button wire:click="$set('busqueda', '')" class="absolute right-3 top-1/2 -translate-y-1/2 text-on-surface-variant hover:text-on-surface">
                        <span class="material-symbols-outlined text-[18px]">close</span>
                    </button>
                @endif
            </div>

            <div class="flex items-center gap-2 self-stretch sm:self-auto">
                <button
                    wire:click="$toggle('filtroAlergias')"
                    class="h-12 px-4 rounded-2xl border text-xs font-bold flex items-center gap-1.5 transition-all {{ $filtroAlergias ? 'bg-error/15 border-error/40 text-error' : 'bg-surface-container-low border-outline-variant/30 text-on-surface-variant hover:text-on-surface' }}"
                >
                    <span class="material-symbols-outlined text-[18px]">warning</span>
                    <span>Con Alergias</span>
                </button>
            </div>
        </div>

        <!-- Píldoras de Categoría / Tier -->
        <div class="flex items-center gap-2 overflow-x-auto pb-1 pt-1 scrollbar-none">
            <span class="text-[11px] font-bold uppercase tracking-wider text-on-surface-variant mr-1">Categoría:</span>
            <button
                wire:click="$set('filtroTier', 'todos')"
                class="h-8 px-3 rounded-full text-xs font-bold transition-colors {{ $filtroTier === 'todos' ? 'bg-primary text-on-primary shadow-sm' : 'bg-surface-container-low text-on-surface-variant hover:bg-surface-container-high' }}"
            >
                Todos ({{ $totalRegistrados }})
            </button>
            <button
                wire:click="$set('filtroTier', 'vip')"
                class="h-8 px-3 rounded-full text-xs font-bold flex items-center gap-1.5 transition-colors {{ $filtroTier === 'vip' ? 'bg-primary-fixed text-on-primary-fixed shadow-sm' : 'bg-surface-container-low text-on-surface-variant hover:bg-surface-container-high' }}"
            >
                <span class="material-symbols-outlined text-[14px]">stars</span>
                VIP Club ({{ $totalVip }})
            </button>
            <button
                wire:click="$set('filtroTier', 'frecuente')"
                class="h-8 px-3 rounded-full text-xs font-bold flex items-center gap-1.5 transition-colors {{ $filtroTier === 'frecuente' ? 'bg-secondary text-on-secondary shadow-sm' : 'bg-surface-container-low text-on-surface-variant hover:bg-surface-container-high' }}"
            >
                <span class="material-symbols-outlined text-[14px]">repeat</span>
                Frecuentes
            </button>
            <button
                wire:click="$set('filtroTier', 'ocasional')"
                class="h-8 px-3 rounded-full text-xs font-bold transition-colors {{ $filtroTier === 'ocasional' ? 'bg-surface-container-high text-on-surface border border-outline-variant/40 font-black' : 'bg-surface-container-low text-on-surface-variant hover:bg-surface-container-high' }}"
            >
                Ocasionales
            </button>
        </div>
    </div>

    <!-- Workspace Split: Directorio (7 Cols) & Inspector 360° (5 Cols) -->
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
        <!-- Directorio de Clientes (Left Column - 7 Cols) -->
        <section class="lg:col-span-7 space-y-3">
            <div class="flex items-center justify-between px-1">
                <div class="flex items-center gap-2">
                    <h2 class="text-sm font-extrabold text-on-surface flex items-center gap-2">
                        <span class="material-symbols-outlined text-[18px] text-primary">contacts</span>
                        Directorio Activo ({{ $clientes->count() }})
                    </h2>
                </div>
                <span class="text-[11px] text-on-surface-variant font-medium">Click en tarjeta para ver ficha 360°</span>
            </div>

            <div class="space-y-3">
                @forelse($clientes as $c)
                    @php $badge = $c->badgeTier(); @endphp
                    <div
                        wire:click="seleccionarCliente({{ $c->id }})"
                        class="group p-4 rounded-3xl bg-surface-container-lowest border transition-all duration-200 cursor-pointer relative overflow-hidden shadow-sm hover:shadow-md {{ $clienteSeleccionadoId === $c->id ? 'border-2 border-primary shadow-md shadow-primary/10' : 'border-outline-variant/20 hover:border-outline-variant/40' }}"
                    >
                        @if($clienteSeleccionadoId === $c->id)
                            <div class="absolute left-0 top-0 bottom-0 w-1.5 bg-primary"></div>
                        @endif

                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pl-2">
                            <!-- Identidad del Comensal -->
                            <div class="flex items-start gap-3 min-w-0">
                                <div class="relative shrink-0">
                                    <div class="w-12 h-12 rounded-2xl bg-surface-container-high overflow-hidden flex items-center justify-center text-primary font-black text-sm border border-outline-variant/20">
                                        {{ strtoupper(substr($c->nombre, 0, 2)) }}
                                    </div>
                                    @if($c->esVip())
                                        <div class="absolute -bottom-1 -right-1 w-5 h-5 rounded-full bg-primary flex items-center justify-center text-on-primary text-[10px] shadow-sm">
                                            <span class="material-symbols-outlined text-[13px]">star</span>
                                        </div>
                                    @endif
                                </div>

                                <div class="flex flex-col min-w-0">
                                    <div class="flex items-center gap-2 flex-wrap">
                                        <span class="text-sm font-extrabold text-on-surface truncate">{{ $c->nombre }}</span>
                                        <span class="px-2 py-0.5 rounded-full border text-[10px] font-extrabold {{ $badge['color'] }}">
                                            {{ $badge['label'] }}
                                        </span>
                                    </div>

                                    <div class="flex items-center gap-2 text-xs text-on-surface-variant mt-1 flex-wrap font-medium">
                                        <span class="flex items-center gap-1 text-on-surface font-bold">
                                            <span class="material-symbols-outlined text-[14px] text-primary">call</span>
                                            {{ $c->telefono }}
                                        </span>
                                        @if($c->email)
                                            <span>•</span>
                                            <span class="truncate">{{ $c->email }}</span>
                                        @endif
                                    </div>

                                    @if($c->alergias)
                                        <div class="mt-2 flex items-center gap-1.5 flex-wrap">
                                            <span class="px-2 py-0.5 rounded-lg bg-error/15 text-error text-[10px] font-extrabold flex items-center gap-1 border border-error/30">
                                                <span class="material-symbols-outlined text-[12px]">block</span>
                                                {{ $c->alergias }}
                                            </span>
                                        </div>
                                    @endif
                                </div>
                            </div>

                            <!-- Métricas & Puntos -->
                            <div class="flex items-center justify-between sm:justify-end gap-4 shrink-0 pt-2 sm:pt-0 border-t sm:border-t-0 border-outline-variant/15">
                                <div class="text-left sm:text-right">
                                    <span class="text-[10px] font-bold uppercase tracking-wider text-on-surface-variant block">Consumo</span>
                                    <span class="text-xs font-black text-on-surface font-mono">$ {{ number_format($c->total_gastado) }}</span>
                                    <span class="text-[10px] text-on-surface-variant block">{{ $c->visitas_count }} pedidos</span>
                                </div>

                                <div class="flex flex-col items-end">
                                    <div class="px-2.5 py-1 rounded-xl bg-tertiary-fixed text-on-tertiary-fixed text-right border border-tertiary/20">
                                        <span class="text-[9px] font-bold uppercase block text-tertiary">Puntos</span>
                                        <span class="text-xs font-extrabold font-mono text-on-tertiary-fixed">{{ number_format($c->puntos_fidelidad) }}</span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                @empty
                    <div class="p-12 text-center rounded-3xl bg-surface-container-lowest border border-outline-variant/20">
                        <span class="material-symbols-outlined text-4xl text-on-surface-variant mb-2">person_off</span>
                        <p class="text-xs font-bold text-on-surface">No se encontraron comensales registrados.</p>
                        <p class="text-[11px] text-on-surface-variant mt-0.5">Prueba con otro número telefónico o agrega un nuevo comensal.</p>
                    </div>
                @endforelse

                @if($clientes->hasPages())
                    <div class="pt-4">
                        {{ $clientes->links() }}
                    </div>
                @endif
            </div>
        </section>

        <!-- Inspector 360° de Cliente Seleccionado (Right Column - 5 Cols) -->
        <aside class="lg:col-span-5 sticky top-20 space-y-4">
            @if($clienteSeleccionado)
                <div class="rounded-3xl bg-surface-container-lowest p-6 border border-outline-variant/20 shadow-sm space-y-5">
                    <!-- Cabecera de la Ficha -->
                    <div class="flex items-start justify-between pb-4 border-b border-outline-variant/15">
                        <div class="flex items-center gap-3">
                            <div class="w-14 h-14 rounded-2xl bg-primary-fixed text-on-primary-fixed flex items-center justify-center font-black text-lg border border-primary-fixed-dim">
                                {{ strtoupper(substr($clienteSeleccionado->nombre, 0, 2)) }}
                            </div>
                            <div>
                                <h3 class="text-base font-extrabold text-on-surface">{{ $clienteSeleccionado->nombre }}</h3>
                                <p class="text-xs text-on-surface-variant font-medium">{{ $clienteSeleccionado->documento ?? 'Sin documento registrado' }}</p>
                                <span class="inline-block mt-1 px-2.5 py-0.5 rounded-full text-[10px] font-extrabold {{ $clienteSeleccionado->badgeTier()['color'] }}">
                                    {{ $clienteSeleccionado->badgeTier()['label'] }}
                                </span>
                            </div>
                        </div>

                        <div class="flex items-center gap-1">
                            <button
                                wire:click="abrirModalEditar"
                                class="p-2 rounded-xl bg-surface-container-low hover:bg-surface-container-high text-on-surface transition-colors"
                                title="Editar datos"
                            >
                                <span class="material-symbols-outlined text-[18px]">edit</span>
                            </button>
                        </div>
                    </div>

                    <!-- Datos Rápidos de Contacto -->
                    <div class="grid grid-cols-2 gap-3 bg-surface-container-low p-3.5 rounded-2xl text-xs">
                        <div>
                            <span class="text-[10px] font-bold text-on-surface-variant uppercase tracking-wider block">Teléfono / WhatsApp</span>
                            <a href="tel:{{ $clienteSeleccionado->telefono }}" class="font-extrabold text-secondary hover:underline flex items-center gap-1 mt-0.5">
                                <span class="material-symbols-outlined text-[14px]">call</span>
                                {{ $clienteSeleccionado->telefono }}
                            </a>
                        </div>
                        <div>
                            <span class="text-[10px] font-bold text-on-surface-variant uppercase tracking-wider block">Total Invertido</span>
                            <span class="font-black text-on-surface font-mono mt-0.5 block">
                                $ {{ number_format($clienteSeleccionado->total_gastado) }} COP
                            </span>
                        </div>
                    </div>

                    <!-- Puntos de Fidelización y Botón de Ajuste -->
                    <div class="rounded-2xl bg-surface-container-lowest p-4 border border-outline-variant/30 flex items-center justify-between">
                        <div>
                            <span class="text-[10px] font-bold uppercase tracking-wider text-tertiary block">Saldo de Fidelización</span>
                            <div class="flex items-baseline gap-1.5 mt-0.5">
                                <span class="text-2xl font-black text-on-surface font-mono">{{ number_format($clienteSeleccionado->puntos_fidelidad) }}</span>
                                <span class="text-xs font-bold text-tertiary">pts</span>
                            </div>
                            <span class="text-[11px] text-on-surface-variant">Equivale a $ {{ number_format($clienteSeleccionado->puntos_fidelidad * 10) }} COP en descuento</span>
                        </div>
                        <button
                            wire:click="abrirModalPuntos"
                            class="px-3 py-2 rounded-xl bg-tertiary-fixed text-on-tertiary-fixed text-xs font-extrabold hover:bg-tertiary/20 active:scale-95 transition-all flex items-center gap-1 border border-tertiary/20"
                        >
                            <span class="material-symbols-outlined text-[16px]">tune</span>
                            Ajustar
                        </button>
                    </div>

                    <!-- Alergias y Preferencias Culinarias -->
                    @if($clienteSeleccionado->alergias || $clienteSeleccionado->preferencias)
                        <div class="space-y-2">
                            <span class="text-[11px] font-bold uppercase tracking-wider text-on-surface-variant block">Perfil Gastronómico</span>
                            @if($clienteSeleccionado->alergias)
                                <div class="p-3 rounded-xl bg-error/10 border border-error/25 text-xs text-error flex items-start gap-2">
                                    <span class="material-symbols-outlined text-[16px] mt-0.5">block</span>
                                    <div>
                                        <span class="font-extrabold block">Alergias Críticas:</span>
                                        <span>{{ $clienteSeleccionado->alergias }}</span>
                                    </div>
                                </div>
                            @endif
                            @if($clienteSeleccionado->preferencias)
                                <div class="p-3 rounded-xl bg-surface-container-low border border-outline-variant/20 text-xs text-on-surface flex items-start gap-2">
                                    <span class="material-symbols-outlined text-[16px] text-secondary mt-0.5">favorite</span>
                                    <div>
                                        <span class="font-bold text-on-surface-variant block">Preferencias de mesa:</span>
                                        <span>{{ $clienteSeleccionado->preferencias }}</span>
                                    </div>
                                </div>
                            @endif
                        </div>
                    @endif

                    <!-- Direcciones Guardadas (Delivery) -->
                    <div class="space-y-2">
                        <div class="flex items-center justify-between">
                            <span class="text-[11px] font-bold uppercase tracking-wider text-on-surface-variant">
                                Direcciones de Entrega ({{ $clienteSeleccionado->direcciones->count() }})
                            </span>
                            <button
                                wire:click="abrirModalDireccion"
                                class="text-xs font-bold text-primary hover:underline flex items-center gap-1"
                            >
                                <span class="material-symbols-outlined text-[14px]">add_location_alt</span>
                                + Agregar
                            </button>
                        </div>

                        <div class="space-y-2">
                            @forelse($clienteSeleccionado->direcciones as $dir)
                                <div class="p-3 rounded-2xl bg-surface-container-low border border-outline-variant/20 text-xs space-y-1">
                                    <div class="flex items-center justify-between">
                                        <span class="font-extrabold text-on-surface flex items-center gap-1.5">
                                            <span class="material-symbols-outlined text-[16px] text-primary">home_pin</span>
                                            {{ $dir->etiqueta }}
                                        </span>
                                        @if($dir->es_predeterminada)
                                            <span class="px-2 py-0.5 rounded-full bg-secondary/15 text-secondary text-[10px] font-extrabold border border-secondary/30">
                                                Principal
                                            </span>
                                        @endif
                                    </div>
                                    <p class="font-medium text-on-surface">{{ $dir->direccion }}</p>
                                    @if($dir->referencia_apto)
                                        <p class="text-on-surface-variant text-[11px]">{{ $dir->referencia_apto }} · {{ $dir->barrio_ciudad }}</p>
                                    @endif
                                    @if($dir->notas_entrega)
                                        <p class="text-[10px] text-tertiary italic">Nota: {{ $dir->notas_entrega }}</p>
                                    @endif
                                </div>
                            @empty
                                <div class="p-4 rounded-2xl bg-surface-container-low text-center text-xs text-on-surface-variant">
                                    Sin direcciones registradas para entrega a domicilio.
                                </div>
                            @endforelse
                        </div>
                    </div>

                    <!-- Últimos Pedidos -->
                    <div class="space-y-2 pt-2 border-t border-outline-variant/15">
                        <span class="text-[11px] font-bold uppercase tracking-wider text-on-surface-variant block">Historial Reciente</span>
                        <div class="space-y-1.5">
                            @forelse($ultimosPedidos as $p)
                                <div class="flex items-center justify-between p-2.5 rounded-xl bg-surface-container-low text-xs">
                                    <div class="flex items-center gap-2">
                                        <span class="px-1.5 py-0.5 rounded bg-surface-container-high text-[10px] font-mono font-bold text-on-surface">
                                            #{{ $p->codigo }}
                                        </span>
                                        <span class="capitalize text-on-surface font-semibold">{{ $p->tipo }}</span>
                                    </div>
                                    <div class="text-right">
                                        <span class="font-black text-on-surface font-mono">$ {{ number_format($p->total) }}</span>
                                        <span class="text-[10px] text-on-surface-variant block">{{ $p->created_at->format('d/m H:i') }}</span>
                                    </div>
                                </div>
                            @empty
                                <p class="text-xs text-on-surface-variant">Sin pedidos recientes.</p>
                            @endforelse
                        </div>
                    </div>
                </div>
            @else
                <div class="rounded-3xl bg-surface-container-lowest p-12 text-center border border-outline-variant/20">
                    <span class="material-symbols-outlined text-4xl text-on-surface-variant mb-2">badge</span>
                    <p class="text-xs font-bold text-on-surface">Selecciona un comensal</p>
                    <p class="text-[11px] text-on-surface-variant mt-0.5">Elige cualquier cliente del directorio para ver su ficha 360°.</p>
                </div>
            @endif
        </aside>
    </div>
    @endif

    <!-- Modal: Invitar al Club VIP -->
    @if($mostrarModalInvitarVip)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-scrim/40 backdrop-blur-sm p-4">
            <div class="w-full max-w-md rounded-3xl bg-surface-container-lowest p-6 shadow-2xl border border-outline-variant/20 space-y-4">
                <div class="flex items-center justify-between border-b border-outline-variant/15 pb-3">
                    <div class="flex items-center gap-2">
                        <span class="material-symbols-outlined text-[24px] text-amber-500">mail</span>
                        <h3 class="text-base font-extrabold text-on-surface">Invitar al Club VIP</h3>
                    </div>
                    <button wire:click="$set('mostrarModalInvitarVip', false)" class="text-on-surface-variant hover:text-on-surface">
                        <span class="material-symbols-outlined text-[20px]">close</span>
                    </button>
                </div>

                @if($urlInvitacionGenerada)
                    <div class="p-4 rounded-2xl bg-emerald-500/10 border border-emerald-500/30 text-xs space-y-3">
                        <div class="flex items-center gap-2 text-emerald-600 font-extrabold">
                            <span class="material-symbols-outlined text-[20px]">check_circle</span>
                            <span>¡Invitación VIP generada exitosamente!</span>
                        </div>
                        <p class="text-on-surface-variant">
                            Comparte este enlace exclusivo de registro con el comensal. Válido por 7 días:
                        </p>
                        <div class="p-2.5 rounded-xl bg-surface-container-low font-mono text-[11px] text-primary break-all border border-outline-variant/20 select-all">
                            {{ $urlInvitacionGenerada }}
                        </div>
                    </div>
                @else
                    <div class="space-y-3 text-xs">
                        <p class="text-on-surface-variant">
                            Se creará un pase digital de acceso para que el cliente ingrese su contraseña personal y fecha de nacimiento.
                        </p>

                        <div>
                            <label class="font-bold text-on-surface-variant block mb-1">Canal de Notificación:</label>
                            <div class="grid grid-cols-2 gap-2">
                                <button
                                    type="button"
                                    wire:click="$set('canalInvitacion', 'whatsapp')"
                                    class="p-2.5 rounded-xl border text-xs font-bold flex items-center justify-center gap-1.5 transition-all {{ $canalInvitacion === 'whatsapp' ? 'bg-emerald-500 text-stone-900 border-emerald-400 font-black' : 'bg-surface-container-low border-outline-variant/30 text-on-surface-variant' }}"
                                >
                                    <span class="material-symbols-outlined text-[18px]">chat</span>
                                    <span>WhatsApp</span>
                                </button>
                                <button
                                    type="button"
                                    wire:click="$set('canalInvitacion', 'email')"
                                    class="p-2.5 rounded-xl border text-xs font-bold flex items-center justify-center gap-1.5 transition-all {{ $canalInvitacion === 'email' ? 'bg-primary text-white border-primary font-black' : 'bg-surface-container-low border-outline-variant/30 text-on-surface-variant' }}"
                                >
                                    <span class="material-symbols-outlined text-[18px]">mail</span>
                                    <span>Correo Electrónico</span>
                                </button>
                            </div>
                        </div>

                        <button
                            wire:click="enviarInvitacionVip"
                            class="w-full py-3 rounded-2xl bg-amber-500 hover:bg-amber-400 text-stone-900 text-xs font-black shadow-md shadow-amber-500/25 active:scale-95 transition-all flex items-center justify-center gap-2 mt-4"
                        >
                            <span class="material-symbols-outlined text-[18px]">send</span>
                            <span>Generar & Despachar Invitación</span>
                        </button>
                    </div>
                @endif
            </div>
        </div>
    @endif

    <!-- Modal: Nuevo Comensal -->
    @if($mostrarModalNuevo)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-scrim/40 backdrop-blur-sm p-4">
            <div class="w-full max-w-lg rounded-3xl bg-surface-container-lowest p-6 shadow-2xl border border-outline-variant/20 max-h-[90vh] overflow-y-auto">
                <div class="flex items-center justify-between border-b border-outline-variant/15 pb-3">
                    <div class="flex items-center gap-2">
                        <span class="material-symbols-outlined text-[24px] text-primary">person_add</span>
                        <h3 class="text-base font-extrabold text-on-surface">Registrar Nuevo Comensal</h3>
                    </div>
                    <button wire:click="$set('mostrarModalNuevo', false)" class="text-on-surface-variant hover:text-on-surface">
                        <span class="material-symbols-outlined text-[20px]">close</span>
                    </button>
                </div>

                <div class="mt-4 space-y-3.5">
                    <div>
                        <label class="text-xs font-bold text-on-surface-variant">Nombre completo *:</label>
                        <input type="text" wire:model="nuevo.nombre" class="mt-1 w-full rounded-xl border border-outline-variant/30 bg-surface-container-low p-2.5 text-xs text-on-surface focus:border-primary focus:ring-0" placeholder="Ej: Roberto Santander" />
                        @error('nuevo.nombre') <span class="text-xs text-error font-bold mt-1 block">{{ $message }}</span> @enderror
                    </div>

                    <div class="grid grid-cols-2 gap-2">
                        <div>
                            <label class="text-xs font-bold text-on-surface-variant">Teléfono / WhatsApp *:</label>
                            <input type="text" wire:model="nuevo.telefono" class="mt-1 w-full rounded-xl border border-outline-variant/30 bg-surface-container-low p-2 text-xs text-on-surface focus:border-primary focus:ring-0" placeholder="+57 300 000 0000" />
                            @error('nuevo.telefono') <span class="text-xs text-error font-bold mt-1 block">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="text-xs font-bold text-on-surface-variant">Documento (CC / DNI):</label>
                            <input type="text" wire:model="nuevo.documento" class="mt-1 w-full rounded-xl border border-outline-variant/30 bg-surface-container-low p-2 text-xs text-on-surface focus:border-primary focus:ring-0" placeholder="CC 71.294.019" />
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-2">
                        <div>
                            <label class="text-xs font-bold text-on-surface-variant">Email:</label>
                            <input type="email" wire:model="nuevo.email" class="mt-1 w-full rounded-xl border border-outline-variant/30 bg-surface-container-low p-2 text-xs text-on-surface focus:border-primary focus:ring-0" placeholder="cliente@correo.com" />
                        </div>
                        <div>
                            <label class="text-xs font-bold text-on-surface-variant">Nivel / Tier VIP:</label>
                            <select wire:model="nuevo.tier" class="mt-1 w-full rounded-xl border border-outline-variant/30 bg-surface-container-low px-2.5 py-2 text-xs font-bold text-on-surface focus:border-primary focus:ring-0">
                                <option value="ocasional">Ocasional (1 visita / sin registrar)</option>
                                <option value="frecuente">Frecuente (Visitas recurrentes)</option>
                                <option value="vip">VIP Club (Fidelizado / Créditos)</option>
                            </select>
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-2">
                        <div>
                            <label class="text-xs font-bold text-error">Alergias Alimentarias:</label>
                            <input type="text" wire:model="nuevo.alergias" class="mt-1 w-full rounded-xl border border-error/30 bg-error/5 p-2 text-xs text-on-surface focus:border-error focus:ring-0" placeholder="Ej: Sin nuez moscada, sin sésamo" />
                        </div>
                        <div>
                            <label class="text-xs font-bold text-on-surface-variant">Preferencias:</label>
                            <input type="text" wire:model="nuevo.preferencias" class="mt-1 w-full rounded-xl border border-outline-variant/30 bg-surface-container-low p-2 text-xs text-on-surface focus:border-primary focus:ring-0" placeholder="Ej: Wagyu 3/4, vino blanco" />
                        </div>
                    </div>

                    <!-- Dirección Inicial (Opcional) -->
                    <div class="pt-2 border-t border-outline-variant/15 space-y-2">
                        <span class="text-xs font-bold text-primary block">Dirección de Entrega Inicial (Opcional):</span>
                        <div class="grid grid-cols-3 gap-2">
                            <div class="col-span-2">
                                <input type="text" wire:model="nuevo.direccion" class="w-full rounded-xl border border-outline-variant/30 bg-surface-container-low p-2 text-xs text-on-surface focus:border-primary focus:ring-0" placeholder="Dirección: Cra 43A # 1Sur-150" />
                            </div>
                            <div>
                                <input type="text" wire:model="nuevo.referencia_apto" class="w-full rounded-xl border border-outline-variant/30 bg-surface-container-low p-2 text-xs text-on-surface focus:border-primary focus:ring-0" placeholder="Apto / Torre" />
                            </div>
                        </div>
                    </div>

                    <!-- Aviso Legal Habeas Data (Ley 1581 — Consentimiento exclusivo del cliente vía WhatsApp) -->
                    <div class="pt-2 border-t border-outline-variant/15">
                        <div class="rounded-xl bg-surface-container-low border border-outline-variant/20 p-3 text-[11px] text-on-surface-variant space-y-1">
                            <span class="font-bold text-on-surface flex items-center gap-1">
                                <span class="material-symbols-outlined text-[15px] text-primary">chat</span>
                                Autorización Habeas Data vía WhatsApp
                            </span>
                            <p class="leading-relaxed">
                                Al guardar con número de WhatsApp, RestoMaster enviará automáticamente una solicitud para que <strong>el cliente</strong> acepte los términos (Ley 1581 de 2012) desde su celular.
                            </p>
                        </div>
                    </div>
                </div>

                <div class="mt-6 grid grid-cols-2 gap-2">
                    <button wire:click="$set('mostrarModalNuevo', false)" class="rounded-2xl border border-outline-variant/30 bg-surface-container-high py-3 text-xs font-extrabold text-on-surface-variant hover:text-on-surface">
                        Cancelar
                    </button>
                    <button wire:click="guardarNuevo" class="rounded-2xl bg-primary py-3 text-xs font-black text-on-primary shadow-md hover:bg-primary-container">
                        ✓ Guardar Comensal
                    </button>
                </div>
            </div>
        </div>
    @endif

    <!-- Modal: Editar Comensal -->
    @if($mostrarModalEditar)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-scrim/40 backdrop-blur-sm p-4">
            <div class="w-full max-w-md rounded-3xl bg-surface-container-lowest p-6 shadow-2xl border border-outline-variant/20">
                <div class="flex items-center justify-between border-b border-outline-variant/15 pb-3">
                    <div class="flex items-center gap-2">
                        <span class="material-symbols-outlined text-[24px] text-primary">edit</span>
                        <h3 class="text-base font-extrabold text-on-surface">Editar Ficha Comensal</h3>
                    </div>
                    <button wire:click="$set('mostrarModalEditar', false)" class="text-on-surface-variant hover:text-on-surface">
                        <span class="material-symbols-outlined text-[20px]">close</span>
                    </button>
                </div>

                <div class="mt-4 space-y-3">
                    <div>
                        <label class="text-xs font-bold text-on-surface-variant">Nombre completo:</label>
                        <input type="text" wire:model="edicion.nombre" class="mt-1 w-full rounded-xl border border-outline-variant/30 bg-surface-container-low p-2.5 text-xs text-on-surface" />
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <div>
                            <label class="text-xs font-bold text-on-surface-variant">Teléfono:</label>
                            <input type="text" wire:model="edicion.telefono" class="mt-1 w-full rounded-xl border border-outline-variant/30 bg-surface-container-low p-2 text-xs text-on-surface" />
                        </div>
                        <div>
                            <label class="text-xs font-bold text-on-surface-variant">Nivel VIP:</label>
                            <select wire:model="edicion.tier" class="mt-1 w-full rounded-xl border border-outline-variant/30 bg-surface-container-low px-2 py-2 text-xs font-bold text-on-surface">
                                <option value="ocasional">Ocasional</option>
                                <option value="frecuente">Frecuente</option>
                                <option value="vip">VIP Club</option>
                            </select>
                        </div>
                    </div>
                    <div>
                        <label class="text-xs font-bold text-error">Alergias:</label>
                        <input type="text" wire:model="edicion.alergias" class="mt-1 w-full rounded-xl border border-error/30 bg-error/5 p-2 text-xs text-on-surface" />
                    </div>
                    <div>
                        <label class="text-xs font-bold text-on-surface-variant">Preferencias:</label>
                        <input type="text" wire:model="edicion.preferencias" class="mt-1 w-full rounded-xl border border-outline-variant/30 bg-surface-container-low p-2 text-xs text-on-surface" />
                    </div>

                    <!-- Estado de Consentimiento Habeas Data (Solo lectura — autorizado por el cliente) -->
                    <div class="pt-2 border-t border-outline-variant/15 space-y-2">
                        <span class="text-xs font-bold text-on-surface flex items-center gap-1">
                            <span class="material-symbols-outlined text-[16px] text-primary">verified_user</span>
                            Estado Habeas Data (Ley 1581)
                        </span>
                        @if(! empty($edicion['acepta_tratamiento_datos']))
                            <div class="rounded-xl bg-emerald-500/10 border border-emerald-500/30 p-2.5 text-[11px] text-emerald-400 font-semibold flex items-center gap-1.5">
                                <span class="material-symbols-outlined text-[16px]">check_circle</span>
                                Autorizado directamente por el cliente.
                            </div>
                        @else
                            <div class="rounded-xl bg-amber-500/10 border border-amber-500/30 p-2.5 text-[11px] text-amber-300 flex items-center justify-between gap-2">
                                <span>Pendiente de aceptación por el cliente.</span>
                                @if(! empty($edicion['telefono']) && $clienteSeleccionadoId)
                                    <button
                                        type="button"
                                        wire:click="enviarSolicitudHabeasData({{ $clienteSeleccionadoId }})"
                                        class="px-2.5 py-1 rounded-lg bg-amber-500/20 hover:bg-amber-500/30 text-amber-200 font-bold text-[10px] whitespace-nowrap cursor-pointer"
                                    >
                                        Enviar por WhatsApp
                                    </button>
                                @endif
                            </div>
                        @endif
                    </div>
                </div>

                <div class="mt-6 grid grid-cols-2 gap-2">
                    <button wire:click="$set('mostrarModalEditar', false)" class="rounded-2xl border border-outline-variant/30 bg-surface-container-high py-3 text-xs font-extrabold text-on-surface-variant">
                        Cancelar
                    </button>
                    <button wire:click="guardarEdicion" class="rounded-2xl bg-primary py-3 text-xs font-black text-on-primary shadow-md">
                        ✓ Guardar Cambios
                    </button>
                </div>
            </div>
        </div>
    @endif

    <!-- Modal: Ajuste Manual de Puntos -->
    @if($mostrarModalPuntos)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-scrim/40 backdrop-blur-sm p-4">
            <div class="w-full max-w-sm rounded-3xl bg-surface-container-lowest p-6 shadow-2xl border border-outline-variant/20">
                <div class="flex items-center justify-between border-b border-outline-variant/15 pb-3">
                    <div class="flex items-center gap-2">
                        <span class="material-symbols-outlined text-[24px] text-tertiary">tune</span>
                        <h3 class="text-base font-extrabold text-on-surface">Ajustar Puntos</h3>
                    </div>
                    <button wire:click="$set('mostrarModalPuntos', false)" class="text-on-surface-variant hover:text-on-surface">
                        <span class="material-symbols-outlined text-[20px]">close</span>
                    </button>
                </div>

                <div class="mt-4 space-y-3">
                    <div class="grid grid-cols-2 gap-2">
                        <button
                            type="button"
                            wire:click="$set('tipoAjuste', 'suma')"
                            class="py-2.5 rounded-xl text-xs font-bold transition-all {{ $tipoAjuste === 'suma' ? 'bg-secondary text-on-secondary shadow' : 'bg-surface-container-high text-on-surface-variant' }}"
                        >
                            + Acreditar
                        </button>
                        <button
                            type="button"
                            wire:click="$set('tipoAjuste', 'resta')"
                            class="py-2.5 rounded-xl text-xs font-bold transition-all {{ $tipoAjuste === 'resta' ? 'bg-error text-on-error shadow' : 'bg-surface-container-high text-on-surface-variant' }}"
                        >
                            - Debitar
                        </button>
                    </div>

                    <div>
                        <label class="text-xs font-bold text-on-surface-variant">Cantidad de Puntos:</label>
                        <input type="text" inputmode="decimal" data-miles data-decimales="0" wire:model="puntosAjuste" min="1" class="mt-1 w-full rounded-xl border border-outline-variant/30 bg-surface-container-low p-2.5 text-base font-bold text-on-surface font-mono" />
                    </div>

                    <div>
                        <label class="text-xs font-bold text-on-surface-variant">Motivo / Justificación:</label>
                        <input type="text" wire:model="motivoAjuste" class="mt-1 w-full rounded-xl border border-outline-variant/30 bg-surface-container-low p-2 text-xs text-on-surface" placeholder="Ej: Cortesía aniversario comensal" />
                    </div>
                </div>

                <div class="mt-6 grid grid-cols-2 gap-2">
                    <button wire:click="$set('mostrarModalPuntos', false)" class="rounded-2xl border border-outline-variant/30 bg-surface-container-high py-3 text-xs font-extrabold text-on-surface-variant">
                        Cancelar
                    </button>
                    <button wire:click="ejecutarAjustePuntos" class="rounded-2xl bg-tertiary py-3 text-xs font-black text-on-tertiary shadow-md">
                        ✓ Confirmar Ajuste
                    </button>
                </div>
            </div>
        </div>
    @endif

    <!-- Modal: Nueva Dirección de Entrega -->
    @if($mostrarModalDireccion)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-scrim/40 backdrop-blur-sm p-4">
            <div class="w-full max-w-md rounded-3xl bg-surface-container-lowest p-6 shadow-2xl border border-outline-variant/20">
                <div class="flex items-center justify-between border-b border-outline-variant/15 pb-3">
                    <div class="flex items-center gap-2">
                        <span class="material-symbols-outlined text-[24px] text-primary">add_location_alt</span>
                        <h3 class="text-base font-extrabold text-on-surface">Agregar Dirección Delivery</h3>
                    </div>
                    <button wire:click="$set('mostrarModalDireccion', false)" class="text-on-surface-variant hover:text-on-surface">
                        <span class="material-symbols-outlined text-[20px]">close</span>
                    </button>
                </div>

                <div class="mt-4 space-y-3">
                    <div>
                        <label class="text-xs font-bold text-on-surface-variant">Etiqueta:</label>
                        <input type="text" wire:model="nuevaDireccion.etiqueta" class="mt-1 w-full rounded-xl border border-outline-variant/30 bg-surface-container-low p-2 text-xs text-on-surface" placeholder="Casa, Oficina, Apartamento..." />
                    </div>
                    <div>
                        <label class="text-xs font-bold text-on-surface-variant">Dirección completa *:</label>
                        <input type="text" wire:model="nuevaDireccion.direccion" class="mt-1 w-full rounded-xl border border-outline-variant/30 bg-surface-container-low p-2 text-xs text-on-surface" placeholder="Ej: Cra 43A # 1Sur-150" />
                        @error('nuevaDireccion.direccion') <span class="text-xs text-error font-bold mt-1 block">{{ $message }}</span> @enderror
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <div>
                            <label class="text-xs font-bold text-on-surface-variant">Apto / Torre / Ref:</label>
                            <input type="text" wire:model="nuevaDireccion.referencia_apto" class="mt-1 w-full rounded-xl border border-outline-variant/30 bg-surface-container-low p-2 text-xs text-on-surface" placeholder="Torre 2, Apto 501" />
                        </div>
                        <div>
                            <label class="text-xs font-bold text-on-surface-variant">Barrio / Ciudad:</label>
                            <input type="text" wire:model="nuevaDireccion.barrio_ciudad" class="mt-1 w-full rounded-xl border border-outline-variant/30 bg-surface-container-low p-2 text-xs text-on-surface" placeholder="El Poblado, Medellín" />
                        </div>
                    </div>
                    <div>
                        <label class="text-xs font-bold text-on-surface-variant">Notas para el motorizado:</label>
                        <input type="text" wire:model="nuevaDireccion.notas_entrega" class="mt-1 w-full rounded-xl border border-outline-variant/30 bg-surface-container-low p-2 text-xs text-on-surface" placeholder="Dejar en portería, avisar por citófono" />
                    </div>
                </div>

                <div class="mt-6 grid grid-cols-2 gap-2">
                    <button wire:click="$set('mostrarModalDireccion', false)" class="rounded-2xl border border-outline-variant/30 bg-surface-container-high py-3 text-xs font-extrabold text-on-surface-variant">
                        Cancelar
                    </button>
                    <button wire:click="guardarDireccion" class="rounded-2xl bg-primary py-3 text-xs font-black text-on-primary shadow-md">
                        ✓ Guardar Dirección
                    </button>
                </div>
            </div>
        </div>
    @endif
</div>
