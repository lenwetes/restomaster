<?php

namespace App\Services;

use App\Jobs\DespacharMensajeCrmJob;
use App\Models\Cliente;
use App\Models\CrmAutomatizacion;
use App\Models\CrmConfiguracion;
use App\Models\CrmConversacion;
use App\Models\CrmMensaje;
use App\Models\Pedido;
use App\Models\Reserva;
use Carbon\Carbon;

class CrmAutomatizacionService
{
    public function __construct(
        protected EncuestaService $encuestaService,
        protected CrmWhatsAppService $whatsAppService,
        protected CrmEmailService $emailService
    ) {}

    /**
     * Procesa la automatización post-cobro de pedido (Encuesta de satisfacción).
     */
    public function procesarCobroPedido(Pedido $pedido): void
    {
        $automatizacion = CrmAutomatizacion::with(['plantillaWhatsapp', 'plantillaEmail'])
            ->activas()
            ->where('evento_disparador', 'pedido_cobrado')
            ->first();

        if (! $automatizacion) {
            return;
        }

        $cliente = $pedido->cliente;
        if (! $cliente) {
            return;
        }

        $config = CrmConfiguracion::activa($pedido->sucursal_id);

        // Generar envío de encuesta
        $encuesta = $this->encuestaService->obtenerEncuestaActiva('post_pago', $pedido->sucursal_id);
        $envio = $this->encuestaService->generarEnvio($encuesta, $cliente, $pedido->id);
        $urlEncuesta = route('encuesta.responder', $envio->token);

        $delayMinutos = $automatizacion->delay_minutos ?? $config->delay_encuesta_minutos;

        // Variables dinámicas
        $variables = [
            'nombre' => $cliente->nombre,
            'restaurante' => 'RestoMaster',
            'url_encuesta' => $urlEncuesta,
            'codigo_pedido' => $pedido->codigo,
            'total' => '$'.number_format($pedido->total, 2),
        ];

        // 1. Canal WhatsApp si está habilitado en la regla y el cliente tiene teléfono
        if (in_array($automatizacion->canal, ['whatsapp', 'ambos']) && ! empty($cliente->telefono)) {
            $plantilla = $automatizacion->plantillaWhatsapp;
            $contenido = $plantilla
                ? $plantilla->renderizar($variables)
                : "¡Hola {$cliente->nombre}! Gracias por visitarnos en RestoMaster. Califícanos aquí: {$urlEncuesta}";

            $job = new DespacharMensajeCrmJob(
                canal: 'whatsapp',
                destinatario: $cliente->telefono,
                contenido: $contenido,
                templateName: $plantilla?->whatsapp_template_name,
                templateParams: [$cliente->nombre, $urlEncuesta],
                clienteId: $cliente->id,
                pedidoId: $pedido->id,
                automatizacionId: $automatizacion->id,
                sucursalId: $pedido->sucursal_id,
                urlEncuesta: $urlEncuesta,
                encuestaEnvioId: $envio->id
            );

            if ($delayMinutos > 0) {
                dispatch($job)->delay(now()->addMinutes($delayMinutos));
            } else {
                dispatch($job);
            }
        }

        // 2. Canal Email si está habilitado en la regla o fallback si no hay teléfono
        $debeEnviarEmail = in_array($automatizacion->canal, ['email', 'ambos']) ||
            ($automatizacion->canal === 'whatsapp' && empty($cliente->telefono));

        if ($debeEnviarEmail && ! empty($cliente->email)) {
            $plantillaEmail = $automatizacion->plantillaEmail;
            $asunto = "¿Cómo estuvo tu experiencia en RestoMaster, {$cliente->nombre}?";
            if ($plantillaEmail?->asunto) {
                $asunto = $plantillaEmail->asunto;
                foreach ($variables as $clave => $valor) {
                    $asunto = str_replace('{{'.$clave.'}}', (string) $valor, $asunto);
                }
            }
            $contenidoHtml = $plantillaEmail?->renderizar($variables);

            $jobEmail = new DespacharMensajeCrmJob(
                canal: 'email',
                destinatario: $cliente->email,
                contenido: $contenidoHtml ?? '',
                asunto: $asunto,
                clienteId: $cliente->id,
                pedidoId: $pedido->id,
                automatizacionId: $automatizacion->id,
                sucursalId: $pedido->sucursal_id,
                urlEncuesta: $urlEncuesta,
                encuestaEnvioId: $envio->id
            );

            if ($delayMinutos > 0) {
                dispatch($jobEmail)->delay(now()->addMinutes($delayMinutos));
            } else {
                dispatch($jobEmail);
            }
        }
    }

    /**
     * Procesa la confirmación de una reserva enviando notificación WhatsApp inmediata.
     */
    public function procesarConfirmacionReserva(Reserva $reserva): void
    {
        $automatizacion = CrmAutomatizacion::with('plantillaWhatsapp')
            ->activas()
            ->where('evento_disparador', 'reserva_confirmada')
            ->first();

        $telefonoCliente = $reserva->cliente !== null ? (string) ($reserva->cliente->telefono ?? '') : '';
        $telefono = trim((string) ($reserva->telefono_contacto ?: $telefonoCliente));
        $reserva->loadMissing('mesas');

        $mesaNombre = $reserva->mesas->pluck('numero')->map(fn ($n) => "#{$n}")->implode(', ') ?: 'Asignada al llegar';
        $nombreCliente = $reserva->nombre_contacto ?: ($reserva->cliente?->nombre ?: 'Estimado Cliente');
        $nombreRestaurante = (string) config('app.name', 'RestoMaster');

        $variables = [
            'nombre' => $nombreCliente,
            'restaurante' => $nombreRestaurante,
            'fecha_reserva' => Carbon::parse($reserva->fecha)->format('d/m/Y'),
            'hora_reserva' => substr((string) $reserva->hora_llegada, 0, 5),
            'personas' => $reserva->personas,
            'mesa' => $mesaNombre,
        ];

        $plantilla = $automatizacion?->plantillaWhatsapp;
        $contenido = $plantilla
            ? $plantilla->renderizar($variables)
            : "✅ *¡Tu reserva #{$reserva->id} ha sido CONFIRMADA!*\n\n"
                ."Hola {$nombreCliente}, el equipo de *{$nombreRestaurante}* confirmó tu mesa:\n"
                ."• 📅 Fecha: {$variables['fecha_reserva']}\n"
                ."• ⏰ Hora: {$variables['hora_reserva']}\n"
                ."• 👥 Comensales: {$variables['personas']} personas\n"
                ."• 📍 Mesa asignada: {$mesaNombre}\n\n"
                .'¡Te esperamos!';

        // 1. Publicar mensaje automático en el chat CRM asociado (Web Chat o WhatsApp Inbox)
        $conversacion = $this->resolverConversacionDeReserva($reserva, $telefono);
        if ($conversacion) {
            CrmMensaje::create([
                'crm_conversacion_id' => $conversacion->id,
                'emisor' => 'bot',
                'contenido' => $contenido,
                'canal_origen' => $conversacion->canal,
                'estado_entrega' => 'enviado',
                'metadata_ia' => [
                    'motivo' => 'reserva_confirmada_automatica',
                    'reserva_id' => $reserva->id,
                ],
            ]);

            $conversacion->update([
                'ultimo_mensaje_texto' => $contenido,
                'ultimo_mensaje_at' => now(),
                'no_leidos_cliente' => $conversacion->no_leidos_cliente + 1,
            ]);
        }

        // 2. Despachar notificación automática por WhatsApp siempre que exista un número telefónico válido
        $soloDigitos = preg_replace('/[^\d]/', '', $telefono);
        if (is_string($soloDigitos) && strlen($soloDigitos) >= 7) {
            dispatch(new DespacharMensajeCrmJob(
                canal: 'whatsapp',
                destinatario: $telefono,
                contenido: $contenido,
                templateName: $plantilla?->whatsapp_template_name,
                templateParams: [$nombreCliente, $variables['fecha_reserva'], $variables['hora_reserva'], $mesaNombre],
                clienteId: $reserva->cliente_id,
                reservaId: $reserva->id,
                automatizacionId: $automatizacion?->id,
                sucursalId: $reserva->sucursal_id
            ));
        }
    }

    /**
     * Notifica automáticamente al cliente cuando una pre-reservación es rechazada/no disponible.
     */
    public function procesarRechazoReserva(Reserva $reserva, ?string $motivo = null): void
    {
        $clienteModel = $reserva->cliente;
        $telefonoCliente = $clienteModel instanceof Cliente ? (string) ($clienteModel->telefono ?? '') : '';
        $telefono = trim((string) ($reserva->telefono_contacto ?: $telefonoCliente));
        $nombreCliente = $reserva->nombre_contacto ?: ($clienteModel instanceof Cliente ? $clienteModel->nombre : 'Estimado Cliente');
        $nombreRestaurante = (string) config('app.name', 'RestoMaster');
        $fechaFmt = Carbon::parse($reserva->fecha)->format('d/m/Y');
        $horaFmt = substr((string) $reserva->hora_llegada, 0, 5);

        $contenido = "Hola {$nombreCliente}, lamentablemente no pudimos confirmar tu pre-reservación #{$reserva->id} en *{$nombreRestaurante}* para el *{$fechaFmt}* a las *{$horaFmt}* ({$reserva->personas} personas)."
            .(! empty($motivo) ? "\n\nMotivo: {$motivo}" : '')
            ."\n\nSi deseas reprogramar en otro horario, respóndenos por este medio y con gusto te ayudamos.";

        $conversacion = $this->resolverConversacionDeReserva($reserva, $telefono);
        if ($conversacion) {
            CrmMensaje::create([
                'crm_conversacion_id' => $conversacion->id,
                'emisor' => 'bot',
                'contenido' => $contenido,
                'canal_origen' => $conversacion->canal,
                'estado_entrega' => 'enviado',
                'metadata_ia' => [
                    'motivo' => 'reserva_rechazada_automatica',
                    'reserva_id' => $reserva->id,
                ],
            ]);

            $conversacion->update([
                'ultimo_mensaje_texto' => $contenido,
                'ultimo_mensaje_at' => now(),
                'no_leidos_cliente' => $conversacion->no_leidos_cliente + 1,
            ]);
        }

        $soloDigitos = preg_replace('/[^\d]/', '', $telefono);
        if (is_string($soloDigitos) && strlen($soloDigitos) >= 7) {
            dispatch(new DespacharMensajeCrmJob(
                canal: 'whatsapp',
                destinatario: $telefono,
                contenido: $contenido,
                clienteId: $reserva->cliente_id,
                reservaId: $reserva->id,
                sucursalId: $reserva->sucursal_id,
            ));
        }
    }

    /**
     * Localiza la conversación CRM (web o whatsapp) desde la que se originó la pre-reservación.
     */
    protected function resolverConversacionDeReserva(Reserva $reserva, string $telefono): ?CrmConversacion
    {
        if (! empty($reserva->notas) && preg_match('/\[conv:(\d+)\]/', (string) $reserva->notas, $m)) {
            $conv = CrmConversacion::find((int) $m[1]);
            if ($conv) {
                return $conv;
            }
        }

        if ($reserva->cliente_id) {
            $conv = CrmConversacion::where('cliente_id', $reserva->cliente_id)
                ->latest('updated_at')
                ->first();
            if ($conv) {
                return $conv;
            }
        }

        $soloDigitos = preg_replace('/[^\d]/', '', $telefono);
        if (is_string($soloDigitos) && strlen($soloDigitos) >= 7) {
            return CrmConversacion::where('canal', 'whatsapp')
                ->where(function ($q) use ($telefono, $soloDigitos) {
                    $q->where('identificador_remoto', $telefono)
                        ->orWhere('identificador_remoto', $soloDigitos)
                        ->orWhere('identificador_remoto', 'like', "%{$soloDigitos}");
                })
                ->latest('updated_at')
                ->first();
        }

        return null;
    }

    /**
     * Procesa el recordatorio 2 horas antes de la reserva.
     */
    public function procesarRecordatorioReserva(Reserva $reserva): void
    {
        $automatizacion = CrmAutomatizacion::with('plantillaWhatsapp')
            ->activas()
            ->where('evento_disparador', 'reserva_recordatorio_2h')
            ->first();

        if (! $automatizacion) {
            return;
        }

        $telefono = $reserva->telefono_contacto ?: $reserva->cliente?->telefono;
        if (empty($telefono)) {
            return;
        }

        $mesaNombre = $reserva->mesas->pluck('numero')->implode(', ') ?: 'Asignada';
        $nombreCliente = $reserva->nombre_contacto ?: ($reserva->cliente?->nombre ?: 'Estimado Cliente');

        $variables = [
            'nombre' => $nombreCliente,
            'restaurante' => 'RestoMaster',
            'hora_reserva' => substr($reserva->hora_llegada, 0, 5),
            'mesa' => $mesaNombre,
        ];

        $plantilla = $automatizacion->plantillaWhatsapp;
        $contenido = $plantilla
            ? $plantilla->renderizar($variables)
            : "¡Hola {$nombreCliente}! Te recordamos que hoy a las {$variables['hora_reserva']} te esperamos en RestoMaster.";

        dispatch(new DespacharMensajeCrmJob(
            canal: 'whatsapp',
            destinatario: $telefono,
            contenido: $contenido,
            templateName: $plantilla?->whatsapp_template_name,
            templateParams: [$nombreCliente, $variables['hora_reserva'], $mesaNombre],
            clienteId: $reserva->cliente_id,
            reservaId: $reserva->id,
            automatizacionId: $automatizacion->id,
            sucursalId: $reserva->sucursal_id
        ));
    }

    /**
     * Evalúa si la hora actual está dentro del horario anti-spam configurado.
     */
    public function estaEnHorarioPermitido(?int $sucursalId = null): bool
    {
        $config = CrmConfiguracion::activa($sucursalId);
        $ahora = now()->format('H:i');

        return $ahora >= $config->horario_envio_inicio && $ahora <= $config->horario_envio_fin;
    }
}
