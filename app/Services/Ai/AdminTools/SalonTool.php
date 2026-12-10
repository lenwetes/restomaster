<?php

namespace App\Services\Ai\AdminTools;

use App\Models\Mesa;
use App\Models\User;
use App\Services\Ai\AdminTools\Contracts\AdminAiToolInterface;
use App\Services\MesaService;
use Illuminate\Support\Str;

class SalonTool implements AdminAiToolInterface
{
    public function __construct(
        protected MesaService $mesaService
    ) {}

    public function name(): string
    {
        return 'gestionar_salon';
    }

    public function etiqueta(): string
    {
        return 'Gestión de Salón y Mesas';
    }

    public function icono(): string
    {
        return 'table_restaurant';
    }

    public function descripcion(): string
    {
        return 'Crea una nueva mesa en el restaurante indicando número, zona y capacidad de comensales.';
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
                    'numero' => ['type' => 'string', 'description' => 'Número o código de la mesa (ej. 14, T-5, VIP-2)'],
                    'zona' => ['type' => 'string', 'description' => 'Zona del salón (ej. salon, terraza, barra, vip)'],
                    'capacidad' => ['type' => 'integer', 'description' => 'Cantidad de personas/comensales (ej. 4, 6)'],
                ],
            ],
        ];
    }

    public function camposDefinicion(array $datosActuales = []): array
    {
        return [
            [
                'key' => 'numero',
                'label' => 'Número o identificador de mesa',
                'type' => 'text',
                'required' => true,
                'pregunta' => '¿Qué **número o código** tendrá la nueva mesa? (ej. *14*, *T-3*, *VIP-1*)',
                'placeholder' => 'Ej. 14',
            ],
            [
                'key' => 'zona',
                'label' => 'Zona del restaurante',
                'type' => 'select',
                'required' => true,
                'options' => [
                    'salon' => 'Salón Principal',
                    'terraza' => 'Terraza',
                    'barra' => 'Barra',
                    'vip' => 'Zona VIP',
                ],
                'pregunta' => '¿En qué **zona** estará ubicada? (*salon*, *terraza*, *barra* o *vip*)',
            ],
            [
                'key' => 'capacidad',
                'label' => 'Capacidad (comensales)',
                'type' => 'number',
                'required' => true,
                'pregunta' => '¿Para cuántas **personas** es la mesa? (ej. *4*, *6*)',
                'placeholder' => '4',
            ],
        ];
    }

    public function coincideIntencion(string $mensajeNormalizado): bool
    {
        return preg_match('/(?:agregar|agrega|añadir|añade|anadir|anade|crear|crea|nueva|registrar|registra).{0,25}\bmesa\b/iu', $mensajeNormalizado) === 1;
    }

    public function intentarExtraerDeTexto(string $mensaje, array $datosActuales = []): array
    {
        $datos = $datosActuales;
        $norm = Str::lower(trim($mensaje));

        if (preg_match('/mesa\s*(?:#|n[uú]mero\s*)?([a-z0-9\-]{1,10})\b/iu', $mensaje, $m)) {
            if (! in_array(Str::lower($m[1]), ['nueva', 'nuevo', 'en', 'para', 'de'], true)) {
                $datos['numero'] = strtoupper($m[1]);
            }
        }

        if (preg_match('/\b(terraza)\b/iu', $norm)) {
            $datos['zona'] = 'terraza';
        } elseif (preg_match('/\b(barra)\b/iu', $norm)) {
            $datos['zona'] = 'barra';
        } elseif (preg_match('/\b(vip)\b/iu', $norm)) {
            $datos['zona'] = 'vip';
        } elseif (preg_match('/\b(sal[oó]n|principal)\b/iu', $norm)) {
            $datos['zona'] = 'salon';
        }

        if (preg_match('/(?:para|capacidad(?:\s+de)?)\s*(\d{1,2})\s*(?:personas?|comensales?|pax|puestos?)?/iu', $mensaje, $m)) {
            $datos['capacidad'] = (int) $m[1];
        }

        if (! empty($datosActuales)) {
            $limpio = trim($mensaje);
            foreach ($this->camposDefinicion($datos) as $campo) {
                $k = $campo['key'];
                if ($datos[$k] ?? null) {
                    continue;
                }
                if ($k === 'capacidad' && preg_match('/(\d{1,2})/', $limpio, $m)) {
                    $datos['capacidad'] = (int) $m[1];
                } elseif ($k === 'zona') {
                    foreach (['salon', 'terraza', 'barra', 'vip'] as $z) {
                        if (str_contains($norm, $z) || ($z === 'salon' && str_contains($norm, 'salón'))) {
                            $datos['zona'] = $z;
                            break;
                        }
                    }
                } elseif ($k === 'numero' && mb_strlen($limpio) <= 12) {
                    $datos['numero'] = strtoupper($limpio);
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

        foreach ($this->camposDefinicion($datos) as $campo) {
            $k = $campo['key'];
            $val = $datos[$k] ?? null;
            if ($campo['required'] && ($val === null || $val === '')) {
                $faltantes[] = $campo;
            }
        }

        if (! empty($datos['numero'])) {
            $existe = Mesa::where('sucursal_id', $usuario->sucursal_id ?? 1)
                ->where('numero', trim((string) $datos['numero']))
                ->exists();
            if ($existe) {
                $errores[] = "Ya existe la Mesa #{$datos['numero']} en esta sucursal.";
            }
        }

        if (isset($datos['capacidad']) && (int) $datos['capacidad'] < 1) {
            $errores[] = 'La capacidad debe ser de al menos 1 persona.';
        }

        return [
            'datos' => $datos,
            'faltantes' => $faltantes,
            'errores' => $errores,
            'resumen' => [
                ['etiqueta' => 'Operación', 'valor' => 'Crear Nueva Mesa'],
                ['etiqueta' => 'Número', 'valor' => '#'.($datos['numero'] ?? '—')],
                ['etiqueta' => 'Zona', 'valor' => ucfirst((string) ($datos['zona'] ?? '—'))],
                ['etiqueta' => 'Capacidad', 'valor' => (string) ($datos['capacidad'] ?? '—').' personas'],
            ],
        ];
    }

    public function ejecutar(array $datos, User $usuario): array
    {
        $mesa = $this->mesaService->crearMesa([
            'sucursal_id' => $usuario->sucursal_id,
            'numero' => (string) $datos['numero'],
            'zona' => (string) ($datos['zona'] ?? 'salon'),
            'capacidad' => (int) ($datos['capacidad'] ?? 4),
        ], $usuario);

        return [
            'mensaje' => "✅ **Mesa #{$mesa->numero}** creada exitosamente en zona **".ucfirst($mesa->zona)."** para **{$mesa->capacidad} personas**.",
            'entidad' => 'mesa',
            'entidad_id' => $mesa->id,
            'accion_rapida' => [
                'etiqueta' => 'Ver Mapa de Mesas',
                'url' => '/mesas',
                'icono' => 'table_restaurant',
            ],
        ];
    }
}
