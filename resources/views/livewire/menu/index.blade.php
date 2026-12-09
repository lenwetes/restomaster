<?php

use App\Models\Categoria;
use App\Models\Producto;
use App\Services\MenuService;
use Illuminate\Support\Facades\Auth;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

new class () extends Component {
    use WithFileUploads;

    public bool $mostrarModalCategoria = false;
    public bool $mostrarModalProducto = false;
    public ?int $categoriaEnEdicion = null;
    public ?int $productoEnEdicion = null;
    public ?string $mensajeExito = null;
    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|\Illuminate\Http\UploadedFile|null */
    public mixed $imagenUpload = null;

    public array $categoriaForm = [
        'nombre' => '',
        'icono' => '🍣',
        'color' => '#e11d48',
        'orden' => 0,
    ];

    public array $productoForm = [
        'categoria_id' => null,
        'nombre' => '',
        'descripcion' => '',
        'precio' => null,
        'costo' => 0,
        'area_cocina' => 'caliente',
        'imagen' => '',
    ];

    private function autorizarGestionMenu(): void
    {
        abort_unless(in_array(Auth::user()?->role?->slug, ['admin', 'gerente'], true), 403, 'Acción reservada al Administrador y Gerente.');
    }

    public function puedeGestionarMenu(): bool
    {
        return in_array(Auth::user()?->role?->slug, ['admin', 'gerente'], true);
    }

    public function abrirNuevaCategoria(): void
    {
        $this->autorizarGestionMenu();
        $this->categoriaEnEdicion = null;
        $this->categoriaForm = ['nombre' => '', 'icono' => '🍣', 'color' => '#e11d48', 'orden' => 0];
        $this->mostrarModalCategoria = true;
    }

    public function abrirEditarCategoria(int $id): void
    {
        $this->autorizarGestionMenu();
        $categoria = Categoria::findOrFail($id);
        $this->categoriaEnEdicion = $id;
        $this->categoriaForm = [
            'nombre' => $categoria->nombre,
            'icono' => $categoria->icono ?? '🍽️',
            'color' => $categoria->color ?? '#e11d48',
            'orden' => (int) $categoria->orden,
        ];
        $this->mostrarModalCategoria = true;
    }

    public function guardarCategoria(): void
    {
        $this->autorizarGestionMenu();
        $this->validate([
            'categoriaForm.nombre' => 'required|string|min:2|max:100',
            'categoriaForm.icono' => 'nullable|string|max:50',
            'categoriaForm.color' => 'nullable|string|max:20',
            'categoriaForm.orden' => 'nullable|integer|min:0',
        ]);

        try {
            if ($this->categoriaEnEdicion) {
                app(MenuService::class)->actualizarCategoria(
                    Categoria::findOrFail($this->categoriaEnEdicion),
                    $this->categoriaForm
                );
                $this->mensajeExito = 'Categoría actualizada con éxito.';
            } else {
                app(MenuService::class)->crearCategoria($this->categoriaForm);
                $this->mensajeExito = 'Categoría creada con éxito en la carta.';
            }
        } catch (\InvalidArgumentException $e) {
            $this->addError('categoriaForm.nombre', $e->getMessage());
            return;
        }

        $this->mostrarModalCategoria = false;
        $this->dispatch('notificacion', ['mensaje' => $this->mensajeExito, 'tipo' => 'success']);
    }

    public function toggleCategoria(int $id): void
    {
        $this->autorizarGestionMenu();
        $categoria = Categoria::findOrFail($id);
        if ($categoria->activo) {
            app(MenuService::class)->desactivarCategoria($categoria);
            $this->mensajeExito = "Categoría '{$categoria->nombre}' desactivada.";
            $this->dispatch('notificacion', ['mensaje' => $this->mensajeExito, 'tipo' => 'info']);
        } else {
            app(MenuService::class)->activarCategoria($categoria);
            $this->mensajeExito = "Categoría '{$categoria->nombre}' activada.";
            $this->dispatch('notificacion', ['mensaje' => $this->mensajeExito, 'tipo' => 'success']);
        }
    }

    public function abrirNuevoProducto(?int $categoriaId = null): void
    {
        $this->autorizarGestionMenu();
        $this->productoEnEdicion = null;
        $this->imagenUpload = null;
        $primerCategoria = $categoriaId ?: Categoria::where('activo', true)->orderBy('orden')->value('id');
        $this->productoForm = [
            'categoria_id' => $primerCategoria,
            'nombre' => '',
            'descripcion' => '',
            'precio' => null,
            'costo' => 0,
            'area_cocina' => 'caliente',
            'imagen' => '',
        ];
        $this->mostrarModalProducto = true;
    }

    public function abrirEditarProducto(int $id): void
    {
        $this->autorizarGestionMenu();
        $producto = Producto::findOrFail($id);
        $this->productoEnEdicion = $id;
        $this->imagenUpload = null;
        $this->productoForm = [
            'categoria_id' => $producto->categoria_id,
            'nombre' => $producto->nombre,
            'descripcion' => $producto->descripcion ?? '',
            'precio' => (float) $producto->precio,
            'costo' => (float) $producto->costo,
            'area_cocina' => $producto->area_cocina,
            'imagen' => $producto->imagen ?? '',
        ];
        $this->mostrarModalProducto = true;
    }

    public function guardarProducto(): void
    {
        $this->autorizarGestionMenu();
        $this->validate([
            'productoForm.categoria_id' => 'required|exists:categorias,id',
            'productoForm.nombre' => 'required|string|min:2|max:150',
            'productoForm.precio' => 'required|numeric|gt:0',
            'productoForm.costo' => 'nullable|numeric|min:0',
            'productoForm.area_cocina' => 'required|in:sushi,caliente,barra,fria,postres',
            'productoForm.imagen' => 'nullable|string|max:500',
            'imagenUpload' => 'nullable|image|max:2048',
        ]);

        if ($this->imagenUpload) {
            $path = $this->imagenUpload->store('productos', 'public');
            $this->productoForm['imagen'] = $path;
        }

        try {
            if ($this->productoEnEdicion) {
                app(MenuService::class)->actualizarProducto(
                    Producto::findOrFail($this->productoEnEdicion),
                    $this->productoForm
                );
                $this->mensajeExito = '¡Producto "' . $this->productoForm['nombre'] . '" actualizado con éxito!';
            } else {
                app(MenuService::class)->crearProducto($this->productoForm);
                $this->mensajeExito = '¡Producto "' . $this->productoForm['nombre'] . '" creado con éxito en la carta!';
            }
        } catch (\InvalidArgumentException $e) {
            $this->addError('productoForm.nombre', $e->getMessage());
            return;
        }

        $this->mostrarModalProducto = false;
        $this->dispatch('notificacion', ['mensaje' => $this->mensajeExito, 'tipo' => 'success']);
    }

    public function toggleProducto(int $id): void
    {
        $this->autorizarGestionMenu();
        $producto = Producto::findOrFail($id);
        if ($producto->activo) {
            app(MenuService::class)->desactivarProducto($producto);
            $this->mensajeExito = "Producto '{$producto->nombre}' desactivado de la carta.";
            $this->dispatch('notificacion', ['mensaje' => $this->mensajeExito, 'tipo' => 'info']);
        } else {
            app(MenuService::class)->activarProducto($producto);
            $this->mensajeExito = "Producto '{$producto->nombre}' reactivado en la carta.";
            $this->dispatch('notificacion', ['mensaje' => $this->mensajeExito, 'tipo' => 'success']);
        }
    }

    public string $busqueda = '';

    public string $filtroArea = 'todas';

    public bool $soloInactivos = false;

    public function with(): array
    {
        $termino = trim($this->busqueda);

        return [
            'categorias' => Categoria::with(['productos' => function ($q) use ($termino) {
                if ($termino !== '') {
                    $q->where('nombre', 'like', "%{$termino}%");
                }
                if ($this->filtroArea !== 'todas') {
                    $q->where('area_cocina', $this->filtroArea);
                }
                if ($this->soloInactivos) {
                    $q->where('activo', false);
                }
                $q->orderBy('nombre');
            }])->orderBy('orden')->orderBy('nombre')->get(),
        ];
    }
}; ?>

<div class="space-y-6">
    <!-- Header Operativo (Aura Gastro Expressive OS) -->
    <header class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 bg-surface-container-lowest p-5 rounded-3xl border border-surface-container-highest shadow-sm">
        <div>
            <div class="flex items-center gap-2">
                <span class="material-symbols-outlined text-[24px] text-primary">restaurant_menu</span>
                <h1 class="text-xl font-extrabold tracking-tight text-on-surface">
                    Carta & Menú de Platos y Servicios
                </h1>
                <span class="rounded-full bg-secondary-container/50 px-2.5 py-0.5 text-[11px] font-bold text-on-secondary-container border border-secondary/30">
                    MEN-01
                </span>
            </div>
            <p class="text-xs text-on-surface-variant mt-0.5">
                Creación y administración en vivo de platos, bebidas, precios y estaciones de cocina
            </p>
        </div>
        <div class="flex items-center gap-2 flex-wrap">
            @if($this->puedeGestionarMenu())
                <button
                    wire:click="abrirNuevaCategoria"
                    type="button"
                    class="inline-flex items-center gap-2 rounded-xl border border-outline-variant/30 bg-surface-container-low px-3.5 py-2.5 text-xs font-bold text-on-surface hover:bg-surface-container-high active:scale-95 transition-all cursor-pointer shadow-sm"
                >
                    <span class="material-symbols-outlined text-[18px]">category</span>
                    <span>+ Nueva Categoría</span>
                </button>
                <button
                    wire:click="abrirNuevoProducto"
                    type="button"
                    id="btnNuevoProducto"
                    class="inline-flex items-center gap-2 rounded-xl bg-primary px-4 py-2.5 text-xs font-black text-on-primary shadow-md shadow-primary/25 hover:bg-primary-container transition-all active:scale-95 cursor-pointer"
                >
                    <span class="material-symbols-outlined text-[18px]">add_circle</span>
                    <span>+ Nuevo Producto</span>
                </button>
            @endif
            <a 
                href="{{ route('pos') }}" 
                wire:navigate
                class="inline-flex items-center gap-2 rounded-xl border border-outline-variant/30 bg-surface-container-lowest px-3.5 py-2.5 text-xs font-bold text-primary hover:bg-primary/10 transition-all active:scale-95 shadow-sm"
            >
                <span class="material-symbols-outlined text-[18px]">point_of_sale</span>
                <span>Ir al POS</span>
            </a>
        </div>
    </header>

    <!-- Barra de Búsqueda Rápida y Filtros de Estación / 86 -->
    <div class="bg-surface-container-lowest p-3.5 rounded-2xl border border-surface-container-highest shadow-sm flex flex-col sm:flex-row items-stretch sm:items-center justify-between gap-3">
        <div class="relative flex-1 max-w-md">
            <span class="material-symbols-outlined absolute left-3 top-1/2 -translate-y-1/2 text-[18px] text-on-surface-variant">search</span>
            <input
                type="search"
                wire:model.live.debounce.250ms="busqueda"
                placeholder="Buscar plato, bebida o servicio..."
                aria-label="Buscar en el menú"
                class="w-full pl-9 pr-3 py-2 rounded-xl border border-outline-variant/30 bg-surface-container-low text-xs font-semibold text-on-surface placeholder-on-surface-variant"
            />
        </div>
        <div class="flex items-center gap-2 flex-wrap">
            <select wire:model.live="filtroArea" aria-label="Filtrar por estación" class="rounded-xl border border-outline-variant/30 bg-surface-container-low px-3 py-2 text-xs font-bold text-on-surface">
                <option value="todas">Todas las estaciones</option>
                <option value="caliente">Cocina Caliente</option>
                <option value="fria">Cocina Fría</option>
                <option value="barra">Barra / Bebidas</option>
                <option value="postres">Postres</option>
            </select>
            <label class="inline-flex items-center gap-2 rounded-xl border border-outline-variant/30 bg-surface-container-low px-3 py-2 text-xs font-bold text-on-surface cursor-pointer select-none">
                <input type="checkbox" wire:model.live="soloInactivos" class="rounded text-primary focus:ring-primary" />
                <span>Solo agotados (86)</span>
            </label>
        </div>
    </div>

    @if($mensajeExito)
        <div class="flex items-center justify-between rounded-2xl bg-secondary-container/50 p-4 border border-secondary/30 text-on-secondary-container animate-fade-in">
            <div class="flex items-center gap-2 font-bold text-xs">
                <span class="material-symbols-outlined text-secondary text-[20px]">check_circle</span>
                <span>{{ $mensajeExito }}</span>
            </div>
            <button wire:click="$set('mensajeExito', null)" class="text-xs font-bold text-on-secondary-container/70 hover:text-on-secondary-container cursor-pointer">✕</button>
        </div>
    @endif

    <div class="h-1 w-full rounded-full bg-gradient-to-r from-primary via-primary-container to-secondary"></div>

    <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-5">
        @foreach($categorias as $categoria)
            <div class="bg-surface-container-lowest rounded-3xl p-5 border border-outline-variant/20 shadow-sm flex flex-col justify-between transition-all hover:shadow-md {{ $categoria->activo ? '' : 'opacity-60 bg-surface-container-low' }}"
                 @style(['border-top: 4px solid ' . ($categoria->color ?? '#e11d48')])>
                <div>
                    <div class="flex items-start justify-between gap-2">
                        <div class="flex items-center gap-3">
                            <div class="flex h-11 w-11 items-center justify-center rounded-2xl text-xl shadow-xs"
                                 @style(['background-color: ' . ($categoria->color ?? '#e11d48') . '1f', 'border: 1.5px solid ' . ($categoria->color ?? '#e11d48') . '40'])>
                                @if(preg_match('/^[a-z0-9_]+$/', $categoria->icono ?? ''))
                                    <span class="material-symbols-outlined text-[22px]">{{ $categoria->icono }}</span>
                                @else
                                    <span>{{ $categoria->icono ?? '🍽️' }}</span>
                                @endif
                            </div>
                            <div>
                                <h3 class="text-sm font-extrabold text-on-surface flex items-center gap-2">
                                    {{ $categoria->nombre }}
                                    <span class="rounded-full bg-surface-container-high px-2 py-0.5 text-[10px] font-mono text-on-surface-variant font-bold">
                                        {{ $categoria->productos->count() }} ítems
                                    </span>
                                </h3>
                                <div class="flex items-center gap-2 mt-0.5">
                                    <span class="text-[10px] font-mono text-on-surface-variant">slug: {{ $categoria->slug }}</span>
                                    <span class="inline-block w-2.5 h-2.5 rounded-full shadow-xs" @style(['background-color: ' . ($categoria->color ?? '#e11d48')]) title="Color POS: {{ $categoria->color ?? '#e11d48' }}"></span>
                                </div>
                            </div>
                        </div>
                        <div class="flex items-center gap-1">
                            @if(! $categoria->activo)
                                <span class="rounded-full bg-error/15 px-2 py-0.5 text-[9px] font-extrabold uppercase text-error">Inactiva</span>
                            @endif
                        @if($this->puedeGestionarMenu())
                            <button
                                wire:click="abrirNuevoProducto({{ $categoria->id }})"
                                class="inline-flex items-center justify-center h-8 w-8 rounded-xl bg-primary/10 text-primary hover:bg-primary hover:text-on-primary transition-all text-xs font-bold cursor-pointer"
                                title="Agregar producto a {{ $categoria->nombre }}"
                            >
                                <span class="material-symbols-outlined text-[16px]">add</span>
                            </button>
                        @endif
                        </div>
                    </div>

                    <div class="mt-4 space-y-2 max-h-[360px] overflow-y-auto pr-1">
                        @forelse($categoria->productos as $producto)
                            <div class="flex items-center justify-between rounded-2xl bg-surface-container-low px-3.5 py-2.5 border border-outline-variant/15 transition-all hover:border-outline-variant/30 {{ $producto->activo ? '' : 'opacity-55' }}">
                                <div class="flex items-center gap-3 min-w-0 flex-1 pr-2">
                                    <!-- Thumbnail Foto del Plato -->
                                    <div class="w-10 h-10 rounded-xl bg-surface-container-high overflow-hidden shrink-0 flex items-center justify-center border border-outline-variant/20 shadow-2xs">
                                        @if($producto->imagen_url)
                                            <img src="{{ $producto->imagen_url }}" alt="{{ $producto->nombre }}" class="w-full h-full object-cover">
                                        @else
                                            <span class="text-base leading-none">{{ $categoria->icono ?: '🍽️' }}</span>
                                        @endif
                                    </div>
                                    <div class="min-w-0 flex-1">
                                        <div class="flex items-center gap-1.5 flex-wrap">
                                            <span class="text-xs font-bold text-on-surface truncate">{{ $producto->nombre }}</span>
                                            @if(!$producto->activo)
                                                <span class="rounded-full bg-error/10 px-1.5 py-0.2 text-[9px] font-bold text-error">Inactivo</span>
                                            @endif
                                        </div>
                                        <div class="flex items-center gap-2 mt-0.5">
                                            <span class="rounded bg-surface-container-high px-1.5 py-0.2 text-[9px] text-on-surface-variant font-mono uppercase font-semibold">
                                                {{ $producto->area_cocina }}
                                            </span>
                                            @if($producto->costo > 0)
                                                <span class="text-[10px] text-on-surface-variant font-mono">
                                                    Costo: ${{ number_format((float) $producto->costo, 0, ',', '.') }}
                                                </span>
                                            @endif
                                        </div>
                                    </div>
                                </div>
                                <div class="flex items-center gap-2 shrink-0">
                                    <span class="text-xs font-black text-primary font-mono">${{ number_format((float) $producto->precio, 0, ',', '.') }}</span>
                                    @if($this->puedeGestionarMenu())
                                        <button 
                                            wire:click="abrirEditarProducto({{ $producto->id }})" 
                                            class="h-7 w-7 inline-flex items-center justify-center rounded-lg text-on-surface-variant hover:text-on-surface hover:bg-surface-container cursor-pointer transition"
                                            title="Editar {{ $producto->nombre }}"
                                        >
                                            <span class="material-symbols-outlined text-[16px]">edit</span>
                                        </button>
                                        <button 
                                            wire:click="toggleProducto({{ $producto->id }})" 
                                            class="h-7 w-7 inline-flex items-center justify-center rounded-lg text-on-surface-variant hover:text-primary hover:bg-surface-container cursor-pointer transition"
                                            title="{{ $producto->activo ? 'Desactivar de la carta' : 'Reactivar en la carta' }}"
                                        >
                                            <span class="material-symbols-outlined text-[16px] {{ $producto->activo ? 'text-on-surface-variant' : 'text-error' }}">
                                                {{ $producto->activo ? 'visibility_off' : 'visibility' }}
                                            </span>
                                        </button>
                                    @endif
                                </div>
                            </div>
                        @empty
                            <div class="rounded-xl border border-dashed border-outline-variant/30 p-4 text-center">
                                <p class="text-[11px] text-on-surface-variant italic">Sin productos en esta categoría.</p>
                                @if($this->puedeGestionarMenu())
                                    <button
                                        wire:click="abrirNuevoProducto({{ $categoria->id }})"
                                        class="mt-2 text-xs font-bold text-primary hover:underline inline-flex items-center gap-1 cursor-pointer"
                                    >
                                        <span class="material-symbols-outlined text-[14px]">add</span>
                                        <span>Crear primer plato aquí</span>
                                    </button>
                                @endif
                            </div>
                        @endforelse
                    </div>
                </div>

                @if($this->puedeGestionarMenu())
                    <div class="mt-5 pt-3 border-t border-outline-variant/15 flex items-center justify-between">
                        <button
                            wire:click="abrirEditarCategoria({{ $categoria->id }})"
                            class="inline-flex items-center gap-1 rounded-xl border border-outline-variant/30 bg-surface-container-low px-3 py-1.5 text-[11px] font-bold text-on-surface hover:bg-surface-container-high active:scale-95 transition-all cursor-pointer"
                        >
                            <span class="material-symbols-outlined text-[14px]">edit</span>
                            <span>Editar Categoría</span>
                        </button>
                        @if($categoria->activo)
                            <button
                                wire:click="toggleCategoria({{ $categoria->id }})"
                                class="inline-flex items-center gap-1 rounded-xl px-2.5 py-1.5 text-[11px] font-bold text-error bg-error/10 hover:bg-error/20 active:scale-95 transition-all cursor-pointer"
                            >
                                <span class="material-symbols-outlined text-[14px]">toggle_off</span>
                                <span>Desactivar</span>
                            </button>
                        @else
                            <button
                                wire:click="toggleCategoria({{ $categoria->id }})"
                                class="inline-flex items-center gap-1 rounded-xl px-2.5 py-1.5 text-[11px] font-bold text-secondary bg-secondary/10 hover:bg-secondary/20 active:scale-95 transition-all cursor-pointer"
                            >
                                <span class="material-symbols-outlined text-[14px]">toggle_on</span>
                                <span>Activar</span>
                            </button>
                        @endif
                    </div>
                @endif
            </div>
        @endforeach

        @if($this->puedeGestionarMenu())
            <!-- Quick Action Card: Nuevo Producto -->
            <button
                wire:click="abrirNuevoProducto"
                id="btnCardNuevoProducto"
                class="rounded-3xl border-2 border-dashed border-primary/40 bg-primary/5 p-6 flex flex-col items-center justify-center gap-2 text-primary hover:border-primary hover:bg-primary/10 transition-all min-h-[220px] cursor-pointer group shadow-xs"
            >
                <span class="material-symbols-outlined text-[44px] group-hover:scale-110 transition-transform">add_circle</span>
                <span class="text-sm font-extrabold">+ Nuevo Producto / Plato</span>
                <span class="text-[11px] text-on-surface-variant font-medium text-center">Crear corte, pasta, hamburguesa, entrada, postre o bebida</span>
            </button>

            <!-- Quick Action Card: Nueva Categoría -->
            <button
                wire:click="abrirNuevaCategoria"
                class="rounded-3xl border-2 border-dashed border-outline-variant/40 bg-surface-container-lowest p-6 flex flex-col items-center justify-center gap-2 text-on-surface-variant hover:border-primary hover:text-primary transition-all min-h-[220px] cursor-pointer group shadow-xs"
            >
                <span class="material-symbols-outlined text-[36px] group-hover:scale-110 transition-transform">add_box</span>
                <span class="text-xs font-bold">+ Nueva Categoría</span>
                <span class="text-[10px] text-on-surface-variant text-center">Crear una nueva sección en el menú</span>
            </button>
        @endif
    </div>

    <!-- Modal Categoría -->
    @if($mostrarModalCategoria)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-scrim/40 backdrop-blur-sm p-4 animate-fade-in">
            <div 
                x-data="{
                    mostrarPicker: false,
                    tabActiva: 'parrilla',
                    grupos: {
                        'parrilla': {
                            nombre: 'Parrilla & Carnes',
                            icono: '🥩',
                            emojis: ['🥩', '🍗', '🍖', '🥓', '🍔', '🌭', '🥪', '🌮', '🌯', '🧆', '🍲', '🥘']
                        },
                        'calientes': {
                            nombre: 'Wok & Ramen',
                            icono: '🍜',
                            emojis: ['🍜', '🍲', '🥟', '🍤', '🍛', '🥘', '🍢', '🥩', '🍗', '🍚', '🫕', '🥠']
                        },
                        'bebidas': {
                            nombre: 'Bebidas & Bar',
                            icono: '🍹',
                            emojis: ['🍹', '🍺', '🍵', '🍶', '🧋', '🥤', '🍷', '🍸', '☕', '🧃', '🧊', '🧉']
                        },
                        'postres': {
                            nombre: 'Postres & Dulces',
                            icono: '🍨',
                            emojis: ['🍨', '🍦', '🍰', '🍡', '🍮', '🧁', '🍩', '🍫', '🍓', '🥞', '🍧', '🍪']
                        },
                        'entradas': {
                            nombre: 'Entradas & Bowls',
                            icono: '🥗',
                            emojis: ['🥗', '🥑', '🍢', '🫛', '🌽', '🥜', '🍄', '🥦', '🥕', '🥔', '🧅', '🫒']
                        },
                        'especiales': {
                            nombre: 'Combos & Promos',
                            icono: '⭐',
                            emojis: ['⭐', '🔥', '✨', '👑', '🏷️', '🎯', '🚀', '💎', '🏆', '🎉', '⚡', '❤️']
                        }
                    },
                    seleccionar(emoji) {
                        $wire.set('categoriaForm.icono', emoji);
                    }
                }"
                class="w-full max-w-md rounded-3xl bg-surface-container-lowest p-6 shadow-2xl border border-outline-variant/20"
            >
                <div class="flex items-center justify-between border-b border-outline-variant/15 pb-3">
                    <div class="flex items-center gap-2">
                        <span class="material-symbols-outlined text-[22px] text-primary">{{ $categoriaEnEdicion ? 'edit' : 'category' }}</span>
                        <h3 class="text-base font-extrabold text-on-surface">
                            {{ $categoriaEnEdicion ? 'Editar Categoría' : 'Nueva Categoría' }}
                        </h3>
                    </div>
                    <button wire:click="$set('mostrarModalCategoria', false)" class="text-on-surface-variant hover:text-on-surface cursor-pointer">
                        <span class="material-symbols-outlined text-[20px]">close</span>
                    </button>
                </div>

                <div class="mt-4 space-y-3.5">
                    <div>
                        <label class="text-xs font-bold text-on-surface-variant">Nombre de la Categoría:</label>
                        <input type="text" wire:model="categoriaForm.nombre" class="mt-1 w-full rounded-xl border border-outline-variant/30 bg-surface-container-low p-2.5 text-xs text-on-surface focus:border-primary focus:ring-0" placeholder="Ej: Rollos Especiales, Bebidas, Postres..." />
                        @error('categoriaForm.nombre') <span class="text-xs text-error font-bold mt-1 block">{{ $message }}</span> @enderror
                    </div>

                    <!-- Selector de Color para POS -->
                    <div>
                        <div class="flex items-center justify-between mb-1.5">
                            <label class="text-xs font-bold text-on-surface-variant">Color Identificador (Botones y Tarjetas POS):</label>
                            <div class="flex items-center gap-2">
                                <span class="text-[11px] font-mono text-on-surface-variant font-bold" x-text="$wire.categoriaForm.color || '#e11d48'"></span>
                                <input type="color" wire:model.live="categoriaForm.color" class="w-6 h-6 rounded cursor-pointer border-0 bg-transparent" title="Color libre" />
                            </div>
                        </div>
                        <div class="flex flex-wrap gap-1.5 p-2 rounded-xl bg-surface-container-low border border-outline-variant/20">
                            @php
                                $coloresPos = [
                                    '#e11d48' => 'Rojo Frambuesa',
                                    '#ea580c' => 'Naranja',
                                    '#f59e0b' => 'Ámbar',
                                    '#10b981' => 'Esmeralda',
                                    '#06b6d4' => 'Cian',
                                    '#3b82f6' => 'Azul',
                                    '#6366f1' => 'Índigo',
                                    '#8b5cf6' => 'Violeta',
                                    '#ec4899' => 'Rosa',
                                    '#64748b' => 'Pizarra',
                                ];
                            @endphp
                            @foreach ($coloresPos as $hexColor => $nombreColor)
                                <button
                                    type="button"
                                    wire:click="$set('categoriaForm.color', '{{ $hexColor }}')"
                                    class="w-7 h-7 rounded-lg transition-all relative flex items-center justify-center shadow-xs cursor-pointer {{ ($categoriaForm['color'] ?? '#e11d48') === $hexColor ? 'ring-2 ring-offset-2 ring-primary scale-110' : 'hover:scale-105 opacity-80 hover:opacity-100' }}"
                                    @style(['background-color: ' . $hexColor])
                                    title="{{ $nombreColor }}"
                                >
                                    @if (($categoriaForm['color'] ?? '#e11d48') === $hexColor)
                                        <span class="material-symbols-outlined text-white text-[13px] drop-shadow">check</span>
                                    @endif
                                </button>
                            @endforeach
                        </div>
                        <span class="text-[10px] text-on-surface-variant mt-1 block">Los meseros y cajeros verán este color en el POS para identificar la categoría de un vistazo.</span>
                    </div>

                    <div class="grid grid-cols-2 gap-3 items-end">
                        <div>
                            <label class="text-xs font-bold text-on-surface-variant block mb-1">Ícono (Emoji):</label>
                            <div class="flex items-center gap-1.5">
                                <!-- Botón activador del selector con preview -->
                                <button
                                    type="button"
                                    @click="mostrarPicker = !mostrarPicker"
                                    class="flex-1 h-11 rounded-xl border border-outline-variant/30 bg-surface-container-low px-2 flex items-center justify-between hover:border-primary hover:bg-primary/5 transition-all shadow-xs cursor-pointer group"
                                    title="Abrir selector de íconos"
                                >
                                    <div class="flex items-center gap-2">
                                        <span class="text-2xl group-hover:scale-110 transition-transform" x-text="$wire.categoriaForm.icono || '🍣'"></span>
                                        <span class="text-[11px] font-bold text-on-surface-variant group-hover:text-primary">Elegir</span>
                                    </div>
                                    <span class="material-symbols-outlined text-[18px] text-on-surface-variant group-hover:text-primary transition-transform" :class="mostrarPicker ? 'rotate-180' : ''">expand_more</span>
                                </button>
                                
                                <!-- Input manual para escritura o pegado de emoji personalizado -->
                                <div class="w-12">
                                    <input
                                        type="text"
                                        wire:model.live="categoriaForm.icono"
                                        maxlength="5"
                                        class="h-11 w-full rounded-xl border border-outline-variant/30 bg-surface-container-low p-1 text-center text-lg text-on-surface focus:border-primary focus:ring-0"
                                        placeholder="🍣"
                                        title="O escribe/pega tu emoji personalizado aquí"
                                    />
                                </div>
                            </div>
                        </div>
                        <div>
                            <label class="text-xs font-bold text-on-surface-variant block mb-1">Orden de Visualización:</label>
                            <input type="number" wire:model="categoriaForm.orden" class="h-11 w-full rounded-xl border border-outline-variant/30 bg-surface-container-low p-2.5 text-xs text-on-surface focus:border-primary focus:ring-0" min="0" />
                        </div>
                    </div>

                    <!-- Frecuentes: acceso de 1 solo toque -->
                    <div class="flex items-center justify-between gap-1 p-1.5 rounded-xl bg-surface-container-low border border-outline-variant/20">
                        <span class="text-[10px] font-bold text-on-surface-variant px-1">Frecuentes:</span>
                        <div class="flex items-center gap-1 flex-wrap">
                            <template x-for="rapido in ['🍣', '🍱', '🍜', '🍹', '🍨', '🥟', '🥗', '⭐']" :key="rapido">
                                <button
                                    type="button"
                                    @click="seleccionar(rapido)"
                                    :class="$wire.categoriaForm.icono === rapido ? 'bg-primary/20 ring-2 ring-primary scale-110' : 'hover:bg-surface-container-high hover:scale-110'"
                                    class="h-7 w-7 rounded-lg flex items-center justify-center text-base transition-all cursor-pointer"
                                    :title="'Seleccionar ' + rapido"
                                >
                                    <span x-text="rapido"></span>
                                </button>
                            </template>
                        </div>
                    </div>

                    <!-- Panel Expandible de Selección Categorizada -->
                    <div
                        x-show="mostrarPicker"
                        x-cloak
                        x-transition:enter="transition ease-out duration-200"
                        x-transition:enter-start="opacity-0 -translate-y-2 scale-98"
                        x-transition:enter-end="opacity-100 translate-y-0 scale-100"
                        x-transition:leave="transition ease-in duration-150"
                        x-transition:leave-start="opacity-100 translate-y-0 scale-100"
                        x-transition:leave-end="opacity-0 -translate-y-2 scale-98"
                        class="rounded-2xl border border-outline-variant/30 bg-surface-container-low p-3 shadow-inner space-y-2.5 animate-fade-in"
                    >
                        <!-- Pestañas temáticas -->
                        <div class="flex items-center gap-1 overflow-x-auto pb-1 scrollbar-none">
                            <template x-for="(grupo, key) in grupos" :key="key">
                                <button
                                    type="button"
                                    @click="tabActiva = key"
                                    :class="tabActiva === key ? 'bg-primary text-on-primary font-bold shadow-xs' : 'bg-surface-container-high text-on-surface-variant hover:text-on-surface'"
                                    class="flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-[11px] whitespace-nowrap transition-all cursor-pointer"
                                >
                                    <span x-text="grupo.icono"></span>
                                    <span x-text="grupo.nombre"></span>
                                </button>
                            </template>
                        </div>

                        <!-- Grilla de íconos -->
                        <div class="grid grid-cols-6 gap-1.5 p-1 bg-surface-container-lowest rounded-xl border border-outline-variant/15 max-h-36 overflow-y-auto">
                            <template x-for="emoji in (grupos[tabActiva]?.emojis || [])" :key="emoji">
                                <button
                                    type="button"
                                    @click="seleccionar(emoji)"
                                    :class="$wire.categoriaForm.icono === emoji ? 'bg-primary/20 ring-2 ring-primary scale-110' : 'hover:bg-primary/10 hover:scale-115'"
                                    class="h-10 rounded-lg flex items-center justify-center text-xl transition-all cursor-pointer"
                                    :title="'Elegir ' + emoji"
                                >
                                    <span x-text="emoji"></span>
                                </button>
                            </template>
                        </div>

                        <!-- Pie del selector -->
                        <div class="flex items-center justify-between pt-1 border-t border-outline-variant/15 text-[11px] text-on-surface-variant">
                            <span class="flex items-center gap-1">
                                Seleccionado: <strong class="text-base text-on-surface" x-text="$wire.categoriaForm.icono || 'Ninguno'"></strong>
                            </span>
                            <button
                                type="button"
                                @click="mostrarPicker = false"
                                class="text-xs font-bold text-primary hover:underline cursor-pointer"
                            >
                                Listo ✓
                            </button>
                        </div>
                    </div>
                </div>

                <div class="mt-6 grid grid-cols-2 gap-2">
                    <button wire:click="$set('mostrarModalCategoria', false)" class="rounded-2xl border border-outline-variant/30 bg-surface-container-high py-3 text-xs font-extrabold text-on-surface-variant hover:text-on-surface cursor-pointer">
                        Cancelar
                    </button>
                    <button wire:click="guardarCategoria" class="rounded-2xl bg-primary py-3 text-xs font-black text-on-primary shadow-md hover:bg-primary-container cursor-pointer">
                        ✓ Guardar Categoría
                    </button>
                </div>
            </div>
        </div>
    @endif

    <!-- Modal Producto / Servicio -->
    @if($mostrarModalProducto)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-scrim/40 backdrop-blur-sm p-4 animate-fade-in">
            <div class="w-full max-w-lg rounded-3xl bg-surface-container-lowest p-6 shadow-2xl border border-outline-variant/20">
                <div class="flex items-center justify-between border-b border-outline-variant/15 pb-3">
                    <div class="flex items-center gap-2">
                        <span class="material-symbols-outlined text-[22px] text-primary">ramen_dining</span>
                        <h3 class="text-base font-extrabold text-on-surface">
                            {{ $productoEnEdicion ? 'Editar Producto / Servicio' : 'Nuevo Producto / Servicio' }}
                        </h3>
                    </div>
                    <button wire:click="$set('mostrarModalProducto', false)" class="text-on-surface-variant hover:text-on-surface cursor-pointer">
                        <span class="material-symbols-outlined text-[20px]">close</span>
                    </button>
                </div>

                <div class="mt-4 space-y-3.5">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="text-xs font-bold text-on-surface-variant">Categoría:</label>
                            <select wire:model="productoForm.categoria_id" class="mt-1 w-full rounded-xl border border-outline-variant/30 bg-surface-container-low px-2.5 py-2 text-xs font-bold text-on-surface focus:border-primary focus:ring-0">
                                <option value="">Seleccionar Categoría...</option>
                                @foreach($categorias->where('activo', true) as $categoria)
                                    <option value="{{ $categoria->id }}">{{ $categoria->icono }} {{ $categoria->nombre }}</option>
                                @endforeach
                            </select>
                            @error('productoForm.categoria_id') <span class="text-xs text-error font-bold mt-1 block">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="text-xs font-bold text-on-surface-variant">Área de Preparación / Cocina:</label>
                            <select wire:model="productoForm.area_cocina" class="mt-1 w-full rounded-xl border border-outline-variant/30 bg-surface-container-low px-2.5 py-2 text-xs font-bold text-on-surface focus:border-primary focus:ring-0">
                                <option value="caliente">Cocina Caliente & Parrilla</option>
                                <option value="fria">Cocina Fría & Entradas</option>
                                <option value="postres">Estación de Postres</option>
                                <option value="barra">Barra & Bebidas</option>
                                <option value="sushi">Cocina Especial</option>
                            </select>
                            @error('productoForm.area_cocina') <span class="text-xs text-error font-bold mt-1 block">{{ $message }}</span> @enderror
                        </div>
                    </div>

                    <div>
                        <label class="text-xs font-bold text-on-surface-variant">Nombre del Producto / Plato:</label>
                        <input 
                            type="text" 
                            wire:model="productoForm.nombre" 
                            id="inputNombreProducto"
                            class="mt-1 w-full rounded-xl border border-outline-variant/30 bg-surface-container-low p-2.5 text-xs text-on-surface focus:border-primary focus:ring-0" 
                            placeholder="Ej: Dragon Roll Especial, Cerveza Sapporo, Nigiri Salmón..." 
                        />
                        @error('productoForm.nombre') <span class="text-xs text-error font-bold mt-1 block">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <label class="text-xs font-bold text-on-surface-variant">Descripción / Ingredientes (Opcional):</label>
                        <textarea 
                            wire:model="productoForm.descripcion" 
                            id="inputDescripcionProducto"
                            rows="2" 
                            class="mt-1 w-full rounded-xl border border-outline-variant/30 bg-surface-container-low p-2.5 text-xs text-on-surface focus:border-primary focus:ring-0" 
                            placeholder="Ingredientes clave, preparación o notas para los comensales..."
                        ></textarea>
                    </div>

                    <!-- Fotografía del Platillo (Referencia Visual para POS Táctil) -->
                    <div class="rounded-2xl border border-outline-variant/30 bg-surface-container-low p-3.5 space-y-2.5">
                        <div class="flex items-center justify-between">
                            <label class="text-xs font-bold text-on-surface flex items-center gap-1.5">
                                <span class="material-symbols-outlined text-[18px] text-primary">add_photo_alternate</span>
                                <span>Fotografía del Plato (Referencia POS Táctil):</span>
                            </label>
                            @if($imagenUpload || !empty($productoForm['imagen']))
                                <button 
                                    type="button" 
                                    wire:click="$set('imagenUpload', null); $set('productoForm.imagen', '')"
                                    class="text-[10px] font-bold text-error hover:underline cursor-pointer"
                                >
                                    ✕ Quitar foto
                                </button>
                            @endif
                        </div>

                        <div class="flex items-center gap-3">
                            <!-- Preview Box -->
                            <div class="w-16 h-16 rounded-xl border border-outline-variant/40 bg-surface-container-lowest overflow-hidden shrink-0 flex items-center justify-center shadow-2xs relative">
                                @if($imagenUpload)
                                    <img src="{{ $imagenUpload->temporaryUrl() }}" alt="Preview" class="w-full h-full object-cover">
                                @elseif(!empty($productoForm['imagen']))
                                    @php
                                        $previewUrl = (str_starts_with($productoForm['imagen'], 'http') || str_starts_with($productoForm['imagen'], '/'))
                                            ? $productoForm['imagen'] 
                                            : asset('storage/' . $productoForm['imagen']);
                                    @endphp
                                    <img src="{{ $previewUrl }}" alt="Preview" class="w-full h-full object-cover">
                                @else
                                    <span class="material-symbols-outlined text-[28px] text-on-surface-variant/40">image</span>
                                @endif
                            </div>

                            <div class="flex-1 space-y-1.5 min-w-0">
                                <!-- Upload Input -->
                                <input 
                                    type="file" 
                                    wire:model="imagenUpload" 
                                    accept="image/png,image/jpeg,image/webp" 
                                    id="inputSubirImagenPlato"
                                    class="block w-full text-[11px] text-on-surface-variant file:mr-2 file:py-1 file:px-2.5 file:rounded-lg file:border-0 file:text-[11px] file:font-bold file:bg-primary file:text-on-primary hover:file:bg-primary-container cursor-pointer"
                                />
                                <div wire:loading wire:target="imagenUpload" class="text-[10px] text-primary font-bold animate-pulse">
                                    Subiendo imagen...
                                </div>
                                @error('imagenUpload') <span class="text-xs text-error font-bold block">{{ $message }}</span> @enderror

                                <!-- Or URL Input -->
                                <div class="relative">
                                    <input 
                                        type="text" 
                                        wire:model.live.debounce.300ms="productoForm.imagen" 
                                        id="inputUrlImagenPlato"
                                        placeholder="O escribe URL directa de imagen (https://...)" 
                                        class="w-full rounded-lg border border-outline-variant/30 bg-surface-container-lowest px-2.5 py-1 text-[11px] text-on-surface placeholder:text-on-surface-variant/60 focus:border-primary focus:ring-0"
                                    />
                                </div>
                                @error('productoForm.imagen') <span class="text-xs text-error font-bold block">{{ $message }}</span> @enderror
                            </div>
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="text-xs font-bold text-on-surface-variant">Precio Venta al Público (COP):</label>
                            <div class="relative mt-1">
                                <span class="absolute left-3 top-2.5 text-xs font-bold text-on-surface-variant">$</span>
                                <input 
                                    type="text" 
                                    inputmode="decimal" 
                                    data-miles data-decimales="0"
                                    min="0" 
                                    wire:model="productoForm.precio" 
                                    id="inputPrecioProducto"
                                    class="w-full rounded-xl border border-outline-variant/30 bg-surface-container-low py-2.5 pl-7 pr-3 text-xs font-mono font-bold text-on-surface focus:border-primary focus:ring-0" 
                                    placeholder="42000" 
                                />
                            </div>
                            @error('productoForm.precio') <span class="text-xs text-error font-bold mt-1 block">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label class="text-xs font-bold text-on-surface-variant">Costo Insumos / Escandallo (COP):</label>
                            <div class="relative mt-1">
                                <span class="absolute left-3 top-2.5 text-xs font-bold text-on-surface-variant">$</span>
                                <input 
                                    type="text" 
                                    inputmode="decimal" 
                                    data-miles data-decimales="0"
                                    min="0" 
                                    wire:model="productoForm.costo" 
                                    id="inputCostoProducto"
                                    class="w-full rounded-xl border border-outline-variant/30 bg-surface-container-low py-2.5 pl-7 pr-3 text-xs font-mono font-bold text-on-surface focus:border-primary focus:ring-0" 
                                    placeholder="15000" 
                                />
                            </div>
                            @error('productoForm.costo') <span class="text-xs text-error font-bold mt-1 block">{{ $message }}</span> @enderror
                        </div>
                    </div>
                </div>

                <div class="mt-6 grid grid-cols-2 gap-3">
                    <button wire:click="$set('mostrarModalProducto', false)" type="button" class="rounded-2xl border border-outline-variant/30 bg-surface-container-high py-3 text-xs font-extrabold text-on-surface-variant hover:text-on-surface cursor-pointer">
                        Cancelar
                    </button>
                    <button wire:click="guardarProducto" type="button" id="btnGuardarProducto" class="rounded-2xl bg-primary py-3 text-xs font-black text-on-primary shadow-md hover:bg-primary-container cursor-pointer transition-all">
                        ✓ Guardar Producto
                    </button>
                </div>
            </div>
        </div>
    @endif
</div>
