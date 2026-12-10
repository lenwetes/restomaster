<?php

namespace App\Services\Ai\AdminTools;

use App\Models\Insumo;
use App\Models\InsumoSucursal;
use App\Models\User;
use App\Services\Ai\AdminTools\Contracts\AdminAiToolInterface;
use App\Services\AuditoriaService;
use App\Services\InventarioService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class InventarioTool implements AdminAiToolInterface
{
    public function __construct(
        protected InventarioService $inventarioService
    ) {}

    public function name(): string
    {
        return 'gestionar_inventario';
    }

    public function etiqueta(): string
    {
        return 'Gestión de Inventario (Insumos y Stock)';
    }

    public function icono(): string
    {
        return 'inventory_2';
    }

    public function descripcion(): string
    {
        return 'Crea un nuevo insumo base en el inventario o registra una entrada/compra rápida de stock para un insumo existente.';
    }

    public function soloAdmin(): bool
    {
        return false;
    }

    public function declaracionGemini(): array
    {
        return [
            'name' => $this->name(),
            'description' => $this->descripcion().' Genera borrador previo a confirmación.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'operacion' => [
                        'type' => 'string',
                        'description' => 'crear_insumo o registrar_compra',
                    ],
                    'nombre' => [
                        'type' => 'string',
                        'description' => 'Nombre del insumo (ej. Lomo de Res, Salmón Fresco, Aceite de Oliva)',
                    ],
                    'unidad_medida' => [
                        'type' => 'string',
                        'description' => 'Unidad: kg, g, L, ml, und, lb, oz',
                    ],
                    'costo_unitario' => [
                        'type' => 'number',
                        'description' => 'Costo unitario en pesos COP',
                    ],
                    'stock_minimo' => [
                        'type' => 'number',
                        'description' => 'Stock mínimo de alerta',
                    ],
                    'stock_inicial' => [
                        'type' => 'number',
                        'description' => 'Stock inicial o cantidad comprada',
                    ],
                    'categoria' => [
                        'type' => 'string',
                        'description' => 'Categoría del insumo (ej. Proteínas, Verduras, Lácteos, Bebidas, Abarrotes)',
                    ],
                ],
                'required' => ['operacion'],
            ],
        ];
    }

    public function camposDefinicion(array $datosActuales = []): array
    {
        $operacion = (string) ($datosActuales['operacion'] ?? 'crear_insumo');

        if ($operacion === 'registrar_compra') {
            return [
                [
                    'key' => 'nombre',
                    'label' => 'Insumo existente',
                    'type' => 'text',
                    'required' => true,
                    'pregunta' => '¿A qué **insumo** le deseas registrar la entrada/compra?',
                ],
                [
                    'key' => 'stock_inicial',
                    'label' => 'Cantidad ingresada',
                    'type' => 'number',
                    'required' => true,
                    'pregunta' => '¿Qué **cantidad** ingresó?',
                ],
                [
                    'key' => 'costo_unitario',
                    'label' => 'Costo unitario (COP)',
                    'type' => 'number',
                    'required' => true,
                    'pregunta' => '¿Cuál fue el **costo unitario** de compra?',
                ],
            ];
        }

        return [
            [
                'key' => 'nombre',
                'label' => 'Nombre del insumo',
                'type' => 'text',
                'required' => true,
                'pregunta' => '¿Cuál es el **nombre** del nuevo insumo? (ej. *Lomo de Res*, *Queso Mozzarella*)',
                'placeholder' => 'Ej. Lomo de Res',
            ],
            [
                'key' => 'unidad_medida',
                'label' => 'Unidad de medida',
                'type' => 'select',
                'required' => true,
                'options' => [
                    'kg' => 'Kilogramos (kg)',
                    'g' => 'Gramos (g)',
                    'L' => 'Litros (L)',
                    'ml' => 'Mililitros (ml)',
                    'und' => 'Unidades (und)',
                    'lb' => 'Libras (lb)',
                ],
                'pregunta' => '¿En qué **unidad de medida** se controla? (*kg*, *g*, *L*, *ml*, *und* o *lb*)',
            ],
            [
                'key' => 'costo_unitario',
                'label' => 'Costo unitario (COP)',
                'type' => 'number',
                'required' => true,
                'pregunta' => '¿Cuál es su **costo unitario** aproximado en pesos?',
                'placeholder' => '38000',
            ],
            [
                'key' => 'stock_minimo',
                'label' => 'Stock mínimo de alerta',
                'type' => 'number',
                'required' => true,
                'pregunta' => '¿Cuál es el **stock mínimo** para disparar alertas de reposición?',
                'placeholder' => '5',
            ],
            [
                'key' => 'stock_inicial',
                'label' => 'Stock inicial (opcional)',
                'type' => 'number',
                'required' => false,
                'placeholder' => '0',
            ],
            [
                'key' => 'categoria',
                'label' => 'Categoría (opcional)',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'Proteínas, Verduras, Abarrotes...',
            ],
        ];
    }

    public function coincideIntencion(string $mensajeNormalizado): bool
    {
        $patrones = [
            '/(?:agregar|agrega|añadir|añade|anadir|anade|crear|crea|nuevo|registrar|registra).{0,30}(?:insumo|ingrediente|materia\s+prima)/iu',
            '/(?:registrar|registra|ingresar|ingresa|agregar|agrega).{0,25}(?:compra|entrada|reposici[oó]n|stock)\s+(?:de\s+)?/iu',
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
            $datos['operacion'] = preg_match('/(?:compra|entrada|reposici[oó]n|ingresaron)/iu', $norm)
                ? 'registrar_compra'
                : 'crear_insumo';
        }

        // Unidad de medida
        if (preg_match('/\b(kg|kilos?|kilogramos?)\b/iu', $norm)) {
            $datos['unidad_medida'] = 'kg';
        } elseif (preg_match('/\b(gramos?|gr)\b/iu', $norm)) {
            $datos['unidad_medida'] = 'g';
        } elseif (preg_match('/\b(litros?|lt)\b/iu', $norm)) {
            $datos['unidad_medida'] = 'L';
        } elseif (preg_match('/\b(ml|mililitros?)\b/iu', $norm)) {
            $datos['unidad_medida'] = 'ml';
        } elseif (preg_match('/\b(und|unidades?|unidad|piezas?)\b/iu', $norm)) {
            $datos['unidad_medida'] = 'und';
        } elseif (preg_match('/\b(lb|libras?)\b/iu', $norm)) {
            $datos['unidad_medida'] = 'lb';
        }

        // Costo unitario
        if (preg_match('/(?:costo(?:\s+unitario)?|a|por)\s*\$?\s*(\d{1,3}(?:[.,]\d{3})+|\d{3,7})\b/iu', $mensaje, $m)) {
            $limpio = preg_replace('/[^\d]/', '', $m[1]);
            if (is_string($limpio) && (int) $limpio > 0) {
                $datos['costo_unitario'] = (int) $limpio;
            }
        }

        // Stock mínimo
        if (preg_match('/(?:m[ií]nimo|stock\s+m[ií]nimo)\s*(?:de|:)?\s*(\d+(?:[.,]\d+)?)/iu', $mensaje, $m)) {
            $datos['stock_minimo'] = (float) str_replace(',', '.', $m[1]);
        }

        // Stock inicial / cantidad
        if (preg_match('/(?:stock\s+inicial|cantidad|ingresaron|con)\s*(?:de|:)?\s*(\d+(?:[.,]\d+)?)\s*(?:kg|g|l|ml|und|lb|kilos?|litros?|unidades?)?/iu', $mensaje, $m)) {
            $datos['stock_inicial'] = (float) str_replace(',', '.', $m[1]);
        }

        // Nombre del insumo
        if (empty($datos['nombre'])) {
            if (preg_match('/(?:insumo|ingrediente)\s+["\']?([A-Za-zÁÉÍÓÚÑáéíóúñ0-9\s\-]{2,50}?)["\']?(?=\s+(?:en\s+|a\s+\$?|costo|m[ií]nimo|stock|con|,|\.|$))/iu', $mensaje, $m)) {
                $candidato = trim($m[1]);
                if (! preg_match('/^(?:nuevo|nueva|en\s+inventario|al\s+inventario)$/iu', $candidato)) {
                    $datos['nombre'] = $candidato;
                }
            }
        }

        if (! empty($datosActuales)) {
            $datos = $this->asignarRespuestaCortaASiguienteCampo($mensaje, $datos);
        }

        return $datos;
    }

    public function validarYNormalizar(array $datos, User $usuario): array
    {
        $operacion = (string) ($datos['operacion'] ?? 'crear_insumo');
        $datos['operacion'] = $operacion;

        $faltantes = [];
        $errores = [];

        foreach ($this->camposDefinicion($datos) as $campo) {
            $k = $campo['key'];
            $val = $datos[$k] ?? null;
            if ($campo['required'] && ($val === null || $val === '')) {
                $faltantes[] = $campo;
            }
        }

        if (isset($datos['costo_unitario']) && $datos['costo_unitario'] !== '' && (float) $datos['costo_unitario'] < 0) {
            $errores[] = 'El costo unitario no puede ser negativo.';
        }

        if ($operacion === 'registrar_compra' && ! empty($datos['nombre'])) {
            $insumo = $this->buscarInsumo((string) $datos['nombre']);
            if (! $insumo) {
                $errores[] = "No encontré el insumo '{$datos['nombre']}' en inventario.";
            } else {
                $datos['insumo_id'] = $insumo->id;
                $datos['nombre'] = $insumo->nombre;
                $datos['unidad_medida'] = $insumo->unidad_medida;
            }
        }

        $resumen = $operacion === 'registrar_compra'
            ? [
                ['etiqueta' => 'Operación', 'valor' => 'Entrada / Compra de Inventario'],
                ['etiqueta' => 'Insumo', 'valor' => (string) ($datos['nombre'] ?? '—')],
                ['etiqueta' => 'Cantidad', 'valor' => (string) ($datos['stock_inicial'] ?? '0').' '.($datos['unidad_medida'] ?? '')],
                ['etiqueta' => 'Costo Unitario', 'valor' => isset($datos['costo_unitario']) ? '$'.number_format((float) $datos['costo_unitario'], 0, ',', '.') : '—'],
            ]
            : [
                ['etiqueta' => 'Operación', 'valor' => 'Crear Nuevo Insumo'],
                ['etiqueta' => 'Nombre', 'valor' => (string) ($datos['nombre'] ?? '—')],
                ['etiqueta' => 'Unidad de Medida', 'valor' => (string) ($datos['unidad_medida'] ?? '—')],
                ['etiqueta' => 'Costo Unitario', 'valor' => isset($datos['costo_unitario']) ? '$'.number_format((float) $datos['costo_unitario'], 0, ',', '.') : '—'],
                ['etiqueta' => 'Stock Mínimo', 'valor' => (string) ($datos['stock_minimo'] ?? '0')],
                ['etiqueta' => 'Stock Inicial', 'valor' => (string) ($datos['stock_inicial'] ?? '0')],
            ];

        return [
            'datos' => $datos,
            'faltantes' => $faltantes,
            'errores' => $errores,
            'resumen' => $resumen,
        ];
    }

    public function ejecutar(array $datos, User $usuario): array
    {
        $operacion = (string) ($datos['operacion'] ?? 'crear_insumo');

        if ($operacion === 'registrar_compra') {
            $insumo = $this->buscarInsumo((string) ($datos['nombre'] ?? ''), (int) ($datos['insumo_id'] ?? 0));
            if (! $insumo) {
                throw new InvalidArgumentException('Insumo no encontrado para registrar compra.');
            }

            $mov = $this->inventarioService->registrarCompra(
                insumoId: $insumo->id,
                cantidad: (float) $datos['stock_inicial'],
                costoUnitario: (float) $datos['costo_unitario'],
                proveedor: null,
                factura: 'AI-'.date('YmdHis'),
                userId: $usuario->id,
            );

            app(AuditoriaService::class)->registrar(
                usuario: $usuario,
                accion: 'ai_copilot.inventario_compra',
                entidad: 'insumo',
                entidadId: $insumo->id,
                descripcion: "Entrada de {$mov->cantidad} {$insumo->unidad_medida} de '{$insumo->nombre}' registrada desde Copiloto IA.",
            );

            return [
                'mensaje' => "✅ Entrada registrada: **+{$mov->cantidad} {$insumo->unidad_medida}** de **{$insumo->nombre}**. Nuevo saldo en inventario: **{$mov->saldo_posterior} {$insumo->unidad_medida}**.",
                'entidad' => 'insumo',
                'entidad_id' => $insumo->id,
                'accion_rapida' => [
                    'etiqueta' => 'Ver en Inventario',
                    'url' => '/inventario',
                    'icono' => 'inventory_2',
                ],
            ];
        }

        $nombre = trim((string) $datos['nombre']);
        if (Insumo::whereRaw('LOWER(nombre) = ?', [Str::lower($nombre)])->exists()) {
            throw new InvalidArgumentException("Ya existe un insumo llamado '{$nombre}'.");
        }

        $insumo = DB::transaction(function () use ($datos, $nombre, $usuario): Insumo {
            $stockInicial = max(0.0, (float) ($datos['stock_inicial'] ?? 0));
            $stockMinimo = max(0.0, (float) ($datos['stock_minimo'] ?? 1));
            $costoUnitario = max(0.0, (float) ($datos['costo_unitario'] ?? 0));
            $codigo = 'INS-'.strtoupper(Str::random(6));

            $insumo = Insumo::create([
                'nombre' => $nombre,
                'codigo' => $codigo,
                'categoria' => ! empty($datos['categoria']) ? trim((string) $datos['categoria']) : 'General',
                'unidad_medida' => (string) $datos['unidad_medida'],
                'stock_actual' => $stockInicial,
                'stock_minimo' => $stockMinimo,
                'costo_unitario' => $costoUnitario,
                'activo' => true,
            ]);

            if ($usuario->sucursal_id) {
                InsumoSucursal::create([
                    'sucursal_id' => $usuario->sucursal_id,
                    'insumo_id' => $insumo->id,
                    'stock_actual' => $stockInicial,
                    'stock_minimo' => $stockMinimo,
                    'costo_unitario' => $costoUnitario,
                    'activo' => true,
                ]);
            }

            return $insumo;
        });

        app(AuditoriaService::class)->registrar(
            usuario: $usuario,
            accion: 'ai_copilot.insumo_creado',
            entidad: 'insumo',
            entidadId: $insumo->id,
            descripcion: "Insumo '{$insumo->nombre}' creado desde Copiloto IA.",
            datos: ['unidad_medida' => $insumo->unidad_medida, 'costo_unitario' => $insumo->costo_unitario],
        );

        return [
            'mensaje' => '✅ Insumo **'.$insumo->nombre.'** (`'.$insumo->codigo.'`) creado exitosamente en inventario con unidad **'.$insumo->unidad_medida.'**, costo **$'.number_format((float) $insumo->costo_unitario, 0, ',', '.').'** y stock mínimo **'.$insumo->stock_minimo.'**.',
            'entidad' => 'insumo',
            'entidad_id' => $insumo->id,
            'accion_rapida' => [
                'etiqueta' => 'Abrir Inventario',
                'url' => '/inventario',
                'icono' => 'inventory_2',
            ],
            'reversible' => [
                'tipo' => 'insumo',
                'entidad_id' => $insumo->id,
                'etiqueta' => "Desactivar insumo '{$insumo->nombre}'",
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
        if ($limpio === '' || mb_strlen($limpio) > 100) {
            return $datos;
        }

        foreach ($this->camposDefinicion($datos) as $campo) {
            $k = $campo['key'];
            if (! $campo['required'] || ($datos[$k] ?? null) !== null && ($datos[$k] ?? '') !== '') {
                continue;
            }

            if ($campo['type'] === 'number') {
                $num = preg_replace('/[^\d.,]/', '', $limpio);
                if (is_string($num) && $num !== '') {
                    $num = str_contains($num, '.') && strlen(substr($num, strrpos($num, '.') + 1)) === 3
                        ? str_replace('.', '', $num)
                        : str_replace(',', '.', $num);
                    $datos[$k] = (float) $num;
                }
            } elseif ($k === 'unidad_medida') {
                $norm = Str::lower($limpio);
                $mapa = ['kg' => 'kg', 'kilo' => 'kg', 'g' => 'g', 'gramo' => 'g', 'l' => 'L', 'litro' => 'L', 'ml' => 'ml', 'und' => 'und', 'unidad' => 'und', 'lb' => 'lb', 'libra' => 'lb'];
                foreach ($mapa as $clave => $val) {
                    if ($norm === $clave || str_contains($norm, $clave)) {
                        $datos[$k] = $val;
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

    protected function buscarInsumo(string $nombre, int $insumoId = 0): ?Insumo
    {
        if ($insumoId > 0) {
            return Insumo::find($insumoId);
        }

        $limpio = Str::lower(trim($nombre));
        if ($limpio === '') {
            return null;
        }

        return Insumo::whereRaw('LOWER(nombre) = ?', [$limpio])->first()
            ?? Insumo::whereRaw('LOWER(nombre) LIKE ?', ['%'.$limpio.'%'])->first();
    }
}
