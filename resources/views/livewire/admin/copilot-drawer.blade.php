<?php

use App\Services\Ai\AdminTools\AdminAiBatchImportService;
use App\Services\Ai\AdminTools\AdminAiBriefingService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\On;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

new class () extends Component {
    use WithFileUploads;

    public bool $abierto = false;

    public string $input = '';

    public bool $procesando = false;

    public array $mensajes = [];

    /** @var array<string, array<string, mixed>> */
    public array $borradoresEdicion = [];

    /** @var array<string, mixed> */
    public array $perfilRol = [];

    /** @var array<string, mixed> */
    public array $briefing = [];

    public bool $mostrarBriefing = false;

    public bool $mostrarImportadorLote = false;

    public string $tipoLote = 'productos';

    public string $textoLote = '';

    public mixed $imagenLote = null;

    /** @var array<string, mixed>|null */
    public ?array $loteActivo = null;

    public function mount(): void
    {
        $usuario = Auth::user();
        $this->perfilRol = app('App\Services\Ai\AdminAiCopilotService')->perfilRolCopiloto($usuario);
        if ($usuario && ($usuario->isAdmin() || $usuario->isGerente())) {
            $this->briefing = app(AdminAiBriefingService::class)->generarBriefing($usuario);
        }
        $this->inicializarMensajes();
    }

    protected function inicializarMensajes(): void
    {
        $usuario = Auth::user();
        $esAdmin = $usuario?->isAdmin() ?? false;
        $sugerencias = [
            '🍽️ Agregar nuevo plato al menú',
            '📦 Crear nuevo insumo',
            '🪑 Crear nueva mesa',
            '🚚 Registrar nuevo proveedor',
        ];
        if ($esAdmin) {
            $sugerencias[] = '👤 Crear nuevo usuario';
        }
        $sugerencias = array_merge($sugerencias, [
            '📊 Ventas en Caja 1',
            '⚠️ Insumos críticos',
        ]);

        $capacidadesTexto = $esAdmin
            ? 'Como **Administrador**, tienes **Control Total** habilitado: pídeme crear platos, categorías, insumos, recetas, mesas, proveedores o **nuevos usuarios/personal** desde 0, además de auditar ventas y finanzas en tiempo real.'
            : 'Como **Gerente**, puedes crear y actualizar platos, categorías, insumos, recetas, mesas y proveedores directamente desde este chat, además de consultar ventas y analítica en tiempo real.';

        $this->mensajes = [
            [
                'id' => 'bienvenida',
                'emisor' => 'copiloto',
                'tipo' => 'orientacion',
                'texto' => '👋 **¡Hola '.($usuario?->name ? explode(' ', $usuario->name)[0] : 'Administrador')."!** Soy tu **Super Asistente Operativo IA** de RestoMaster.\n\n{$capacidadesTexto}",
                'sugerencias' => $sugerencias,
                'hora' => now()->format('H:i'),
            ],
        ];
    }

    #[On('abrir-copiloto-admin')]
    public function abrir(): void
    {
        if (! Auth::check() || (! Auth::user()->isAdmin() && ! Auth::user()->isGerente())) {
            return;
        }

        $this->abierto = true;
    }

    #[On('cerrar-copiloto-admin')]
    public function cerrar(): void
    {
        $this->abierto = false;
    }

    public function alternar(): void
    {
        if ($this->abierto) {
            $this->cerrar();
        } else {
            $this->abrir();
        }
    }

    public function enviarConsulta(?string $textoDirecto = null): void
    {
        $usuario = Auth::user();
        if (! $usuario || (! $usuario->isAdmin() && ! $usuario->isGerente())) {
            $this->dispatch('notificacion', [
                'mensaje' => 'No tienes permisos para interactuar con el Copiloto Ejecutivo.',
                'tipo' => 'error',
            ]);

            return;
        }

        $mensaje = trim($textoDirecto ?: $this->input);
        if (empty($mensaje)) {
            return;
        }

        // Registrar mensaje del usuario
        $this->mensajes[] = [
            'id' => uniqid('msg_usr_'),
            'emisor' => 'usuario',
            'tipo' => 'texto',
            'texto' => $mensaje,
            'hora' => now()->format('H:i'),
        ];

        $this->input = '';
        $this->procesando = true;

        try {
            @set_time_limit(120);
            @ini_set('max_execution_time', '120');
            $copilotService = app('App\Services\Ai\AdminAiCopilotService');
            $historial = array_slice($this->mensajes, -8);
            $resultado = $copilotService->procesarConsulta($mensaje, $usuario, $historial);

            $datos = $resultado['datos'] ?? null;
            if (is_array($datos) && ! empty($datos['draft_id']) && is_array($datos['valores'] ?? null)) {
                $this->borradoresEdicion[(string) $datos['draft_id']] = $datos['valores'];
            }

            $this->mensajes[] = [
                'id' => uniqid('msg_ia_'),
                'emisor' => 'copiloto',
                'tipo' => $resultado['tipo'] ?? 'texto',
                'texto' => $resultado['mensaje'] ?? 'He procesado tu solicitud.',
                'datos' => $datos,
                'accion_rapida' => $resultado['accion_rapida'] ?? null,
                'hora' => now()->format('H:i'),
            ];
        } catch (\Throwable $e) {
            $this->mensajes[] = [
                'id' => uniqid('msg_ia_'),
                'emisor' => 'copiloto',
                'tipo' => 'error',
                'texto' => '⚠️ Ocurrió un error al procesar la solicitud: ' . $e->getMessage(),
                'hora' => now()->format('H:i'),
            ];
        } finally {
            $this->procesando = false;
        }
    }

    public function ejecutarAccion(string $accion, array $payload = []): void
    {
        $usuario = Auth::user();
        if (! $usuario || (! $usuario->isAdmin() && ! $usuario->isGerente())) {
            return;
        }

        $copilotService = app('App\Services\Ai\AdminAiCopilotService');

        if ($accion === 'guardar_encuesta') {
            $encuesta = $copilotService->guardarEncuesta($payload, $usuario->sucursal_id);
            $this->dispatch('notificacion', [
                'mensaje' => "¡Encuesta '{$encuesta->nombre}' guardada con éxito en CRM!",
                'tipo' => 'success',
            ]);
            $this->mensajes[] = [
                'id' => uniqid('msg_ia_'),
                'emisor' => 'copiloto',
                'tipo' => 'confirmacion',
                'texto' => "✅ La encuesta **'{$encuesta->nombre}'** fue creada exitosamente en la base de datos con {$encuesta->delay_horas}h de delay programado.",
                'accion_rapida' => [
                    'etiqueta' => 'Abrir Diseñador de Encuestas en CRM',
                    'url' => '/crm',
                    'icono' => 'rate_review',
                ],
                'hora' => now()->format('H:i'),
            ];
        } elseif ($accion === 'guardar_promocion') {
            $promo = $copilotService->guardarPromocion($payload, $usuario->sucursal_id);
            $this->dispatch('notificacion', [
                'mensaje' => "¡Promoción '{$promo->titulo}' registrada con éxito!",
                'tipo' => 'success',
            ]);
            $this->mensajes[] = [
                'id' => uniqid('msg_ia_'),
                'emisor' => 'copiloto',
                'tipo' => 'confirmacion',
                'texto' => "✅ La promoción **'{$promo->titulo}'** ha sido registrada y ya se encuentra visible en el Portal de Promociones y la Portada Web.",
                'accion_rapida' => [
                    'etiqueta' => 'Ver en Panel de Promociones',
                    'url' => '/promociones/gestion',
                    'icono' => 'local_offer',
                ],
                'hora' => now()->format('H:i'),
            ];
        }
    }

    public function confirmarBorrador(string $draftId): void
    {
        $usuario = Auth::user();
        if (! $usuario || (! $usuario->isAdmin() && ! $usuario->isGerente())) {
            return;
        }

        try {
            $ediciones = $this->borradoresEdicion[$draftId] ?? [];
            $copilotService = app('App\Services\Ai\AdminAiCopilotService');
            $res = $copilotService->confirmarBorradorOperativo($usuario, $draftId, is_array($ediciones) ? $ediciones : []);

            if (! ($res['ok'] ?? false)) {
                $this->dispatch('notificacion', [
                    'mensaje' => (string) ($res['mensaje'] ?? 'No se pudo confirmar el borrador.'),
                    'tipo' => 'warning',
                ]);
                $this->mensajes[] = [
                    'id' => uniqid('msg_ia_'),
                    'emisor' => 'copiloto',
                    'tipo' => 'error',
                    'texto' => '⚠️ '.(string) ($res['mensaje'] ?? 'No se pudo confirmar el borrador.'),
                    'hora' => now()->format('H:i'),
                ];

                return;
            }

            unset($this->borradoresEdicion[$draftId]);

            $this->dispatch('notificacion', [
                'mensaje' => 'Operación ejecutada con éxito desde el Copiloto IA.',
                'tipo' => 'success',
            ]);

            $this->mensajes[] = [
                'id' => uniqid('msg_ia_'),
                'emisor' => 'copiloto',
                'tipo' => 'confirmacion_operativa',
                'texto' => (string) $res['mensaje'],
                'datos' => [
                    'credenciales' => $res['credenciales'] ?? null,
                    'undo' => $res['undo'] ?? null,
                ],
                'accion_rapida' => $res['accion_rapida'] ?? null,
                'hora' => now()->format('H:i'),
            ];
        } catch (\Throwable $e) {
            $this->dispatch('notificacion', [
                'mensaje' => $e->getMessage(),
                'tipo' => 'error',
            ]);
            $this->mensajes[] = [
                'id' => uniqid('msg_ia_'),
                'emisor' => 'copiloto',
                'tipo' => 'error',
                'texto' => '⚠️ '.$e->getMessage(),
                'hora' => now()->format('H:i'),
            ];
        }
    }

    public function cancelarBorrador(string $draftId): void
    {
        $usuario = Auth::user();
        if (! $usuario || (! $usuario->isAdmin() && ! $usuario->isGerente())) {
            return;
        }

        app('App\Services\Ai\AdminAiCopilotService')->cancelarBorradorOperativo($usuario, $draftId);
        unset($this->borradoresEdicion[$draftId]);

        $this->mensajes[] = [
            'id' => uniqid('msg_ia_'),
            'emisor' => 'copiloto',
            'tipo' => 'texto',
            'texto' => '✖️ Borrador descartado. Ningún cambio fue guardado en la base de datos.',
            'hora' => now()->format('H:i'),
        ];
    }

    public function revertirAccion(string $undoToken): void
    {
        $usuario = Auth::user();
        if (! $usuario || (! $usuario->isAdmin() && ! $usuario->isGerente())) {
            return;
        }

        try {
            $res = app('App\Services\Ai\AdminAiCopilotService')->revertirAccionOperativa($usuario, $undoToken);
            $this->dispatch('notificacion', [
                'mensaje' => strip_tags((string) $res['mensaje']),
                'tipo' => ($res['ok'] ?? false) ? 'info' : 'warning',
            ]);
            $this->mensajes[] = [
                'id' => uniqid('msg_ia_'),
                'emisor' => 'copiloto',
                'tipo' => ($res['ok'] ?? false) ? 'confirmacion' : 'error',
                'texto' => (string) $res['mensaje'],
                'hora' => now()->format('H:i'),
            ];
        } catch (\Throwable $e) {
            $this->dispatch('notificacion', [
                'mensaje' => $e->getMessage(),
                'tipo' => 'error',
            ]);
        }
    }

    public function actualizarBriefing(): void
    {
        $usuario = Auth::user();
        if (! $usuario || (! $usuario->isAdmin() && ! $usuario->isGerente())) {
            return;
        }

        $this->briefing = app(AdminAiBriefingService::class)->generarBriefing($usuario);
        $this->mostrarBriefing = true;
    }

    public function analizarLote(): void
    {
        $usuario = Auth::user();
        if (! $usuario || (! $usuario->isAdmin() && ! $usuario->isGerente())) {
            return;
        }

        $imagenBase64 = null;
        $mimeType = null;

        if ($this->imagenLote) {
            $this->validate([
                'imagenLote' => 'image|mimes:jpg,jpeg,png,webp|max:5120',
            ]);
            $contenido = file_get_contents($this->imagenLote->getRealPath());
            if ($contenido !== false) {
                $imagenBase64 = base64_encode($contenido);
                $mimeType = (string) $this->imagenLote->getMimeType();
            }
        }

        $res = app(AdminAiBatchImportService::class)->extraerBorradorLote(
            usuario: $usuario,
            tipo: $this->tipoLote,
            texto: $this->textoLote ?: null,
            imagenBase64: $imagenBase64,
            mimeType: $mimeType,
        );

        if (! ($res['ok'] ?? false)) {
            $this->dispatch('notificacion', [
                'mensaje' => (string) $res['mensaje'],
                'tipo' => 'warning',
            ]);

            return;
        }

        $this->loteActivo = [
            'batch_id' => $res['batch_id'],
            'tipo' => $res['tipo'],
            'items' => $res['items'],
        ];
        $this->imagenLote = null;
    }

    public function confirmarImportacionLote(): void
    {
        $usuario = Auth::user();
        if (! $usuario || (! $usuario->isAdmin() && ! $usuario->isGerente()) || ! is_array($this->loteActivo)) {
            return;
        }

        $res = app(AdminAiBatchImportService::class)->confirmarLote(
            usuario: $usuario,
            batchId: (string) $this->loteActivo['batch_id'],
            itemsEditados: is_array($this->loteActivo['items'] ?? null) ? $this->loteActivo['items'] : null,
        );

        $this->loteActivo = null;
        $this->textoLote = '';
        $this->mostrarImportadorLote = false;

        $this->dispatch('notificacion', [
            'mensaje' => strip_tags((string) $res['mensaje']),
            'tipo' => ($res['ok'] ?? false) ? 'success' : 'warning',
        ]);

        $this->mensajes[] = [
            'id' => uniqid('msg_ia_'),
            'emisor' => 'copiloto',
            'tipo' => ($res['ok'] ?? false) ? 'confirmacion' : 'error',
            'texto' => (string) $res['mensaje'],
            'hora' => now()->format('H:i'),
        ];

        $this->briefing = app(AdminAiBriefingService::class)->generarBriefing($usuario);
    }

    public function cancelarLote(): void
    {
        $this->loteActivo = null;
        $this->imagenLote = null;
    }

    public function reiniciarChat(): void
    {
        if (Auth::check()) {
            app('App\Services\Ai\AdminAiCopilotService')->cancelarBorradorOperativo(Auth::user());
        }
        $this->borradoresEdicion = [];
        $this->inicializarMensajes();
        $this->dispatch('notificacion', [
            'mensaje' => 'Conversación con el Copiloto reiniciada.',
            'tipo' => 'info',
        ]);
    }
}; ?>

<div 
    x-data="{
        abierto: @entangle('abierto').live,
        fabVisible: true,
        ultimoScrollY: 0,
        scrollToBottom() {
            $nextTick(() => {
                const el = this.$refs.chatContainer;
                if (el) el.scrollTop = el.scrollHeight;
            });
        },
        alHacerScroll() {
            const y = window.scrollY || 0;
            this.fabVisible = this.abierto || y < this.ultimoScrollY || y < 120;
            this.ultimoScrollY = y;
        }
    }"
    x-init="
        window.addEventListener('keydown', (e) => {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
                e.preventDefault();
                abierto = !abierto;
                if (abierto) scrollToBottom();
            }
            if (e.key === 'Escape' && abierto) {
                abierto = false;
            }
        });
        window.addEventListener('scroll', () => alHacerScroll(), { passive: true });
        $watch('abierto', (val) => { if (val) scrollToBottom(); });
    "
    class="relative z-[90]"
>
    <!-- Lanzador principal integrado de forma minimalista en el navbar superior (Ctrl+K) para no tapar botones en POS/Caja -->

    <!-- Modal Backdrop -->
    <div 
        x-show="abierto"
        x-transition:enter="transition-opacity ease-out duration-300"
        x-transition:enter-start="opacity-0"
        x-transition:enter-end="opacity-100"
        x-transition:leave="transition-opacity ease-in duration-200"
        x-transition:leave-start="opacity-100"
        x-transition:leave-end="opacity-0"
        @click="abierto = false"
        class="fixed inset-0 bg-scrim/80 backdrop-blur-md z-50"
        style="display: none;"
    ></div>

    <!-- Executive Slide-over Drawer / Panel -->
    <div 
        x-show="abierto"
        x-transition:enter="transition ease-out duration-300 transform"
        x-transition:enter-start="translate-x-full"
        x-transition:enter-end="translate-x-0"
        x-transition:leave="transition ease-in duration-200 transform"
        x-transition:leave-start="translate-x-0"
        x-transition:leave-end="translate-x-full"
        class="fixed inset-y-0 right-0 w-full sm:w-[520px] md:w-[600px] bg-surface-container-lowest border-l border-surface-container-highest shadow-2xl z-50 flex flex-col justify-between overflow-hidden"
        style="display: none;"
    >
        <!-- Header -->
        <div class="px-5 py-4 bg-gradient-to-r from-surface-container-low via-surface-container to-surface-container-high border-b border-surface-container-highest flex items-center justify-between shrink-0">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-xl bg-gradient-to-br from-amber-500 to-rose-600 flex items-center justify-center text-white shadow-md">
                    <span class="material-symbols-outlined text-[22px]">psychology</span>
                </div>
                <div>
                    <div class="flex items-center gap-2 flex-wrap">
                        <h2 class="text-base font-extrabold text-on-surface">Copiloto Ejecutivo IA</h2>
                        @if(($perfilRol['nivel'] ?? '') === 'admin')
                            <span class="inline-flex items-center gap-1 px-2 py-0.5 text-[10px] font-black rounded-full bg-rose-500/15 text-rose-500 border border-rose-500/30">
                                <span class="material-symbols-outlined text-[12px]">verified_user</span>
                                {{ $perfilRol['etiqueta'] }}
                            </span>
                        @else
                            <span class="inline-flex items-center px-2 py-0.5 text-[10px] font-black rounded-full bg-amber-500/15 text-amber-600 border border-amber-500/30">
                                {{ $perfilRol['etiqueta'] ?? 'Operativo' }}
                            </span>
                        @endif
                    </div>
                    <p class="text-xs text-on-surface-variant flex items-center gap-1.5 mt-0.5">
                        <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
                        Asistente Estratégico • Base de Datos en Tiempo Real
                    </p>
                </div>
            </div>

            <div class="flex items-center gap-1">
                <button 
                    wire:click="reiniciarChat" 
                    type="button" 
                    class="p-2 text-on-surface-variant hover:text-on-surface hover:bg-surface-container-highest rounded-xl transition-colors"
                    title="Reiniciar chat"
                >
                    <span class="material-symbols-outlined text-[20px]">restart_alt</span>
                </button>
                <button 
                    @click="abierto = false" 
                    type="button" 
                    class="p-2 text-on-surface-variant hover:text-on-surface hover:bg-surface-container-highest rounded-xl transition-colors"
                    title="Cerrar panel"
                >
                    <span class="material-symbols-outlined text-[20px]">close</span>
                </button>
            </div>
        </div>

        <!-- Command Palette Rápida de Módulos (Ctrl+K) -->
        <div
            x-data="{
                filtroModulo: '',
                modulos: [
                    { nombre: 'Dashboard', url: '{{ route('dashboard') }}', icono: 'dashboard' },
                    { nombre: 'POS Terminal', url: '{{ route('pos') }}', icono: 'point_of_sale' },
                    { nombre: 'Salón & Mesas', url: '{{ route('mesas') }}', icono: 'table_restaurant' },
                    { nombre: 'Cocina KDS', url: '{{ route('cocina') }}', icono: 'skillet' },
                    { nombre: 'Caja & Turnos', url: '{{ route('caja') }}', icono: 'payments' },
                    { nombre: 'Menú & Carta', url: '{{ route('menu') }}', icono: 'restaurant_menu' },
                    { nombre: 'Inventario', url: '{{ route('inventario') }}', icono: 'inventory_2' },
                    { nombre: 'Proveedores', url: '{{ route('proveedores') }}', icono: 'local_shipping' },
                    { nombre: 'Cuentas por Pagar', url: '{{ route('cxp') }}', icono: 'request_quote' },
                    { nombre: 'Delivery', url: '{{ route('delivery') }}', icono: 'two_wheeler' },
                    { nombre: 'Reservas', url: '{{ route('reservas') }}', icono: 'event_seat' },
                    { nombre: 'Clientes & VIP', url: '{{ route('clientes') }}', icono: 'groups' },
                    { nombre: 'Chats en Vivo', url: '{{ route('chats') }}', icono: 'forum' },
                    { nombre: 'CRM & Automatización', url: '{{ route('crm') }}', icono: 'mark_chat_unread' },
                    { nombre: 'Reportes', url: '{{ route('reportes') }}', icono: 'monitoring' },
                    { nombre: 'Turnos Semanales', url: '{{ route('turnos') }}', icono: 'calendar_month' },
                    { nombre: 'Impresión', url: '{{ route('impresion') }}', icono: 'print' },
                ],
                get filtrados() {
                    const q = this.filtroModulo.trim().toLowerCase();
                    if (!q) return this.modulos.slice(0, 6);
                    return this.modulos.filter(m => m.nombre.toLowerCase().includes(q));
                }
            }"
            class="px-4 py-2.5 bg-surface-container-low/90 border-b border-surface-container-highest space-y-2 shrink-0"
        >
            <div class="relative">
                <span class="material-symbols-outlined absolute left-2.5 top-1/2 -translate-y-1/2 text-[15px] text-on-surface-variant">bolt</span>
                <input
                    type="search"
                    x-model="filtroModulo"
                    placeholder="Ir rápido a un módulo (POS, Caja, CxP, Inventario, Reservas...)"
                    aria-label="Navegación rápida de módulos"
                    class="w-full pl-8 pr-3 py-1.5 rounded-xl bg-surface-container-lowest border border-surface-container-highest text-xs text-on-surface placeholder-on-surface-variant"
                />
            </div>
            <div class="flex flex-wrap gap-1.5">
                <template x-for="mod in filtrados" :key="mod.url">
                    <a
                        :href="mod.url"
                        wire:navigate
                        @click="abierto = false"
                        class="inline-flex items-center gap-1 rounded-lg bg-surface-container hover:bg-primary hover:text-on-primary border border-surface-container-highest px-2.5 py-1 text-[11px] font-bold text-on-surface transition-colors"
                    >
                        <span class="material-symbols-outlined text-[14px]" x-text="mod.icono"></span>
                        <span x-text="mod.nombre"></span>
                    </a>
                </template>
            </div>
        </div>

        <!-- Barra de Herramientas Fase 4: Briefing Proactivo + Importador por Lotes -->
        <div class="px-4 py-2 bg-surface-container-low/70 border-b border-surface-container-highest shrink-0 space-y-2">
            <div class="flex items-center justify-between gap-2">
                <button
                    type="button"
                    wire:click="$toggle('mostrarBriefing')"
                    class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-[11px] font-bold border transition-colors cursor-pointer {{ ($briefing['total_alertas'] ?? 0) > 0 ? 'bg-amber-500/15 text-amber-500 border-amber-500/30 hover:bg-amber-500/25' : 'bg-surface-container text-on-surface-variant border-surface-container-highest' }}"
                >
                    <span class="material-symbols-outlined text-[14px]">notifications_active</span>
                    <span>Briefing ({{ $briefing['total_alertas'] ?? 0 }})</span>
                </button>

                <button
                    type="button"
                    wire:click="$toggle('mostrarImportadorLote')"
                    class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-[11px] font-bold bg-surface-container hover:bg-surface-container-high text-on-surface border border-surface-container-highest transition-colors cursor-pointer"
                >
                    <span class="material-symbols-outlined text-[14px] text-primary">upload_file</span>
                    <span>Importar Lote (Foto/Texto)</span>
                </button>
            </div>

            @if($mostrarBriefing)
                <div class="rounded-xl bg-surface-container border border-surface-container-highest p-3 space-y-2">
                    <div class="flex items-center justify-between">
                        <span class="text-[10px] font-black uppercase tracking-wider text-on-surface-variant">
                            Alertas Operativas en Vivo ({{ $briefing['generado_at'] ?? now()->format('H:i') }})
                        </span>
                        <button type="button" wire:click="actualizarBriefing" class="text-[10px] font-bold text-primary hover:underline cursor-pointer">
                            Actualizar
                        </button>
                    </div>
                    @forelse($briefing['items'] ?? [] as $alerta)
                        <div class="flex items-start justify-between gap-2 p-2 rounded-lg bg-surface-container-low border border-surface-container-highest text-xs">
                            <div class="flex items-start gap-2">
                                <span class="material-symbols-outlined text-[16px] {{ $alerta['severidad'] === 'alta' ? 'text-rose-500' : 'text-amber-500' }} mt-0.5">{{ $alerta['icono'] }}</span>
                                <div>
                                    <p class="font-bold text-on-surface leading-tight">{{ $alerta['titulo'] }}</p>
                                    <p class="text-[11px] text-on-surface-variant">{{ $alerta['detalle'] }}</p>
                                </div>
                            </div>
                            <div class="flex items-center gap-1 shrink-0">
                                @if(!empty($alerta['prompt_accion']))
                                    <button type="button" wire:click="enviarConsulta('{{ $alerta['prompt_accion'] }}')" class="px-2 py-1 rounded-lg bg-primary/15 text-primary text-[10px] font-bold hover:bg-primary/25 cursor-pointer">
                                        {{ $alerta['etiqueta_prompt'] ?? 'Ver' }}
                                    </button>
                                @endif
                                @if(!empty($alerta['url']))
                                    <a href="{{ $alerta['url'] }}" wire:navigate @click="abierto = false" class="px-2 py-1 rounded-lg bg-surface-container-high text-on-surface text-[10px] font-bold hover:bg-primary hover:text-on-primary">
                                        {{ $alerta['etiqueta_url'] ?? 'Abrir' }}
                                    </a>
                                @endif
                            </div>
                        </div>
                    @empty
                        <p class="text-xs text-emerald-400 font-semibold">✅ Sin alertas críticas en este momento. Operación al día.</p>
                    @endforelse
                </div>
            @endif

            @if($mostrarImportadorLote)
                <div class="rounded-xl bg-surface-container border border-amber-500/30 p-3 space-y-2.5">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-xs font-extrabold text-on-surface flex items-center gap-1.5">
                            <span class="material-symbols-outlined text-[16px] text-amber-500">auto_awesome</span>
                            Importación Asistida por Lotes
                        </span>
                        <select wire:model="tipoLote" class="rounded-lg bg-surface-container-low border border-surface-container-highest px-2 py-1 text-[11px] font-bold text-on-surface">
                            <option value="productos">Platos del Menú</option>
                            <option value="insumos">Insumos de Inventario</option>
                        </select>
                    </div>

                    @if(! is_array($loteActivo))
                        <textarea
                            wire:model="textoLote"
                            rows="3"
                            placeholder="{{ $tipoLote === 'insumos' ? "1 línea por insumo:\nLomo de Res - kg - 40000 - 5\nPapa Criolla - kg - 6500 - 10" : "1 línea por plato:\nLomo Saltado - Parrilla - 58000\nLimonada de Coco - Bebidas - 14000" }}"
                            class="w-full rounded-xl bg-surface-container-low border border-surface-container-highest p-2.5 text-xs text-on-surface focus:outline-none focus:ring-2 focus:ring-amber-500/40"
                        ></textarea>

                        <div class="flex items-center justify-between gap-2 flex-wrap">
                            <label class="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg bg-surface-container-low border border-surface-container-highest text-[11px] font-bold text-on-surface-variant hover:text-on-surface cursor-pointer">
                                <span class="material-symbols-outlined text-[15px]">photo_camera</span>
                                <span>{{ $imagenLote ? 'Foto lista ✓' : 'Subir foto carta/factura' }}</span>
                                <input type="file" wire:model="imagenLote" accept="image/jpeg,image/png,image/webp" class="hidden" />
                            </label>
                            <button
                                type="button"
                                wire:click="analizarLote"
                                wire:loading.attr="disabled"
                                class="px-3 py-1.5 rounded-xl bg-gradient-to-r from-amber-600 to-rose-600 text-white text-xs font-bold shadow-sm hover:brightness-110 cursor-pointer"
                            >
                                Analizar y Previsualizar
                            </button>
                        </div>
                    @else
                        <div class="max-h-44 overflow-y-auto space-y-1.5 pr-1">
                            @foreach($loteActivo['items'] as $idx => $item)
                                <label class="flex items-center justify-between gap-2 p-2 rounded-lg bg-surface-container-low border border-surface-container-highest text-xs cursor-pointer">
                                    <div class="flex items-center gap-2">
                                        <input type="checkbox" wire:model="loteActivo.items.{{ $idx }}.incluir" class="rounded text-primary" />
                                        <span class="font-bold text-on-surface">{{ $item['nombre'] ?? '—' }}</span>
                                    </div>
                                    <span class="text-[11px] font-mono text-on-surface-variant">
                                        @if(($loteActivo['tipo'] ?? '') === 'insumos')
                                            {{ $item['unidad_medida'] ?? 'und' }} · ${{ number_format((float) ($item['costo_unitario'] ?? 0), 0, ',', '.') }}
                                        @else
                                            {{ $item['categoria'] ?? 'Menú' }} · ${{ number_format((float) ($item['precio'] ?? 0), 0, ',', '.') }}
                                        @endif
                                    </span>
                                </label>
                            @endforeach
                        </div>
                        <div class="flex items-center justify-end gap-2 pt-1">
                            <button type="button" wire:click="cancelarLote" class="px-3 py-1.5 rounded-xl bg-surface-container-low text-xs font-bold text-on-surface-variant border border-surface-container-highest cursor-pointer">
                                Descartar
                            </button>
                            <button type="button" wire:click="confirmarImportacionLote" class="px-3.5 py-1.5 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white text-xs font-bold shadow-sm cursor-pointer">
                                Aprobar e Importar ({{ count($loteActivo['items']) }})
                            </button>
                        </div>
                    @endif
                </div>
            @endif
        </div>

        <!-- Chat Body / Messages History -->
        <div 
            x-ref="chatContainer"
            class="flex-1 p-4 sm:p-5 overflow-y-auto space-y-4 bg-surface/50"
        >
            @foreach($mensajes as $msg)
                @if($msg['emisor'] === 'usuario')
                    <!-- Mensaje del Administrador -->
                    <div class="flex justify-end">
                        <div class="max-w-[85%] rounded-2xl rounded-tr-xs bg-primary px-4 py-3 text-on-primary text-sm shadow-sm">
                            <p class="whitespace-pre-line leading-relaxed">{{ $msg['texto'] }}</p>
                            <span class="block text-[10px] text-right mt-1 text-on-primary/70 font-mono">{{ $msg['hora'] }}</span>
                        </div>
                    </div>
                @else
                    <!-- Mensaje del Copiloto IA -->
                    <div class="flex gap-3 max-w-[98%]">
                        <div class="w-8 h-8 rounded-xl bg-amber-500/20 text-amber-500 border border-amber-500/30 flex items-center justify-center shrink-0 mt-1">
                            <span class="material-symbols-outlined text-[18px]">smart_toy</span>
                        </div>

                        <div class="flex-1 space-y-3">
                            <div class="rounded-2xl rounded-tl-xs bg-surface-container-low border border-surface-container-highest p-4 text-sm text-on-surface shadow-xs">
                                <div class="prose prose-sm dark:prose-invert max-w-none text-on-surface leading-relaxed">
                                    {!! Str::markdown($msg['texto'], ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}
                                </div>

                                <!-- WIDGET: Mini KPIs Grid (si existen) -->
                                @if(!empty($msg['datos']['kpis']))
                                    <div class="mt-4 pt-3 border-t border-surface-container-highest">
                                        <div class="grid grid-cols-3 gap-2">
                                            <div class="bg-surface-container p-2.5 rounded-xl border border-surface-container-high text-center">
                                                <span class="text-[10px] text-on-surface-variant font-bold block uppercase">Facturación</span>
                                                <span class="text-sm font-extrabold text-primary font-mono">${{ number_format($msg['datos']['kpis']['ventas'] ?? 0, 0, ',', '.') }}</span>
                                            </div>
                                            <div class="bg-surface-container p-2.5 rounded-xl border border-surface-container-high text-center">
                                                <span class="text-[10px] text-on-surface-variant font-bold block uppercase">Comandas</span>
                                                <span class="text-sm font-extrabold text-on-surface font-mono">{{ $msg['datos']['kpis']['transacciones'] ?? 0 }}</span>
                                            </div>
                                            <div class="bg-surface-container p-2.5 rounded-xl border border-surface-container-high text-center">
                                                <span class="text-[10px] text-on-surface-variant font-bold block uppercase">Ticket Prom.</span>
                                                <span class="text-sm font-extrabold text-secondary font-mono">${{ number_format($msg['datos']['kpis']['ticket_promedio'] ?? 0, 0, ',', '.') }}</span>
                                            </div>
                                        </div>
                                    </div>
                                @endif

                                <!-- WIDGET: GRÁFICO DINÁMICO MULTI-FORMATO -->
                                @if(!empty($msg['datos']['grafico']))
                                    @php
                                        $graf = $msg['datos']['grafico'];
                                        $tipoGrafico = $graf['tipo'] ?? 'bar';
                                        $maxValor = !empty($graf['valores']) ? max(1, ...$graf['valores']) : 1;
                                    @endphp

                                    <div class="mt-3 bg-surface-container-lowest p-3.5 rounded-xl border border-surface-container-high space-y-3" x-data='{ grafExport: {{ Js::from($graf) }} }'>
                                        <div class="flex items-center justify-between">
                                            <div>
                                                <span class="text-xs font-bold text-on-surface flex items-center gap-1.5">
                                                    <span class="material-symbols-outlined text-[16px] text-primary">
                                                        {{ $tipoGrafico === 'doughnut' ? 'donut_large' : ($tipoGrafico === 'ranking' ? 'leaderboard' : 'bar_chart') }}
                                                    </span>
                                                    {{ $graf['titulo'] ?? 'Análisis Gráfico' }}
                                                </span>
                                                @if(!empty($graf['subtitulo']))
                                                    <span class="text-[10px] text-on-surface-variant block">{{ $graf['subtitulo'] }}</span>
                                                @endif
                                            </div>
                                            <div class="flex items-center gap-1.5 shrink-0">
                                                <span class="text-[10px] font-mono px-2 py-0.5 rounded-full bg-surface-container text-on-surface-variant">
                                                    {{ strtoupper($graf['unidad'] ?? 'DATOS') }}
                                                </span>
                                                <button
                                                    type="button"
                                                    @click="window.__copilotoDescargarGrafico(grafExport)"
                                                    title="Descargar gráfico como imagen PNG"
                                                    class="p-1.5 rounded-lg bg-surface-container hover:bg-surface-container-high text-on-surface-variant hover:text-on-surface border border-surface-container-high transition-colors"
                                                >
                                                    <span class="material-symbols-outlined text-[16px]">download</span>
                                                </button>
                                            </div>
                                        </div>

                                        <!-- Tipo 1: Barras Verticales Interactivas -->
                                        @if($tipoGrafico === 'bar')
                                            <div class="flex items-end gap-2 h-28 pt-4 pb-1 border-b border-surface-container-highest">
                                                @foreach($graf['etiquetas'] as $idx => $etiqueta)
                                                    @php
                                                        $val = $graf['valores'][$idx] ?? 0;
                                                        $pct = max(6, min(100, round(($val / $maxValor) * 100)));
                                                        $valFmt = $graf['valores_formateados'][$idx] ?? number_format($val, 0, ',', '.');
                                                        $color = $graf['colores'][$idx] ?? '#e0442e';
                                                    @endphp
                                                    <div class="flex-1 flex flex-col items-center h-full justify-end group relative">
                                                        <div class="w-full rounded-t transition-all duration-300 group-hover:brightness-125" :style="'height: {{ $pct }}%; background-color: {{ $color }};'"></div>
                                                        <!-- Tooltip -->
                                                        <div class="absolute bottom-full mb-1.5 hidden group-hover:block z-30 bg-surface-container-highest text-on-surface text-[10px] px-2 py-1 rounded-lg shadow-lg whitespace-nowrap font-mono border border-surface-container-high pointer-events-none">
                                                            <strong class="block text-primary">{{ $etiqueta }}</strong>
                                                            <span>{{ $valFmt }}</span>
                                                        </div>
                                                    </div>
                                                @endforeach
                                            </div>
                                            <div class="flex justify-between text-[9px] text-on-surface-variant font-mono px-0.5 truncate gap-1">
                                                @foreach($graf['etiquetas'] as $etiqueta)
                                                    <span class="flex-1 text-center truncate" title="{{ $etiqueta }}">{{ Str::limit($etiqueta, 6, '') }}</span>
                                                @endforeach
                                            </div>

                                        <!-- Tipo 2: Doughnut / Distribución Proporcional de Métodos de Pago -->
                                        @elseif($tipoGrafico === 'doughnut')
                                            <!-- Barra segmentada continua -->
                                            <div class="h-3 w-full rounded-full overflow-hidden flex bg-surface-container">
                                                @foreach($graf['etiquetas'] as $idx => $etiqueta)
                                                    @php
                                                        $pct = $graf['porcentajes'][$idx] ?? 0;
                                                        $color = $graf['colores'][$idx] ?? '#6b7280';
                                                    @endphp
                                                    @if($pct > 0)
                                                        <div class="h-full transition-all duration-500 first:rounded-l-full last:rounded-r-full" :style="'width: {{ $pct }}%; background-color: {{ $color }};'" title="{{ $etiqueta }}: {{ $pct }}%"></div>
                                                    @endif
                                                @endforeach
                                            </div>
                                            <!-- Leyenda -->
                                            <div class="grid grid-cols-2 gap-2 pt-1">
                                                @foreach($graf['etiquetas'] as $idx => $etiqueta)
                                                    @php
                                                        $valFmt = $graf['valores_formateados'][$idx] ?? '$0';
                                                        $pct = $graf['porcentajes'][$idx] ?? 0;
                                                        $color = $graf['colores'][$idx] ?? '#6b7280';
                                                    @endphp
                                                    <div class="flex items-center justify-between text-xs p-1.5 rounded-lg bg-surface-container border border-surface-container-high">
                                                        <div class="flex items-center gap-1.5 truncate">
                                                            <span class="w-2.5 h-2.5 rounded-full shrink-0" :style="'background-color: {{ $color }};'"></span>
                                                            <span class="font-medium truncate text-[11px]">{{ $etiqueta }}</span>
                                                        </div>
                                                        <span class="font-mono font-bold text-[11px] shrink-0 text-on-surface">
                                                            {{ $valFmt }} <span class="text-[10px] text-on-surface-variant font-normal">({{ $pct }}%)</span>
                                                        </span>
                                                    </div>
                                                @endforeach
                                            </div>

                                        <!-- Tipo 3: Ranking Leaderboard de Platos -->
                                        @elseif($tipoGrafico === 'ranking')
                                            <div class="space-y-1.5">
                                                @foreach($graf['etiquetas'] as $idx => $etiqueta)
                                                    @php
                                                        $val = $graf['valores'][$idx] ?? 0;
                                                        $valFmt = $graf['valores_formateados'][$idx] ?? '$0';
                                                        $pct = max(4, min(100, round(($val / $maxValor) * 100)));
                                                        $color = $graf['colores'][$idx] ?? '#e0442e';
                                                    @endphp
                                                    <div class="p-2 rounded-xl bg-surface-container border border-surface-container-high relative overflow-hidden">
                                                        <div class="absolute left-0 top-0 bottom-0 opacity-15" :style="'width: {{ $pct }}%; background-color: {{ $color }};'"></div>
                                                        <div class="relative flex items-center justify-between text-xs">
                                                            <div class="flex items-center gap-2 truncate pr-2">
                                                                <span class="w-5 h-5 rounded-full bg-surface-container-highest text-on-surface font-bold text-[10px] flex items-center justify-center shrink-0">
                                                                    {{ $idx + 1 }}
                                                                </span>
                                                                <span class="font-bold truncate text-on-surface">{{ $etiqueta }}</span>
                                                            </div>
                                                            <span class="font-mono font-extrabold text-primary shrink-0">{{ $valFmt }}</span>
                                                        </div>
                                                    </div>
                                                @endforeach
                                            </div>
                                        @endif
                                    </div>
                                @endif

                                {{-- WIDGET: Tabla de resultados SQL Analytics --}}
                                @if(($msg['datos']['tool'] ?? '') === 'ejecutar_sql_analytics' && !empty($msg['datos']['resultado_tool']['filas']))
                                    @php
                                        $sqlResult = $msg['datos']['resultado_tool'];
                                        $sqlFilas = $sqlResult['filas'] ?? [];
                                        $sqlCols  = $sqlResult['columnas'] ?? (!empty($sqlFilas) ? array_keys($sqlFilas[0]) : []);
                                        $sqlTotal = $sqlResult['total_filas'] ?? count($sqlFilas);
                                    @endphp
                                    @if(!empty($sqlCols) && !empty($sqlFilas))
                                        <div class="mt-3 rounded-xl border border-surface-container-high overflow-hidden">
                                            <div class="overflow-x-auto max-h-56">
                                                <table class="w-full text-[11px] text-on-surface border-collapse min-w-max">
                                                    <thead>
                                                        <tr class="bg-surface-container-high sticky top-0">
                                                            @foreach($sqlCols as $col)
                                                                <th class="px-2.5 py-1.5 text-left font-bold text-on-surface-variant uppercase tracking-wider whitespace-nowrap border-b border-surface-container-highest">
                                                                    {{ ucwords(str_replace('_', ' ', $col)) }}
                                                                </th>
                                                            @endforeach
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        @foreach(array_slice($sqlFilas, 0, 15) as $fila)
                                                            <tr class="border-b border-surface-container hover:bg-surface-container-low transition-colors">
                                                                @foreach($sqlCols as $col)
                                                                    @php
                                                                        $cell = $fila[$col] ?? '';
                                                                        $isNum = is_numeric($cell) && abs($cell) > 999;
                                                                    @endphp
                                                                    <td class="px-2.5 py-1.5 whitespace-nowrap {{ $isNum ? 'font-mono font-bold text-primary text-right' : 'text-on-surface' }}">
                                                                        {{ $isNum ? '$'.number_format((float)$cell, 0, ',', '.') : $cell }}
                                                                    </td>
                                                                @endforeach
                                                            </tr>
                                                        @endforeach
                                                    </tbody>
                                                </table>
                                            </div>
                                            @if($sqlTotal > 15)
                                                <div class="px-3 py-1.5 bg-surface-container text-[10px] text-on-surface-variant text-center border-t border-surface-container-high">
                                                    Mostrando 15 de {{ $sqlTotal }} registros totales
                                                </div>
                                            @endif
                                        </div>
                                    @endif
                                @endif

                                <!-- WIDGET: Tarjeta Infográfica Ejecutiva -->
                                @if(!empty($msg['datos']['infografia']))
                                    @php $info = $msg['datos']['infografia']; @endphp
                                    <div class="mt-3 p-4 rounded-2xl bg-gradient-to-br from-amber-950/40 via-surface-container to-rose-950/40 border border-amber-500/30 space-y-3 shadow-lg">
                                        <div class="flex items-center justify-between border-b border-white/10 pb-2.5">
                                            <div class="flex items-center gap-2">
                                                <span class="material-symbols-outlined text-amber-400 text-[20px]">auto_graph</span>
                                                <span class="font-black text-xs uppercase tracking-wider text-amber-200">{{ $info['titulo'] ?? 'Infografía Ejecutiva' }}</span>
                                            </div>
                                            <span class="text-[10px] font-mono text-amber-300/80">{{ $info['fecha'] ?? '' }}</span>
                                        </div>

                                        <div class="grid grid-cols-2 gap-2 text-xs">
                                            <div class="p-2 rounded-xl bg-black/20 border border-white/10">
                                                <span class="text-[10px] text-amber-200/70 block uppercase font-bold">Ventas Totales</span>
                                                <span class="text-base font-black text-amber-300 font-mono">${{ number_format($info['ventas'] ?? 0, 0, ',', '.') }}</span>
                                            </div>
                                            <div class="p-2 rounded-xl bg-black/20 border border-white/10">
                                                <span class="text-[10px] text-amber-200/70 block uppercase font-bold">Ticket Promedio</span>
                                                <span class="text-base font-black text-white font-mono">${{ number_format($info['ticket_promedio'] ?? 0, 0, ',', '.') }}</span>
                                            </div>
                                        </div>

                                        <div class="p-2.5 rounded-xl bg-black/30 border border-white/10 flex items-center justify-between text-xs">
                                            <span class="text-amber-200/80">Plato Estrella:</span>
                                            <span class="font-bold text-white flex items-center gap-1">
                                                🍣 {{ $info['top_plato'] ?? 'N/A' }}
                                            </span>
                                        </div>
                                    </div>
                                @endif

                                <!-- WIDGET: Alertas de Insumos Críticos -->
                                @if(($msg['tipo'] ?? '') === 'inventario' && !empty($msg['datos']['insumos']))
                                    <div class="mt-4 pt-3 border-t border-surface-container-highest space-y-2">
                                        <span class="text-xs font-bold text-on-surface flex items-center gap-1">
                                            <span class="material-symbols-outlined text-[16px] text-rose-500">warning</span>
                                            Detalle de Insumos Requiriendo Compra:
                                        </span>
                                        <div class="space-y-1.5 max-h-48 overflow-y-auto pr-1">
                                            @foreach($msg['datos']['insumos'] as $ins)
                                                <div class="p-2 rounded-xl bg-surface-container flex items-center justify-between text-xs border border-surface-container-high">
                                                    <div>
                                                        <div class="font-bold text-on-surface flex items-center gap-1.5">
                                                            <span class="w-2 h-2 rounded-full {{ $ins['estado'] === 'agotado' ? 'bg-rose-500 animate-ping' : 'bg-amber-500' }}"></span>
                                                            {{ $ins['nombre'] }}
                                                        </div>
                                                        <span class="text-[11px] text-on-surface-variant">
                                                            Prov: {{ $ins['proveedor'] }}
                                                            @if($ins['telefono'])
                                                                • Tel: <a href="tel:{{ $ins['telefono'] }}" class="text-primary hover:underline font-mono">{{ $ins['telefono'] }}</a>
                                                            @endif
                                                        </span>
                                                    </div>
                                                    <div class="text-right">
                                                        <span class="font-black font-mono {{ $ins['estado'] === 'agotado' ? 'text-rose-500' : 'text-amber-500' }}">
                                                            {{ $ins['stock_actual'] }} / {{ $ins['stock_minimo'] }} {{ $ins['unidad'] }}
                                                        </span>
                                                    </div>
                                                </div>
                                            @endforeach
                                        </div>
                                    </div>
                                @endif

                                <!-- WIDGET: Borrador de Encuesta -->
                                @if(($msg['tipo'] ?? '') === 'encuesta' && !empty($msg['datos']['preguntas']))
                                    <div class="mt-4 pt-3 border-t border-surface-container-highest space-y-2">
                                        <span class="text-xs font-bold text-on-surface flex items-center gap-1">
                                            <span class="material-symbols-outlined text-[16px] text-amber-500">list_alt</span>
                                            Preguntas Formuladas:
                                        </span>
                                        <div class="space-y-1.5">
                                            @foreach($msg['datos']['preguntas'] as $idx => $preg)
                                                <div class="p-2 rounded-lg bg-surface-container border border-surface-container-high text-xs flex items-center gap-2">
                                                    <span class="w-5 h-5 rounded-full bg-primary/10 text-primary font-bold flex items-center justify-center shrink-0 text-[11px]">
                                                        {{ $idx + 1 }}
                                                    </span>
                                                    <span class="flex-1 text-on-surface font-medium">{{ $preg['texto'] }}</span>
                                                    <span class="px-1.5 py-0.5 text-[9px] font-bold rounded bg-surface-container-highest text-on-surface-variant uppercase">
                                                        {{ $preg['tipo'] }}
                                                    </span>
                                                </div>
                                            @endforeach
                                        </div>
                                    </div>
                                @endif

                                <!-- Tarjeta Universal de Borrador Operativo Editable (Confirmación Humana) -->
                                @if(in_array($msg['tipo'] ?? '', ['borrador_operativo', 'borrador_recolectando'], true) && !empty($msg['datos']['draft_id']))
                                    @php
                                        $draftId = $msg['datos']['draft_id'];
                                        $draftCampos = $msg['datos']['campos'] ?? [];
                                        $draftAlertas = $msg['datos']['alertas'] ?? [];
                                        $esSoloAdmin = !empty($msg['datos']['solo_admin']);
                                        $estaListo = ($msg['datos']['estado'] ?? '') === 'listo_para_confirmar';
                                    @endphp
                                    <div class="mt-3 p-3.5 rounded-2xl bg-surface-container-low border {{ $estaListo ? 'border-amber-500/40' : 'border-surface-container-highest' }} space-y-3">
                                        <div class="flex items-center justify-between gap-2">
                                            <div class="flex items-center gap-2">
                                                <span class="material-symbols-outlined text-[18px] text-amber-500">{{ $msg['datos']['icono'] ?? 'bolt' }}</span>
                                                <span class="text-xs font-extrabold text-on-surface">{{ $msg['datos']['etiqueta'] ?? 'Borrador Operativo' }}</span>
                                            </div>
                                            @if($esSoloAdmin)
                                                <span class="px-2 py-0.5 rounded-full text-[9px] font-black uppercase bg-rose-500/15 text-rose-500 border border-rose-500/30">
                                                    Solo Admin
                                                </span>
                                            @endif
                                        </div>

                                        @if(!empty($draftAlertas))
                                            <div class="p-2.5 rounded-xl bg-amber-500/10 border border-amber-500/30 text-[11px] text-amber-300 space-y-1">
                                                @foreach($draftAlertas as $alerta)
                                                    <div class="flex items-start gap-1.5">
                                                        <span class="material-symbols-outlined text-[14px] shrink-0 mt-0.5">info</span>
                                                        <span>{{ $alerta }}</span>
                                                    </div>
                                                @endforeach
                                            </div>
                                        @endif

                                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                                            @foreach($draftCampos as $campo)
                                                @php $cKey = $campo['key']; @endphp
                                                <div class="{{ ($campo['type'] ?? 'text') === 'text' && in_array($cKey, ['nombre', 'descripcion'], true) ? 'sm:col-span-2' : '' }}">
                                                    <label class="block text-[10px] font-bold uppercase tracking-wider text-on-surface-variant mb-1">
                                                        {{ $campo['label'] }}
                                                        @if(!empty($campo['required']))<span class="text-rose-500">*</span>@endif
                                                    </label>
                                                    @if(($campo['type'] ?? 'text') === 'select' && !empty($campo['options']))
                                                        <select
                                                            wire:model="borradoresEdicion.{{ $draftId }}.{{ $cKey }}"
                                                            class="w-full px-2.5 py-1.5 rounded-xl bg-surface-container border border-surface-container-highest text-xs text-on-surface focus:outline-none focus:ring-2 focus:ring-amber-500/40"
                                                        >
                                                            <option value="">Seleccionar...</option>
                                                            @foreach($campo['options'] as $optVal => $optLbl)
                                                                <option value="{{ $optVal }}">{{ $optLbl }}</option>
                                                            @endforeach
                                                        </select>
                                                    @else
                                                        <input
                                                            type="{{ ($campo['type'] ?? 'text') === 'number' ? 'number' : (($campo['type'] ?? 'text') === 'email' ? 'email' : 'text') }}"
                                                            @if(($campo['type'] ?? 'text') === 'number') step="any" @endif
                                                            wire:model="borradoresEdicion.{{ $draftId }}.{{ $cKey }}"
                                                            placeholder="{{ $campo['placeholder'] ?? '' }}"
                                                            class="w-full px-2.5 py-1.5 rounded-xl bg-surface-container border border-surface-container-highest text-xs text-on-surface focus:outline-none focus:ring-2 focus:ring-amber-500/40"
                                                        />
                                                    @endif
                                                </div>
                                            @endforeach
                                        </div>

                                        <div class="pt-2 border-t border-surface-container-highest flex items-center justify-end gap-2">
                                            <button
                                                wire:click="cancelarBorrador('{{ $draftId }}')"
                                                type="button"
                                                class="px-3 py-1.5 rounded-xl bg-surface-container hover:bg-surface-container-high text-on-surface-variant text-xs font-bold border border-surface-container-highest transition-colors"
                                            >
                                                Cancelar
                                            </button>
                                            <button
                                                wire:click="confirmarBorrador('{{ $draftId }}')"
                                                wire:loading.attr="disabled"
                                                type="button"
                                                class="flex items-center gap-1.5 px-3.5 py-1.5 rounded-xl bg-gradient-to-r from-amber-600 to-rose-600 text-white text-xs font-bold shadow-sm hover:brightness-110 active:scale-95 transition-all"
                                            >
                                                <span class="material-symbols-outlined text-[15px]">check_circle</span>
                                                Confirmar y Ejecutar
                                            </button>
                                        </div>
                                    </div>
                                @endif

                                <!-- Tarjeta de Credenciales Temporales (Solo Admin, 1 sola vez) -->
                                @if(!empty($msg['datos']['credenciales']))
                                    @php $cred = $msg['datos']['credenciales']; @endphp
                                    <div
                                        x-data="{ copiado: false }"
                                        class="mt-3 p-3.5 rounded-2xl bg-emerald-500/10 border border-emerald-500/30 space-y-2"
                                    >
                                        <div class="flex items-center justify-between">
                                            <span class="text-[11px] font-black uppercase tracking-wider text-emerald-400 flex items-center gap-1">
                                                <span class="material-symbols-outlined text-[15px]">key</span>
                                                Credenciales Temporales (Única vista)
                                            </span>
                                            <button
                                                type="button"
                                                @click="navigator.clipboard.writeText('Email: {{ $cred['email'] }}\nClave temporal: {{ $cred['password_temporal'] }}'); copiado = true; setTimeout(() => copiado = false, 2000)"
                                                class="px-2 py-1 rounded-lg bg-emerald-500/20 hover:bg-emerald-500/30 text-emerald-300 text-[10px] font-bold transition-colors"
                                                x-text="copiado ? '¡Copiado!' : 'Copiar'"
                                            ></button>
                                        </div>
                                        <div class="text-xs font-mono space-y-1 text-on-surface">
                                            <div><span class="text-on-surface-variant">Rol:</span> <strong>{{ $cred['rol'] }}</strong></div>
                                            <div><span class="text-on-surface-variant">Email:</span> <strong>{{ $cred['email'] }}</strong></div>
                                            <div><span class="text-on-surface-variant">Clave:</span> <strong class="text-emerald-400">{{ $cred['password_temporal'] }}</strong></div>
                                        </div>
                                    </div>
                                @endif

                                <!-- Botón de Deshacer Seguro (5 min Soft-Undo) -->
                                @if(!empty($msg['datos']['undo']['token']))
                                    <div class="mt-2.5 flex justify-end">
                                        <button
                                            wire:click="revertirAccion('{{ $msg['datos']['undo']['token'] }}')"
                                            type="button"
                                            class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-surface-container hover:bg-rose-500/10 text-on-surface-variant hover:text-rose-500 border border-surface-container-highest text-[11px] font-bold transition-colors"
                                        >
                                            <span class="material-symbols-outlined text-[14px]">undo</span>
                                            {{ $msg['datos']['undo']['etiqueta'] ?? 'Deshacer (5 min)' }}
                                        </button>
                                    </div>
                                @endif

                                <!-- Botón de Acción Rápida (Ejecución o Deep-Link) -->
                                @if(!empty($msg['accion_rapida']))
                                    <div class="mt-4 pt-3 border-t border-surface-container-highest flex items-center gap-2">
                                        @if(!empty($msg['accion_rapida']['accion']))
                                            <button 
                                                wire:click="ejecutarAccion('{{ $msg['accion_rapida']['accion'] }}', {{ json_encode($msg['accion_rapida']['payload'] ?? []) }})"
                                                type="button"
                                                class="flex items-center gap-1.5 px-3 py-2 rounded-xl bg-gradient-to-r from-amber-600 to-rose-600 text-white font-bold text-xs shadow-sm hover:brightness-110 active:scale-95 transition-all"
                                            >
                                                <span class="material-symbols-outlined text-[16px]">{{ $msg['accion_rapida']['icono'] ?? 'check' }}</span>
                                                {{ $msg['accion_rapida']['etiqueta'] }}
                                            </button>
                                        @endif

                                        @if(!empty($msg['accion_rapida']['url']))
                                            <a 
                                                href="{{ $msg['accion_rapida']['url'] }}" 
                                                class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-surface-container hover:bg-surface-container-high text-on-surface font-bold text-xs border border-surface-container-highest transition-colors"
                                            >
                                                <span class="material-symbols-outlined text-[16px]">{{ $msg['accion_rapida']['icono'] ?? 'arrow_forward' }}</span>
                                                {{ $msg['accion_rapida']['etiqueta'] }}
                                            </a>
                                        @endif
                                    </div>
                                @endif

                                <span class="block text-[10px] text-right mt-2 text-on-surface-variant font-mono">{{ $msg['hora'] }}</span>
                            </div>

                            <!-- Sugerencias de acción interactivas -->
                            @if(!empty($msg['sugerencias']))
                                <div class="flex flex-wrap gap-1.5 mt-2">
                                    @foreach($msg['sugerencias'] as $sug)
                                        <button 
                                            wire:click="enviarConsulta('{{ $sug }}')"
                                            type="button"
                                            class="text-xs px-2.5 py-1.5 rounded-xl bg-surface-container hover:bg-surface-container-high border border-surface-container-highest text-on-surface font-medium transition-all hover:scale-102 active:scale-98"
                                        >
                                            {{ $sug }}
                                        </button>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    </div>
                @endif
            @endforeach

            <!-- Indicador de procesamiento / pensamiento del Copiloto -->
            @if($procesando)
                <div class="flex gap-3 max-w-[90%]">
                    <div class="w-8 h-8 rounded-xl bg-amber-500/20 text-amber-500 border border-amber-500/30 flex items-center justify-center shrink-0">
                        <span class="material-symbols-outlined text-[18px] animate-spin">sync</span>
                    </div>
                    <div class="rounded-2xl rounded-tl-xs bg-surface-container-low border border-surface-container-highest p-3 text-xs text-on-surface-variant flex items-center gap-2">
                        <span class="w-2 h-2 rounded-full bg-amber-500 animate-ping"></span>
                        Consultando métricas e inteligencia operativa de RestoMaster...
                    </div>
                </div>
            @endif
        </div>

        <!-- Input Bar & Prompt Box -->
        <div class="p-4 bg-surface-container-low border-t border-surface-container-highest shrink-0">
            <form wire:submit.prevent="enviarConsulta" class="flex items-center gap-2">
                <div class="relative flex-1">
                    <input 
                        wire:model="input"
                        type="text" 
                        placeholder="Pregunta cualquier cosa: ventas, caja, insumos, reservas..."
                        class="w-full px-4 py-3 rounded-2xl bg-surface-container-lowest border border-surface-container-highest focus:border-primary focus:ring-2 focus:ring-primary/20 text-sm text-on-surface placeholder:text-on-surface-variant transition-all outline-none"
                        autofocus
                    />
                </div>

                <button 
                    type="submit"
                    wire:loading.attr="disabled"
                    class="h-12 w-12 rounded-2xl bg-gradient-to-r from-amber-600 to-rose-600 text-white flex items-center justify-center shadow-md hover:scale-105 active:scale-95 transition-all shrink-0 disabled:opacity-50"
                >
                    <span class="material-symbols-outlined text-[20px]">send</span>
                </button>
            </form>
            <p class="text-[11px] text-center text-on-surface-variant mt-2">
                Exclusivo para Gerencia & Administración • Sistema RestoMaster
            </p>
        </div>
    </div>
</div>

<script>
/* Exporta el payload de gráfico del copiloto (bar/doughnut/ranking) a PNG en alta resolución. */
if (!window.__copilotoDescargarGrafico) (function () {
  function fmtCorto(v) {
    v = Number(v) || 0;
    if (Math.abs(v) >= 1000000) {
      var m = v / 1000000;
      return '$' + (Math.round(m * 10) / 10).toString().replace('.', ',') + ' M';
    }
    return '$' + Math.round(v).toLocaleString('es-CO');
  }

  function slug(s) {
    return String(s || 'grafico')
      .normalize('NFD')
      .replace(/[\u0300-\u036f]/g, '')
      .toLowerCase()
      .replace(/[^a-z0-9]+/g, '-')
      .replace(/^-+|-+$/g, '')
      .slice(0, 60);
  }

  function roundRect(ctx, x, y, w, h, r) {
    r = Math.min(r, w / 2, h);
    ctx.beginPath();
    ctx.moveTo(x + r, y);
    ctx.arcTo(x + w, y, x + w, y + h, r);
    ctx.arcTo(x + w, y + h, x, y + h, 0);
    ctx.arcTo(x, y + h, x, y, 0);
    ctx.arcTo(x, y, x + w, y, r);
    ctx.closePath();
  }

  function text(ctx, s, x, y, size, color, align, bold) {
    ctx.fillStyle = color;
    ctx.font = (bold ? '700 ' : '400 ') + size + 'px "Plus Jakarta Sans", Arial, sans-serif';
    ctx.textAlign = align || 'left';
    ctx.textBaseline = 'middle';
    ctx.fillText(String(s), x, y);
  }

  function descargar(blob, nombre) {
    var url = URL.createObjectURL(blob);
    var a = document.createElement('a');
    a.href = url;
    a.download = nombre;
    document.body.appendChild(a);
    a.click();
    setTimeout(function () {
      URL.revokeObjectURL(url);
      a.remove();
    }, 500);
  }

  function dibujarBarras(ctx, g, W, H, padL, padR, padT, padB, FG, MUT, GRID) {
    var etiquetas = g.etiquetas || [];
    var valores = (g.valores || []).map(Number);
    var fmts = g.valores_formateados || [];
    var colores = g.colores && g.colores.length ? g.colores : ['#e0442e'];
    var n = valores.length;
    var maxV = Math.max.apply(null, valores.concat([1]));
    var plotW = W - padL - padR;
    var plotH = H - padT - padB;
    var i, gy;
    ctx.strokeStyle = GRID;
    ctx.lineWidth = 2;
    for (i = 0; i <= 4; i++) {
      gy = padT + plotH - (plotH * i) / 4;
      ctx.beginPath();
      ctx.moveTo(padL, gy);
      ctx.lineTo(W - padR, gy);
      ctx.stroke();
      text(ctx, fmtCorto((maxV * i) / 4), padL - 18, gy, 24, MUT, 'right', false);
    }
    var slot = plotW / n;
    var bw = Math.min(slot * 0.62, 90);
    var step = Math.ceil(n / 24);
    for (i = 0; i < n; i++) {
      var v = valores[i];
      var bh = Math.max(6, (plotH * v) / maxV);
      var x = padL + slot * i + (slot - bw) / 2;
      var y = padT + plotH - bh;
      ctx.fillStyle = colores[i % colores.length];
      roundRect(ctx, x, y, bw, bh, 10);
      ctx.fill();
      if (n <= 31) {
        text(ctx, fmts[i] || fmtCorto(v), x + bw / 2, y - 28, 24, FG, 'center', true);
      }
      if (i % step === 0) {
        text(ctx, etiquetas[i] || '', x + bw / 2, padT + plotH + 38, 24, MUT, 'center', false);
      }
    }
  }

  function dibujarDona(ctx, g, W, H, padL, padR, padT, padB, FG, MUT) {
    var etiquetas = g.etiquetas || [];
    var valores = (g.valores || []).map(Number);
    var fmts = g.valores_formateados || [];
    var pcts = g.porcentajes || [];
    var colores = g.colores && g.colores.length ? g.colores : ['#6b7280'];
    var total = valores.reduce(function (a, b) { return a + b; }, 0) || 1;
    var cx = padL + 330;
    var cy = padT + (H - padT - padB) / 2;
    var R = 250;
    var r = 155;
    var ang = -Math.PI / 2;
    var i;
    for (i = 0; i < valores.length; i++) {
      var frac = valores[i] / total;
      if (frac <= 0) continue;
      ctx.fillStyle = colores[i % colores.length];
      ctx.beginPath();
      ctx.arc(cx, cy, R, ang, ang + frac * Math.PI * 2);
      ctx.arc(cx, cy, r, ang + frac * Math.PI * 2, ang, true);
      ctx.closePath();
      ctx.fill();
      ang += frac * Math.PI * 2;
    }
    text(ctx, fmtCorto(total), cx, cy - 18, 52, FG, 'center', true);
    text(ctx, 'TOTAL', cx, cy + 30, 26, MUT, 'center', false);
    var lx = cx + R + 110;
    var ly = padT + 10;
    for (i = 0; i < etiquetas.length; i++) {
      var lyRow = ly + i * 84;
      if (lyRow > H - padB) break;
      ctx.fillStyle = colores[i % colores.length];
      ctx.beginPath();
      ctx.arc(lx, lyRow, 16, 0, Math.PI * 2);
      ctx.fill();
      text(ctx, etiquetas[i], lx + 36, lyRow - 14, 30, FG, 'left', true);
      text(ctx, (fmts[i] || fmtCorto(valores[i])) + '  (' + (pcts[i] || 0) + '%)', lx + 36, lyRow + 26, 28, MUT, 'left', false);
    }
  }

  function dibujarRanking(ctx, g, W, H, padL, padR, padT, padB, FG, MUT, GRID) {
    var etiquetas = g.etiquetas || [];
    var valores = (g.valores || []).map(Number);
    var fmts = g.valores_formateados || [];
    var colores = g.colores && g.colores.length ? g.colores : ['#e0442e'];
    var n = etiquetas.length;
    var maxV = Math.max.apply(null, valores.concat([1]));
    var plotW = W - padL - padR;
    var rowH = (H - padT - padB) / n;
    for (var i = 0; i < n; i++) {
      var y = padT + rowH * i;
      var cyRow = y + rowH / 2;
      ctx.fillStyle = colores[i % colores.length];
      ctx.beginPath();
      ctx.arc(padL + 30, cyRow, 26, 0, Math.PI * 2);
      ctx.fill();
      text(ctx, String(i + 1), padL + 30, cyRow + 1, 28, '#ffffff', 'center', true);
      var label = String(etiquetas[i] || '');
      if (label.length > 34) label = label.slice(0, 33) + '…';
      text(ctx, label, padL + 76, cyRow, 30, FG, 'left', true);
      var valTxt = fmts[i] || fmtCorto(valores[i]);
      text(ctx, valTxt, W - padR, cyRow, 30, FG, 'right', true);
      var barW = (plotW - 620) * (valores[i] / maxV);
      ctx.fillStyle = 'rgba(255,255,255,0.08)';
      roundRect(ctx, padL + 560, cyRow - 16, plotW - 620, 32, 16);
      ctx.fill();
      if (barW > 4) {
        ctx.fillStyle = colores[i % colores.length];
        roundRect(ctx, padL + 560, cyRow - 16, barW, 32, 16);
        ctx.fill();
      }
      ctx.strokeStyle = GRID;
      ctx.lineWidth = 1;
      ctx.beginPath();
      ctx.moveTo(padL, y + rowH);
      ctx.lineTo(W - padR, y + rowH);
      ctx.stroke();
    }
  }

  window.__copilotoDescargarGrafico = function (graf) {
    if (!graf || !graf.valores || !graf.valores.length) return;
    var tipo = graf.tipo || 'bar';
    var n = graf.valores.length;
    var W = 1600;
    var H = tipo === 'ranking' ? 340 + n * 96 : tipo === 'doughnut' ? 900 : 940;
    var padL = 130;
    var padR = 80;
    var padT = 190;
    var padB = tipo === 'bar' ? 150 : 90;
    var BG = '#211511';
    var FG = '#f5e9dc';
    var MUT = '#b8a48f';
    var GRID = 'rgba(255,255,255,0.08)';
    var cv = document.createElement('canvas');
    cv.width = W;
    cv.height = H;
    var ctx = cv.getContext('2d');
    ctx.fillStyle = BG;
    ctx.fillRect(0, 0, W, H);
    text(ctx, graf.titulo || 'Gráfico', padL, 66, 46, FG, 'left', true);
    if (graf.subtitulo) text(ctx, graf.subtitulo, padL, 124, 28, MUT, 'left', false);
    var fecha = new Date().toLocaleString('es-CO', { dateStyle: 'short', timeStyle: 'short' });
    text(ctx, 'RestoMaster • ' + fecha, W - padR, 66, 24, MUT, 'right', false);
    if (tipo === 'doughnut') {
      dibujarDona(ctx, graf, W, H, padL, padR, padT, padB, FG, MUT);
    } else if (tipo === 'ranking') {
      dibujarRanking(ctx, graf, W, H, padL, padR, padT, padB, FG, MUT, GRID);
    } else {
      dibujarBarras(ctx, graf, W, H, padL, padR, padT, padB, FG, MUT, GRID);
    }
    var d = new Date();
    var sello =
      d.getFullYear().toString() +
      String(d.getMonth() + 1).padStart(2, '0') +
      String(d.getDate()).padStart(2, '0');
    var nombre = slug(graf.titulo) + '-' + sello + '.png';
    if (cv.toBlob) {
      cv.toBlob(function (blob) {
        if (blob) descargar(blob, nombre);
      }, 'image/png');
    } else {
      var a = document.createElement('a');
      a.href = cv.toDataURL('image/png');
      a.download = nombre;
      document.body.appendChild(a);
      a.click();
      a.remove();
    }
  };
})();
</script>
