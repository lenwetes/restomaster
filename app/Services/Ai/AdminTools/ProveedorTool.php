<?php

namespace App\Services\Ai\AdminTools;

use App\Models\Proveedor;
use App\Models\User;
use App\Services\Ai\AdminTools\Contracts\AdminAiToolInterface;
use App\Services\ProveedorService;
use Illuminate\Support\Str;

class ProveedorTool implements AdminAiToolInterface
{
    public function __construct(
        protected ProveedorService $proveedorService
    ) {}

    public function name(): string
    {
        return 'gestionar_proveedores';
    }

    public function etiqueta(): string
    {
        return 'Registro de Proveedores';
    }

    public function icono(): string
    {
        return 'local_shipping';
    }

    public function descripcion(): string
    {
        return 'Registra un nuevo proveedor de insumos con nombre, NIT, teléfono, contacto y días de crédito.';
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
                    'nombre' => ['type' => 'string', 'description' => 'Razón social o nombre del proveedor'],
                    'nit' => ['type' => 'string', 'description' => 'NIT o documento tributario'],
                    'telefono' => ['type' => 'string', 'description' => 'Teléfono de contacto'],
                    'email' => ['type' => 'string', 'description' => 'Correo electrónico'],
                    'contacto' => ['type' => 'string', 'description' => 'Nombre de la persona de contacto'],
                    'dias_credito' => ['type' => 'integer', 'description' => 'Días de plazo de crédito (ej. 0, 15, 30)'],
                ],
            ],
        ];
    }

    public function camposDefinicion(array $datosActuales = []): array
    {
        return [
            [
                'key' => 'nombre',
                'label' => 'Nombre / Razón social',
                'type' => 'text',
                'required' => true,
                'pregunta' => '¿Cuál es el **nombre o razón social** del nuevo proveedor?',
                'placeholder' => 'Ej. Carnes Premium del Valle S.A.S.',
            ],
            [
                'key' => 'nit',
                'label' => 'NIT / Documento (opcional)',
                'type' => 'text',
                'required' => false,
                'placeholder' => '900123456-1',
            ],
            [
                'key' => 'telefono',
                'label' => 'Teléfono de contacto',
                'type' => 'text',
                'required' => true,
                'pregunta' => '¿Cuál es el **teléfono** de contacto del proveedor?',
                'placeholder' => '3001234567',
            ],
            [
                'key' => 'contacto',
                'label' => 'Persona de contacto (opcional)',
                'type' => 'text',
                'required' => false,
                'placeholder' => 'Ej. Carlos Gómez',
            ],
            [
                'key' => 'dias_credito',
                'label' => 'Días de crédito',
                'type' => 'number',
                'required' => false,
                'placeholder' => '30',
            ],
        ];
    }

    public function coincideIntencion(string $mensajeNormalizado): bool
    {
        return preg_match('/(?:agregar|agrega|añadir|añade|anadir|anade|crear|crea|nuevo|registrar|registra).{0,25}\bproveedor\b/iu', $mensajeNormalizado) === 1;
    }

    public function intentarExtraerDeTexto(string $mensaje, array $datosActuales = []): array
    {
        $datos = $datosActuales;

        if (preg_match('/nit\s*(?::|es)?\s*([0-9.\-]{6,20})/iu', $mensaje, $m)) {
            $datos['nit'] = trim($m[1]);
        }

        if (preg_match('/(?:tel[eé]fono|cel(?:ular)?|whatsapp)\s*(?::|es)?\s*(\+?[0-9\s\-]{7,18})/iu', $mensaje, $m)) {
            $datos['telefono'] = trim($m[1]);
        } elseif (empty($datos['telefono']) && preg_match('/\b(3\d{9}|\d{7,10})\b/', $mensaje, $m)) {
            $datos['telefono'] = $m[1];
        }

        if (preg_match('/([a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,})/', $mensaje, $m)) {
            $datos['email'] = $m[1];
        }

        if (preg_match('/(\d{1,3})\s*d[ií]as\s+de\s+cr[eé]dito/iu', $mensaje, $m)) {
            $datos['dias_credito'] = (int) $m[1];
        }

        if (empty($datos['nombre'])) {
            if (preg_match('/proveedor\s+["\']?([A-Za-zÁÉÍÓÚÑáéíóúñ0-9\s.&\-]{3,60}?)["\']?(?=\s+(?:nit|tel[eé]fono|cel|con|,|\.|$))/iu', $mensaje, $m)) {
                $candidato = trim($m[1]);
                if (! preg_match('/^(?:nuevo|nueva|de\s+insumos)$/iu', $candidato)) {
                    $datos['nombre'] = $candidato;
                }
            }
        }

        if (! empty($datosActuales)) {
            $limpio = trim($mensaje);
            foreach ($this->camposDefinicion($datos) as $campo) {
                $k = $campo['key'];
                if (! $campo['required'] || ! empty($datos[$k])) {
                    continue;
                }
                if ($limpio !== '' && mb_strlen($limpio) <= 80) {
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

        foreach ($this->camposDefinicion($datos) as $campo) {
            $k = $campo['key'];
            $val = $datos[$k] ?? null;
            if ($campo['required'] && ($val === null || $val === '')) {
                $faltantes[] = $campo;
            }
        }

        if (! empty($datos['nombre']) && Proveedor::whereRaw('LOWER(nombre) = ?', [Str::lower(trim((string) $datos['nombre']))])->exists()) {
            $errores[] = "Ya existe un proveedor registrado con el nombre '{$datos['nombre']}'.";
        }

        return [
            'datos' => $datos,
            'faltantes' => $faltantes,
            'errores' => $errores,
            'resumen' => [
                ['etiqueta' => 'Operación', 'valor' => 'Registrar Nuevo Proveedor'],
                ['etiqueta' => 'Nombre', 'valor' => (string) ($datos['nombre'] ?? '—')],
                ['etiqueta' => 'NIT', 'valor' => ! empty($datos['nit']) ? (string) $datos['nit'] : 'No especificado'],
                ['etiqueta' => 'Teléfono', 'valor' => (string) ($datos['telefono'] ?? '—')],
                ['etiqueta' => 'Días Crédito', 'valor' => (string) ($datos['dias_credito'] ?? 0).' días'],
            ],
        ];
    }

    public function ejecutar(array $datos, User $usuario): array
    {
        $prov = $this->proveedorService->crear([
            'nombre' => trim((string) $datos['nombre']),
            'nit' => ! empty($datos['nit']) ? trim((string) $datos['nit']) : null,
            'telefono' => ! empty($datos['telefono']) ? trim((string) $datos['telefono']) : null,
            'email' => ! empty($datos['email']) ? trim((string) $datos['email']) : null,
            'contacto' => ! empty($datos['contacto']) ? trim((string) $datos['contacto']) : null,
            'dias_credito' => max(0, (int) ($datos['dias_credito'] ?? 0)),
            'activo' => true,
        ]);

        return [
            'mensaje' => "✅ Proveedor **{$prov->nombre}** registrado exitosamente y listo para asociar compras y cuentas por pagar.",
            'entidad' => 'proveedor',
            'entidad_id' => $prov->id,
            'accion_rapida' => [
                'etiqueta' => 'Abrir Proveedores',
                'url' => '/proveedores',
                'icono' => 'local_shipping',
            ],
            'reversible' => [
                'tipo' => 'proveedor',
                'entidad_id' => $prov->id,
                'etiqueta' => "Desactivar proveedor '{$prov->nombre}'",
            ],
        ];
    }
}
