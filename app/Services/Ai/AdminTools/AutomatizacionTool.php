<?php

namespace App\Services\Ai\AdminTools;

use App\Models\User;
use App\Services\Ai\AdminTools\Contracts\AdminAiToolInterface;
use App\Services\Ai\AutomatizacionIaGeneratorService;
use App\Services\AuditoriaService;
use Illuminate\Support\Str;

class AutomatizacionTool implements AdminAiToolInterface
{
    public function __construct(
        protected AutomatizacionIaGeneratorService $generatorService
    ) {}

    public function name(): string
    {
        return 'gestionar_automatizaciones';
    }

    public function etiqueta(): string
    {
        return 'Automatizaciones CRM y Fidelización';
    }

    public function icono(): string
    {
        return 'bolt';
    }

    public function descripcion(): string
    {
        return 'Diseña y crea una regla de automatización CRM (WhatsApp/Email) para eventos como clientes inactivos, cumpleaños, pedidos cobrados, reservas o encuestas negativas.';
    }

    public function soloAdmin(): bool
    {
        return false;
    }

    public function declaracionGemini(): array
    {
        return [
            'name' => $this->name(),
            'description' => $this->descripcion().' Genera borrador previo a confirmación humana.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'nombre' => ['type' => 'string', 'description' => 'Nombre corto de la automatización'],
                    'evento_disparador' => [
                        'type' => 'string',
                        'description' => 'pedido_cobrado, cliente_elegible_vip, reserva_confirmada, encuesta_negativa, cliente_inactivo, cumpleanos_cliente',
                    ],
                    'canal' => ['type' => 'string', 'description' => 'whatsapp, email o ambos'],
                    'delay_minutos' => ['type' => 'integer', 'description' => 'Minutos de espera antes de enviar (0 inmediato)'],
                    'mensaje_sugerido' => ['type' => 'string', 'description' => 'Mensaje a enviar al cliente (acepta {{nombre}}, {{restaurante}})'],
                ],
            ],
        ];
    }

    public function camposDefinicion(array $datosActuales = []): array
    {
        return [
            [
                'key' => 'nombre',
                'label' => 'Nombre de la automatización',
                'type' => 'text',
                'required' => true,
                'pregunta' => '¿Cómo quieres nombrar esta **automatización CRM**?',
                'placeholder' => 'Ej. Reactivación Clientes Inactivos 30 días',
            ],
            [
                'key' => 'evento_disparador',
                'label' => 'Evento disparador',
                'type' => 'select',
                'required' => true,
                'options' => [
                    'cliente_inactivo' => 'Cliente inactivo (+30 días)',
                    'cumpleanos_cliente' => 'Cumpleaños del cliente',
                    'pedido_cobrado' => 'Pedido cobrado en caja/delivery',
                    'reserva_confirmada' => 'Reserva confirmada',
                    'cliente_elegible_vip' => 'Cliente elegible Club VIP',
                    'encuesta_negativa' => 'Alerta encuesta negativa (1-2 ★)',
                ],
                'pregunta' => '¿Qué **evento** debe disparar esta automatización?',
            ],
            [
                'key' => 'canal',
                'label' => 'Canal de envío',
                'type' => 'select',
                'required' => true,
                'options' => [
                    'whatsapp' => 'WhatsApp',
                    'email' => 'Correo electrónico',
                    'ambos' => 'WhatsApp + Correo',
                ],
                'pregunta' => '¿Por qué **canal** se enviará? (*whatsapp*, *email* o *ambos*)',
            ],
            [
                'key' => 'delay_minutos',
                'label' => 'Espera (minutos)',
                'type' => 'number',
                'required' => false,
                'placeholder' => '0',
            ],
            [
                'key' => 'mensaje_sugerido',
                'label' => 'Mensaje de la plantilla',
                'type' => 'text',
                'required' => true,
                'pregunta' => '¿Qué **mensaje** deseas que reciba el cliente?',
                'placeholder' => 'Hola {{nombre}}, te extrañamos en {{restaurante}}...',
            ],
        ];
    }

    public function coincideIntencion(string $mensajeNormalizado): bool
    {
        return preg_match('/(?:crear|crea|agregar|agrega|configurar|configura|nueva|nuevo|diseñar|diseña).{0,30}(?:automatizaci[oó]n|regla\s+crm|flujo\s+crm|campa[ñn]a\s+autom[aá]tica)/iu', $mensajeNormalizado) === 1;
    }

    public function intentarExtraerDeTexto(string $mensaje, array $datosActuales = []): array
    {
        if (empty($datosActuales)) {
            $generado = $this->generatorService->interpretarYGenerar($mensaje);

            return [
                'nombre' => (string) ($generado['nombre'] ?? ''),
                'descripcion' => (string) ($generado['descripcion'] ?? ''),
                'evento_disparador' => (string) ($generado['evento_disparador'] ?? 'cliente_inactivo'),
                'canal' => (string) ($generado['canal'] ?? 'whatsapp'),
                'delay_minutos' => (int) ($generado['delay_minutos'] ?? 0),
                'mensaje_sugerido' => (string) ($generado['mensaje_sugerido'] ?? ''),
                'condiciones' => $generado['condiciones'] ?? [],
                'nodos' => $generado['nodos'] ?? [],
            ];
        }

        $datos = $datosActuales;
        $norm = Str::lower(trim($mensaje));

        if (str_contains($norm, 'whatsapp') && str_contains($norm, 'email')) {
            $datos['canal'] = 'ambos';
        } elseif (str_contains($norm, 'whatsapp')) {
            $datos['canal'] = 'whatsapp';
        } elseif (str_contains($norm, 'email') || str_contains($norm, 'correo')) {
            $datos['canal'] = 'email';
        }

        return $datos;
    }

    public function validarYNormalizar(array $datos, User $usuario): array
    {
        $faltantes = [];
        $errores = [];
        $eventosValidos = [
            'pedido_cobrado',
            'cliente_elegible_vip',
            'reserva_confirmada',
            'encuesta_negativa',
            'cliente_inactivo',
            'cumpleanos_cliente',
        ];

        if (! empty($datos['evento_disparador']) && ! in_array($datos['evento_disparador'], $eventosValidos, true)) {
            $datos['evento_disparador'] = 'cliente_inactivo';
        }

        if (empty($datos['canal']) || ! in_array($datos['canal'], ['whatsapp', 'email', 'ambos'], true)) {
            $datos['canal'] = 'whatsapp';
        }

        foreach ($this->camposDefinicion($datos) as $campo) {
            $k = $campo['key'];
            $val = $datos[$k] ?? null;
            if ($campo['required'] && ($val === null || $val === '')) {
                $faltantes[] = $campo;
            }
        }

        return [
            'datos' => $datos,
            'faltantes' => $faltantes,
            'errores' => $errores,
            'resumen' => [
                ['etiqueta' => 'Operación', 'valor' => 'Crear Automatización CRM'],
                ['etiqueta' => 'Nombre', 'valor' => (string) ($datos['nombre'] ?? '—')],
                ['etiqueta' => 'Evento', 'valor' => (string) ($datos['evento_disparador'] ?? '—')],
                ['etiqueta' => 'Canal', 'valor' => strtoupper((string) ($datos['canal'] ?? 'whatsapp'))],
                ['etiqueta' => 'Espera', 'valor' => (string) ((int) ($datos['delay_minutos'] ?? 0)).' min'],
            ],
            'alertas' => [
                'Solo se enviará a clientes que hayan autorizado directamente Habeas Data (Ley 1581 de 2012).',
            ],
        ];
    }

    public function ejecutar(array $datos, User $usuario): array
    {
        $flujoData = [
            'nombre' => trim((string) $datos['nombre']),
            'descripcion' => (string) ($datos['descripcion'] ?? 'Automatización creada desde Copiloto IA Admin'),
            'evento_disparador' => (string) ($datos['evento_disparador'] ?? 'cliente_inactivo'),
            'canal' => (string) ($datos['canal'] ?? 'whatsapp'),
            'delay_minutos' => max(0, (int) ($datos['delay_minutos'] ?? 0)),
            'condiciones' => is_array($datos['condiciones'] ?? null) ? $datos['condiciones'] : [],
            'mensaje_sugerido' => trim((string) $datos['mensaje_sugerido']),
            'nodos' => is_array($datos['nodos'] ?? null) ? $datos['nodos'] : [],
        ];

        $resultado = $this->generatorService->persistirAutomatizacion($flujoData, $usuario);
        $crmAuto = $resultado['crm_automatizacion'];

        app(AuditoriaService::class)->registrar(
            usuario: $usuario,
            accion: 'ai_copilot.automatizacion_creada',
            entidad: 'crm_automatizacion',
            entidadId: $crmAuto->id,
            descripcion: "Automatización CRM '{$crmAuto->nombre}' creada desde Copiloto IA.",
            datos: ['evento' => $crmAuto->evento_disparador, 'canal' => $crmAuto->canal],
        );

        return [
            'mensaje' => "✅ Automatización **{$crmAuto->nombre}** activada para el evento `{$crmAuto->evento_disparador}` por canal **".strtoupper($crmAuto->canal).'**.',
            'entidad' => 'crm_automatizacion',
            'entidad_id' => $crmAuto->id,
            'accion_rapida' => [
                'etiqueta' => 'Abrir Motor CRM',
                'url' => '/crm',
                'icono' => 'bolt',
            ],
            'reversible' => [
                'tipo' => 'crm_automatizacion',
                'entidad_id' => $crmAuto->id,
                'etiqueta' => "Desactivar automatización '{$crmAuto->nombre}'",
            ],
        ];
    }
}
