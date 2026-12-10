<?php

namespace App\Services\Ai\AdminTools;

use App\Models\Insumo;
use App\Models\Producto;
use App\Models\Receta;
use App\Models\User;
use App\Services\Ai\AdminTools\Contracts\AdminAiToolInterface;
use App\Services\AuditoriaService;
use Illuminate\Support\Str;
use InvalidArgumentException;

class RecetaTool implements AdminAiToolInterface
{
    public function name(): string
    {
        return 'gestionar_recetas';
    }

    public function etiqueta(): string
    {
        return 'Recetas y Costeo (Escandallo)';
    }

    public function icono(): string
    {
        return 'menu_book';
    }

    public function descripcion(): string
    {
        return 'Vincula un insumo del inventario a la receta de un plato existente y calcula el costo teórico y margen de rentabilidad (Food Cost %).';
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
                    'producto' => ['type' => 'string', 'description' => 'Nombre del plato del menú'],
                    'insumo' => ['type' => 'string', 'description' => 'Nombre del insumo de inventario'],
                    'cantidad' => ['type' => 'number', 'description' => 'Cantidad en la unidad de medida del insumo (ej. 0.25 para 250g si está en kg)'],
                    'merma_esperada_pct' => ['type' => 'number', 'description' => 'Porcentaje de merma esperada (ej. 5)'],
                ],
            ],
        ];
    }

    public function camposDefinicion(array $datosActuales = []): array
    {
        return [
            [
                'key' => 'producto',
                'label' => 'Plato del menú',
                'type' => 'text',
                'required' => true,
                'pregunta' => '¿A qué **plato del menú** le deseas agregar o ajustar el ingrediente?',
            ],
            [
                'key' => 'insumo',
                'label' => 'Insumo de inventario',
                'type' => 'text',
                'required' => true,
                'pregunta' => '¿Qué **insumo del inventario** lleva este plato?',
            ],
            [
                'key' => 'cantidad',
                'label' => 'Cantidad por porción',
                'type' => 'number',
                'required' => true,
                'pregunta' => '¿Qué **cantidad** consume por porción (en la unidad de medida del insumo, ej. *0.25* kg o *2* und)?',
            ],
            [
                'key' => 'merma_esperada_pct',
                'label' => 'Merma esperada (%)',
                'type' => 'number',
                'required' => false,
                'placeholder' => '5',
            ],
        ];
    }

    public function coincideIntencion(string $mensajeNormalizado): bool
    {
        return preg_match('/(?:agregar|agrega|añadir|añade|vincular|vincula|crear|crea|asignar|asigna|poner|pon).{0,30}(?:receta|ingrediente|escandallo)/iu', $mensajeNormalizado) === 1;
    }

    public function intentarExtraerDeTexto(string $mensaje, array $datosActuales = []): array
    {
        $datos = $datosActuales;

        if (preg_match('/(\d+(?:[.,]\d+)?)\s*(?:kg|g|l|ml|und|unidades?|porci[oó]n)/iu', $mensaje, $m)) {
            $datos['cantidad'] = (float) str_replace(',', '.', $m[1]);
        }

        if (preg_match('/merma\s*(?:de|:)?\s*(\d+(?:[.,]\d+)?)\s*%?/iu', $mensaje, $m)) {
            $datos['merma_esperada_pct'] = (float) str_replace(',', '.', $m[1]);
        }

        if (! empty($datosActuales)) {
            $limpio = trim($mensaje);
            foreach ($this->camposDefinicion($datos) as $campo) {
                $k = $campo['key'];
                if (! $campo['required'] || ! empty($datos[$k])) {
                    continue;
                }
                if ($k === 'cantidad') {
                    $num = preg_replace('/[^\d.,]/', '', $limpio);
                    if (is_string($num) && $num !== '') {
                        $datos['cantidad'] = (float) str_replace(',', '.', $num);
                    }
                } elseif ($limpio !== '' && mb_strlen($limpio) <= 80) {
                    $datos[$k] = $limpio;
                }
                break;
            }
        }

        return $datos;
    }

    public function validarYNormalizar(array $datos, User $usuario): array
    {
        $faltantes = [];
        $errores = [];
        $alertas = [];

        foreach ($this->camposDefinicion($datos) as $campo) {
            $k = $campo['key'];
            $val = $datos[$k] ?? null;
            if ($campo['required'] && ($val === null || $val === '')) {
                $faltantes[] = $campo;
            }
        }

        $producto = null;
        if (! empty($datos['producto'])) {
            $limpio = Str::lower(trim((string) $datos['producto']));
            $producto = Producto::whereRaw('LOWER(nombre) = ?', [$limpio])->first()
                ?? Producto::whereRaw('LOWER(nombre) LIKE ?', ['%'.$limpio.'%'])->first();
            if (! $producto) {
                $errores[] = "No encontré el plato '{$datos['producto']}' en la carta.";
            } else {
                $datos['producto_id'] = $producto->id;
                $datos['producto'] = $producto->nombre;
            }
        }

        $insumo = null;
        if (! empty($datos['insumo'])) {
            $limpio = Str::lower(trim((string) $datos['insumo']));
            $insumo = Insumo::whereRaw('LOWER(nombre) = ?', [$limpio])->first()
                ?? Insumo::whereRaw('LOWER(nombre) LIKE ?', ['%'.$limpio.'%'])->first();
            if (! $insumo) {
                $errores[] = "No encontré el insumo '{$datos['insumo']}' en el inventario.";
            } else {
                $datos['insumo_id'] = $insumo->id;
                $datos['insumo'] = $insumo->nombre;
                $datos['unidad_medida'] = $insumo->unidad_medida;
            }
        }

        $costoEstimado = null;
        if ($producto && $insumo && ! empty($datos['cantidad']) && (float) $datos['cantidad'] > 0) {
            $merma = max(0.0, (float) ($datos['merma_esperada_pct'] ?? 0));
            $costoEstimado = round((float) $datos['cantidad'] * (float) $insumo->costo_unitario * (1 + $merma / 100), 2);
            $precio = (float) $producto->precio;
            if ($precio > 0) {
                $foodCostPct = round(($costoEstimado / $precio) * 100, 1);
                if ($foodCostPct > 35) {
                    $alertas[] = "Atención de rentabilidad: solo este ingrediente representa un {$foodCostPct}% de Food Cost sobre el precio de venta ($".number_format($precio, 0, ',', '.').').';
                }
            }
        }

        $resumen = [
            ['etiqueta' => 'Operación', 'valor' => 'Vincular Ingrediente a Receta'],
            ['etiqueta' => 'Plato', 'valor' => (string) ($datos['producto'] ?? '—')],
            ['etiqueta' => 'Insumo', 'valor' => (string) ($datos['insumo'] ?? '—')],
            ['etiqueta' => 'Cantidad', 'valor' => (string) ($datos['cantidad'] ?? '—').' '.($datos['unidad_medida'] ?? '')],
            ['etiqueta' => 'Merma Esperada', 'valor' => (string) ($datos['merma_esperada_pct'] ?? 0).'%'],
        ];

        if ($costoEstimado !== null) {
            $resumen[] = ['etiqueta' => 'Costo Teórico Ingrediente', 'valor' => '$'.number_format($costoEstimado, 0, ',', '.')];
        }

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
        $producto = Producto::find((int) ($datos['producto_id'] ?? 0));
        $insumo = Insumo::find((int) ($datos['insumo_id'] ?? 0));
        if (! $producto || ! $insumo) {
            throw new InvalidArgumentException('Plato o insumo no válidos para registrar la receta.');
        }

        $cantidad = (float) $datos['cantidad'];
        if ($cantidad <= 0) {
            throw new InvalidArgumentException('La cantidad del ingrediente debe ser mayor a cero.');
        }

        $merma = max(0.0, (float) ($datos['merma_esperada_pct'] ?? 0));

        $receta = Receta::updateOrCreate(
            [
                'producto_id' => $producto->id,
                'insumo_id' => $insumo->id,
            ],
            [
                'cantidad' => $cantidad,
                'merma_esperada_pct' => $merma,
                'notas' => 'Configurado desde Copiloto IA Admin',
            ]
        );

        // Recalcular costo total teórico del plato
        $recetasProducto = Receta::where('producto_id', $producto->id)->with('insumo')->get();
        $costoTotal = 0.0;
        foreach ($recetasProducto as $itemReceta) {
            $insumoItem = $itemReceta->insumo;
            $costoUnitarioInsumo = $insumoItem instanceof Insumo ? (float) $insumoItem->costo_unitario : 0.0;
            $factorMerma = 1 + ((float) $itemReceta->merma_esperada_pct / 100);
            $costoTotal += round((float) $itemReceta->cantidad * $costoUnitarioInsumo * $factorMerma, 2);
        }
        $producto->update(['costo' => round($costoTotal, 2)]);

        $foodCostPct = (float) $producto->precio > 0 ? round(($costoTotal / (float) $producto->precio) * 100, 1) : 0.0;

        app(AuditoriaService::class)->registrar(
            usuario: $usuario,
            accion: 'ai_copilot.receta_vinculada',
            entidad: 'receta',
            entidadId: $receta->id,
            descripcion: "Receta de '{$producto->nombre}' vinculada con {$cantidad} {$insumo->unidad_medida} de '{$insumo->nombre}' desde Copiloto IA.",
        );

        return [
            'mensaje' => '✅ Ingrediente **'.$insumo->nombre.'** ('.$cantidad.' '.$insumo->unidad_medida.') vinculado a **'.$producto->nombre.'**. Costo teórico total del plato: **$'.number_format($costoTotal, 0, ',', '.').'** (Food Cost: **'.$foodCostPct.'%**).',
            'entidad' => 'receta',
            'entidad_id' => $receta->id,
            'accion_rapida' => [
                'etiqueta' => 'Ver Recetas e Inventario',
                'url' => '/inventario',
                'icono' => 'menu_book',
            ],
        ];
    }
}
