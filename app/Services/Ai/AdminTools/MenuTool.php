<?php

namespace App\Services\Ai\AdminTools;

use App\Models\Categoria;
use App\Models\Producto;
use App\Models\User;
use App\Services\Ai\AdminTools\Contracts\AdminAiToolInterface;
use App\Services\AuditoriaService;
use App\Services\MenuService;
use Illuminate\Support\Str;
use InvalidArgumentException;

class MenuTool implements AdminAiToolInterface
{
    public function __construct(
        protected MenuService $menuService
    ) {}

    public function name(): string
    {
        return 'gestionar_menu';
    }

    public function etiqueta(): string
    {
        return 'Gestión de Menú (Platos y Categorías)';
    }

    public function icono(): string
    {
        return 'restaurant_menu';
    }

    public function descripcion(): string
    {
        return 'Crea un nuevo plato/bebida, crea una categoría de menú, actualiza el precio de un producto o lo activa/desactiva (86).';
    }

    public function soloAdmin(): bool
    {
        return false;
    }

    public function declaracionGemini(): array
    {
        return [
            'name' => $this->name(),
            'description' => $this->descripcion().' Siempre genera un borrador para confirmación del usuario antes de guardar.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'operacion' => [
                        'type' => 'string',
                        'description' => 'Operación: crear_producto, crear_categoria, actualizar_precio, cambiar_estado_86',
                    ],
                    'nombre' => [
                        'type' => 'string',
                        'description' => 'Nombre del plato, bebida o categoría',
                    ],
                    'categoria' => [
                        'type' => 'string',
                        'description' => 'Nombre de la categoría del menú (ej. Entradas, Parrilla, Bebidas, Postres)',
                    ],
                    'precio' => [
                        'type' => 'number',
                        'description' => 'Precio de venta en pesos (ej. 58000)',
                    ],
                    'area_cocina' => [
                        'type' => 'string',
                        'description' => 'Estación de preparación: caliente, fria, bar, parrilla, postres',
                    ],
                    'descripcion' => [
                        'type' => 'string',
                        'description' => 'Descripción comercial corta del plato',
                    ],
                    'activo' => [
                        'type' => 'boolean',
                        'description' => 'true para activar el plato, false para agotarlo (86)',
                    ],
                ],
                'required' => ['operacion'],
            ],
        ];
    }

    public function camposDefinicion(array $datosActuales = []): array
    {
        $operacion = (string) ($datosActuales['operacion'] ?? 'crear_producto');

        if ($operacion === 'crear_categoria') {
            return [
                [
                    'key' => 'nombre',
                    'label' => 'Nombre de la categoría',
                    'type' => 'text',
                    'required' => true,
                    'pregunta' => '¿Cómo se llamará la nueva categoría del menú? (ej. *Parrilla*, *Coctelería*, *Postres*)',
                    'placeholder' => 'Ej. Parrilla Gourmet',
                ],
                [
                    'key' => 'icono',
                    'label' => 'Ícono / Emoji',
                    'type' => 'text',
                    'required' => false,
                    'placeholder' => '🍽️',
                ],
            ];
        }

        if ($operacion === 'actualizar_precio') {
            return [
                [
                    'key' => 'nombre',
                    'label' => 'Plato existente',
                    'type' => 'text',
                    'required' => true,
                    'pregunta' => '¿A qué plato o bebida le deseas cambiar el precio?',
                ],
                [
                    'key' => 'precio',
                    'label' => 'Nuevo precio (COP)',
                    'type' => 'number',
                    'required' => true,
                    'pregunta' => '¿Cuál será el nuevo precio de venta?',
                ],
            ];
        }

        if ($operacion === 'cambiar_estado_86') {
            return [
                [
                    'key' => 'nombre',
                    'label' => 'Plato existente',
                    'type' => 'text',
                    'required' => true,
                    'pregunta' => '¿Qué plato deseas marcar como agotado (86) o reactivar?',
                ],
                [
                    'key' => 'activo',
                    'label' => 'Estado en carta',
                    'type' => 'select',
                    'required' => true,
                    'options' => [
                        '0' => 'Agotado / Desactivado (86)',
                        '1' => 'Disponible / Activo',
                    ],
                    'pregunta' => '¿Deseas dejarlo **Agotado (86)** o **Activo**?',
                ],
            ];
        }

        $categorias = Categoria::where('activo', true)->orderBy('nombre')->pluck('nombre')->all();
        $ejCategorias = ! empty($categorias) ? implode(', ', array_slice($categorias, 0, 5)) : 'Entradas, Platos Fuertes, Bebidas, Postres';

        return [
            [
                'key' => 'nombre',
                'label' => 'Nombre del plato o bebida',
                'type' => 'text',
                'required' => true,
                'pregunta' => '¿Cuál es el **nombre** del nuevo plato o bebida?',
                'placeholder' => 'Ej. Lomo Saltado Peruano',
            ],
            [
                'key' => 'categoria',
                'label' => 'Categoría del menú',
                'type' => 'text',
                'required' => true,
                'pregunta' => "¿En qué **categoría** lo ubicamos? (Existentes: *{$ejCategorias}*; si no existe, la creo automáticamente)",
                'placeholder' => 'Ej. Platos Fuertes',
            ],
            [
                'key' => 'precio',
                'label' => 'Precio de venta (COP)',
                'type' => 'number',
                'required' => true,
                'pregunta' => '¿Qué **precio de venta** tendrá? (ej. *58000* o *\$58.000*)',
                'placeholder' => '58000',
            ],
            [
                'key' => 'area_cocina',
                'label' => 'Estación de cocina / KDS',
                'type' => 'select',
                'required' => true,
                'options' => [
                    'caliente' => 'Cocina Caliente',
                    'fria' => 'Cocina Fría / Sushi',
                    'parrilla' => 'Parrilla / Brasas',
                    'bar' => 'Bar / Bebidas',
                    'postres' => 'Pastelería / Postres',
                ],
                'pregunta' => '¿A qué **estación de cocina** se envía la comanda? (*caliente*, *fría*, *parrilla*, *bar* o *postres*)',
            ],
            [
                'key' => 'descripcion',
                'label' => 'Descripción comercial (opcional)',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'Breve descripción para el menú digital y QR',
            ],
        ];
    }

    public function coincideIntencion(string $mensajeNormalizado): bool
    {
        $patrones = [
            '/(?:agregar|agrega|añadir|añade|anadir|anade|crear|crea|nuevo|nueva|registrar|registra|meter|subir).{0,35}(?:plato|producto|bebida|coctel|cóctel|postre|entrada|al men[uú]|en el men[uú]|a la carta)/iu',
            '/(?:agregar|agrega|añadir|añade|anadir|anade|crear|crea|nueva|registrar|registra).{0,25}(?:categor[ií]a)/iu',
            '/(?:cambiar|cambia|actualizar|actualiza|subir|sube|bajar|baja|modificar|modifica).{0,25}precio/iu',
            '/(?:poner|pon|marcar|marca|dejar|deja).{0,20}(?:en 86|agotad[oa]|desactivad[oa])|(?:desactivar|desactiva|activar|activa|reactivar|reactiva).{0,20}(?:plato|producto|bebida)/iu',
        ];

        foreach ($patrones as $patron) {
            if (preg_match($patron, $mensajeNormalizado) === 1) {
                return true;
            }
        }

        return false;
    }

    public function intentarExtraerDeTexto(string $mensaje, array $datosActuales = []): array
    {
        $datos = $datosActuales;
        $norm = Str::lower(trim($mensaje));

        if (empty($datos['operacion'])) {
            if (preg_match('/categor[ií]a/iu', $norm) && ! preg_match('/plato|producto|bebida|precio/iu', $norm)) {
                $datos['operacion'] = 'crear_categoria';
            } elseif (preg_match('/(?:cambiar|actualizar|subir|bajar|modificar).{0,25}precio/iu', $norm)) {
                $datos['operacion'] = 'actualizar_precio';
            } elseif (preg_match('/(?:en 86|agotad[oa]|desactivar|reactivar|activar).{0,25}(?:plato|producto|bebida|men[uú])|(?:en 86|agotad[oa])/iu', $norm)) {
                $datos['operacion'] = 'cambiar_estado_86';
                $datos['activo'] = preg_match('/\b(?:reactivar|activar|disponible)\b/iu', $norm) ? '1' : '0';
            } else {
                $datos['operacion'] = 'crear_producto';
            }
        }

        // Extraer precio (ej. "$58.000", "58000", "a 45.500", "precio 32000")
        if (preg_match('/(?:\$|precio\s*(?:de|:)?\s*|a\s+)(\d{1,3}(?:[.,]\d{3})+|\d{4,7})(?:\s*k)?\b/iu', $mensaje, $m)) {
            $limpio = preg_replace('/[^\d]/', '', $m[1]);
            if (is_string($limpio) && (int) $limpio > 0) {
                $datos['precio'] = (int) $limpio;
            }
        } elseif (empty($datos['precio']) && preg_match('/^\s*\$?\s*(\d{1,3}(?:[.,]\d{3})+|\d{4,7})\s*$/u', $mensaje, $m)) {
            $limpio = preg_replace('/[^\d]/', '', $m[1]);
            if (is_string($limpio) && (int) $limpio > 0) {
                $datos['precio'] = (int) $limpio;
            }
        }

        // Extraer estación de cocina
        if (preg_match('/\b(parrilla|brasas|asador)\b/iu', $norm)) {
            $datos['area_cocina'] = 'parrilla';
        } elseif (preg_match('/\b(cocina\s+fr[ií]a|fr[ií]a|frio|sushi|ensaladas)\b/iu', $norm)) {
            $datos['area_cocina'] = 'fria';
        } elseif (preg_match('/\b(bar|barra|cocteler[ií]a|bebidas)\b/iu', $norm)) {
            $datos['area_cocina'] = 'bar';
        } elseif (preg_match('/\b(postres?|pasteler[ií]a|reposter[ií]a)\b/iu', $norm)) {
            $datos['area_cocina'] = 'postres';
        } elseif (preg_match('/\b(cocina\s+caliente|caliente|cocina)\b/iu', $norm)) {
            $datos['area_cocina'] = 'caliente';
        }

        // Extraer categoría explícita ("en categoría X", "en la categoría X", "en Parrilla")
        if (preg_match('/(?:en\s+la\s+categor[ií]a|categor[ií]a)\s+["\']?([A-Za-zÁÉÍÓÚÑáéíóúñ0-9\s\-]{2,40})["\']?(?=\s+(?:a|con|precio|estaci[oó]n|en\s+cocina|,|\.|$))/iu', $mensaje, $m)) {
            $datos['categoria'] = trim($m[1]);
        } else {
            // Buscar coincidencia con categorías existentes en BD
            $categoriasExistentes = Categoria::where('activo', true)->pluck('nombre')->all();
            foreach ($categoriasExistentes as $catNombre) {
                if (preg_match('/\b'.preg_quote(Str::lower($catNombre), '/').'\b/u', $norm)) {
                    $datos['categoria'] = $catNombre;
                    break;
                }
            }
        }

        // Extraer nombre si viene con patrón "llamado X", "plato X", "agrega X en/a"
        if (empty($datos['nombre'])) {
            if (preg_match('/(?:llamad[oa]|nombre(?:\s+es)?|:)\s*["\']?([A-Za-zÁÉÍÓÚÑáéíóúñ0-9\s\-]{3,60})["\']?(?=\s+(?:en\s+|a\s+\$?|precio|con\s+|estaci[oó]n|,|\.|$))/iu', $mensaje, $m)) {
                $datos['nombre'] = trim($m[1]);
            } elseif (preg_match('/(?:agrega|agregar|crea|crear|añade|añadir)\s+(?:el\s+plato\s+|la\s+bebida\s+|el\s+producto\s+|la\s+categor[ií]a\s+)?["\']?([A-Za-zÁÉÍÓÚÑáéíóúñ0-9\s\-]{3,55})["\']?(?=\s+(?:en\s+|a\s+\$?\d|precio|por\s+\$?\d))/iu', $mensaje, $m)) {
                $candidato = trim($m[1]);
                if (! preg_match('/^(?:un|una|nuevo|nueva|al\s+men[uú]|plato|producto|bebida|categor[ií]a)$/iu', $candidato)) {
                    $datos['nombre'] = preg_replace('/^(?:un|una)\s+(?:nuevo|nueva)\s+(?:plato|producto|bebida)\s+/iu', '', $candidato);
                }
            }
        }

        // Si ya hay un borrador recolectando y el usuario responde directamente con un texto corto
        // para el primer campo faltante, lo asignamos limpiamente.
        if (! empty($datosActuales)) {
            $datos = $this->asignarRespuestaCortaASiguienteCampo($mensaje, $datos);
        }

        return $datos;
    }

    public function validarYNormalizar(array $datos, User $usuario): array
    {
        $operacion = (string) ($datos['operacion'] ?? 'crear_producto');
        $datos['operacion'] = $operacion;

        // Default inteligente de estación si es crear_producto y no se ha dado pero ya hay nombre/precio/categoría
        if ($operacion === 'crear_producto' && empty($datos['area_cocina']) && ! empty($datos['categoria'])) {
            $catLower = Str::lower((string) $datos['categoria']);
            if (str_contains($catLower, 'bebida') || str_contains($catLower, 'coctel') || str_contains($catLower, 'licor')) {
                $datos['area_cocina'] = 'bar';
            } elseif (str_contains($catLower, 'postre') || str_contains($catLower, 'dulce')) {
                $datos['area_cocina'] = 'postres';
            } elseif (str_contains($catLower, 'parrilla') || str_contains($catLower, 'carne') || str_contains($catLower, 'asado')) {
                $datos['area_cocina'] = 'parrilla';
            } elseif (str_contains($catLower, 'sushi') || str_contains($catLower, 'ensalada') || str_contains($catLower, 'fría') || str_contains($catLower, 'fria')) {
                $datos['area_cocina'] = 'fria';
            }
        }

        $campos = $this->camposDefinicion($datos);
        $faltantes = [];
        $errores = [];
        $alertas = [];

        foreach ($campos as $campo) {
            $k = $campo['key'];
            $val = $datos[$k] ?? null;
            if ($campo['required'] && ($val === null || $val === '')) {
                $faltantes[] = $campo;
            }
        }

        if (isset($datos['precio']) && $datos['precio'] !== '' && (float) $datos['precio'] <= 0) {
            $errores[] = 'El precio debe ser mayor a cero.';
        }

        if ($operacion === 'crear_producto' && ! empty($datos['categoria'])) {
            $catExiste = Categoria::whereRaw('LOWER(nombre) = ?', [Str::lower(trim((string) $datos['categoria']))])->exists();
            if (! $catExiste) {
                $alertas[] = "La categoría '{$datos['categoria']}' no existe aún; se creará automáticamente al confirmar.";
            }
        }

        if (in_array($operacion, ['actualizar_precio', 'cambiar_estado_86'], true) && ! empty($datos['nombre'])) {
            $prod = $this->buscarProductoPorNombre((string) $datos['nombre']);
            if (! $prod) {
                $errores[] = "No encontré ningún plato en la carta que coincida con '{$datos['nombre']}'.";
            } else {
                $datos['producto_id'] = $prod->id;
                $datos['nombre'] = $prod->nombre;
            }
        }

        $resumen = $this->construirResumen($operacion, $datos);

        return [
            'datos' => $datos,
            'faltantes' => $faltantes,
            'errores' => $errores,
            'resumen' => $resumen,
            'alertas' => $alertas,
        ];
    }

    public function ejecutar(array $datos, User $usuario): array
    {
        $operacion = (string) ($datos['operacion'] ?? 'crear_producto');

        if ($operacion === 'crear_categoria') {
            $categoria = $this->menuService->crearCategoria([
                'nombre' => trim((string) $datos['nombre']),
                'icono' => ! empty($datos['icono']) ? (string) $datos['icono'] : '🍽️',
                'activo' => true,
            ]);

            $this->auditar($usuario, 'ai_copilot.categoria_creada', 'categoria', $categoria->id, "Categoría '{$categoria->nombre}' creada desde Copiloto IA.");

            return [
                'mensaje' => "✅ Categoría **{$categoria->nombre}** creada exitosamente y ya disponible en el menú.",
                'entidad' => 'categoria',
                'entidad_id' => $categoria->id,
                'accion_rapida' => [
                    'etiqueta' => 'Ver en Gestión de Menú',
                    'url' => '/menu',
                    'icono' => 'restaurant_menu',
                ],
                'reversible' => [
                    'tipo' => 'categoria',
                    'entidad_id' => $categoria->id,
                    'etiqueta' => "Desactivar categoría '{$categoria->nombre}'",
                ],
            ];
        }

        if ($operacion === 'actualizar_precio') {
            $producto = $this->buscarProductoPorNombre((string) ($datos['nombre'] ?? ''), (int) ($datos['producto_id'] ?? 0));
            if (! $producto) {
                throw new InvalidArgumentException('No se encontró el producto indicado para actualizar el precio.');
            }
            $precioAnterior = (float) $producto->precio;
            $nuevoPrecio = (float) $datos['precio'];
            $producto = $this->menuService->actualizarProducto($producto, ['precio' => $nuevoPrecio]);

            $this->auditar($usuario, 'ai_copilot.producto_precio_actualizado', 'producto', $producto->id, "Precio de '{$producto->nombre}' actualizado de {$precioAnterior} a {$nuevoPrecio} desde Copiloto IA.");

            return [
                'mensaje' => '✅ Precio de **'.$producto->nombre.'** actualizado de **$'.number_format($precioAnterior, 0, ',', '.').'** a **$'.number_format($nuevoPrecio, 0, ',', '.').'**.',
                'entidad' => 'producto',
                'entidad_id' => $producto->id,
                'accion_rapida' => [
                    'etiqueta' => 'Ver en Gestión de Menú',
                    'url' => '/menu',
                    'icono' => 'restaurant_menu',
                ],
            ];
        }

        if ($operacion === 'cambiar_estado_86') {
            $producto = $this->buscarProductoPorNombre((string) ($datos['nombre'] ?? ''), (int) ($datos['producto_id'] ?? 0));
            if (! $producto) {
                throw new InvalidArgumentException('No se encontró el producto indicado.');
            }
            $activar = (string) ($datos['activo'] ?? '0') === '1' || $datos['activo'] === true;
            $producto = $activar
                ? $this->menuService->activarProducto($producto)
                : $this->menuService->desactivarProducto($producto);

            $estadoTexto = $activar ? 'Activo / Disponible' : 'Agotado (86)';
            $this->auditar($usuario, 'ai_copilot.producto_estado_cambiado', 'producto', $producto->id, "Producto '{$producto->nombre}' marcado como {$estadoTexto} desde Copiloto IA.");

            return [
                'mensaje' => "✅ El plato **{$producto->nombre}** quedó marcado como **{$estadoTexto}** en el POS y menú digital.",
                'entidad' => 'producto',
                'entidad_id' => $producto->id,
                'accion_rapida' => [
                    'etiqueta' => 'Ver en Gestión de Menú',
                    'url' => '/menu',
                    'icono' => 'restaurant_menu',
                ],
            ];
        }

        // crear_producto (por defecto)
        $nombreCategoria = trim((string) ($datos['categoria'] ?? 'Platos Fuertes'));
        $categoria = Categoria::whereRaw('LOWER(nombre) = ?', [Str::lower($nombreCategoria)])->first();
        if (! $categoria) {
            $categoria = $this->menuService->crearCategoria([
                'nombre' => $nombreCategoria,
                'icono' => '🍽️',
                'activo' => true,
            ]);
        }

        $producto = $this->menuService->crearProducto([
            'categoria_id' => $categoria->id,
            'nombre' => trim((string) $datos['nombre']),
            'precio' => (float) $datos['precio'],
            'area_cocina' => (string) ($datos['area_cocina'] ?? 'caliente'),
            'descripcion' => ! empty($datos['descripcion']) ? trim((string) $datos['descripcion']) : null,
            'activo' => true,
        ]);

        $this->auditar($usuario, 'ai_copilot.producto_creado', 'producto', $producto->id, "Producto '{$producto->nombre}' creado en categoría '{$categoria->nombre}' desde Copiloto IA.");

        return [
            'mensaje' => '✅ Plato **'.$producto->nombre.'** creado exitosamente en **'.$categoria->nombre.'** por **$'.number_format((float) $producto->precio, 0, ',', '.').'** (Estación: `'.$producto->area_cocina.'`). Ya está visible en el POS y en el Menú QR.',
            'entidad' => 'producto',
            'entidad_id' => $producto->id,
            'accion_rapida' => [
                'etiqueta' => 'Abrir Gestión de Menú',
                'url' => '/menu',
                'icono' => 'restaurant_menu',
            ],
            'reversible' => [
                'tipo' => 'producto',
                'entidad_id' => $producto->id,
                'etiqueta' => "Desactivar '{$producto->nombre}'",
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    protected function asignarRespuestaCortaASiguienteCampo(string $mensaje, array $datos): array
    {
        $limpio = trim($mensaje);
        if ($limpio === '' || mb_strlen($limpio) > 120) {
            return $datos;
        }

        foreach ($this->camposDefinicion($datos) as $campo) {
            $k = $campo['key'];
            if (! $campo['required']) {
                continue;
            }
            if ($datos[$k] ?? null) {
                continue;
            }

            if ($campo['type'] === 'number') {
                $soloDigitos = preg_replace('/[^\d]/', '', $limpio);
                if (is_string($soloDigitos) && $soloDigitos !== '' && (int) $soloDigitos > 0) {
                    $datos[$k] = (int) $soloDigitos;
                }
            } elseif ($k === 'area_cocina') {
                $norm = Str::lower($limpio);
                foreach (['caliente', 'fria', 'parrilla', 'bar', 'postres'] as $opt) {
                    if (str_contains($norm, $opt) || ($opt === 'fria' && str_contains($norm, 'fría'))) {
                        $datos[$k] = $opt;
                        break;
                    }
                }
            } else {
                $datos[$k] = $limpio;
            }

            break;
        }

        return $datos;
    }

    protected function buscarProductoPorNombre(string $nombre, int $productoId = 0): ?Producto
    {
        if ($productoId > 0) {
            return Producto::find($productoId);
        }

        $limpio = Str::lower(trim($nombre));
        if ($limpio === '') {
            return null;
        }

        return Producto::whereRaw('LOWER(nombre) = ?', [$limpio])->first()
            ?? Producto::whereRaw('LOWER(nombre) LIKE ?', ['%'.$limpio.'%'])->first();
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array<int, array{etiqueta: string, valor: string}>
     */
    protected function construirResumen(string $operacion, array $datos): array
    {
        if ($operacion === 'crear_categoria') {
            return [
                ['etiqueta' => 'Operación', 'valor' => 'Crear Categoría de Menú'],
                ['etiqueta' => 'Nombre', 'valor' => (string) ($datos['nombre'] ?? '—')],
                ['etiqueta' => 'Ícono', 'valor' => (string) ($datos['icono'] ?? '🍽️')],
            ];
        }

        if ($operacion === 'actualizar_precio') {
            return [
                ['etiqueta' => 'Operación', 'valor' => 'Actualizar Precio'],
                ['etiqueta' => 'Plato', 'valor' => (string) ($datos['nombre'] ?? '—')],
                ['etiqueta' => 'Nuevo Precio', 'valor' => isset($datos['precio']) ? '$'.number_format((float) $datos['precio'], 0, ',', '.') : '—'],
            ];
        }

        if ($operacion === 'cambiar_estado_86') {
            $activo = (string) ($datos['activo'] ?? '0') === '1';

            return [
                ['etiqueta' => 'Operación', 'valor' => 'Disponibilidad en Carta (86)'],
                ['etiqueta' => 'Plato', 'valor' => (string) ($datos['nombre'] ?? '—')],
                ['etiqueta' => 'Nuevo Estado', 'valor' => $activo ? 'Disponible / Activo' : 'Agotado (86)'],
            ];
        }

        return [
            ['etiqueta' => 'Operación', 'valor' => 'Crear Nuevo Plato / Bebida'],
            ['etiqueta' => 'Nombre', 'valor' => (string) ($datos['nombre'] ?? '—')],
            ['etiqueta' => 'Categoría', 'valor' => (string) ($datos['categoria'] ?? '—')],
            ['etiqueta' => 'Precio', 'valor' => isset($datos['precio']) ? '$'.number_format((float) $datos['precio'], 0, ',', '.') : '—'],
            ['etiqueta' => 'Estación KDS', 'valor' => ucfirst((string) ($datos['area_cocina'] ?? 'caliente'))],
            ['etiqueta' => 'Descripción', 'valor' => ! empty($datos['descripcion']) ? (string) $datos['descripcion'] : 'Sin descripción'],
        ];
    }

    protected function auditar(User $usuario, string $accion, string $entidad, int $entidadId, string $descripcion): void
    {
        app(AuditoriaService::class)->registrar(
            usuario: $usuario,
            accion: $accion,
            entidad: $entidad,
            entidadId: $entidadId,
            descripcion: $descripcion,
            datos: ['origen' => 'copiloto_ia_admin'],
        );
    }
}
