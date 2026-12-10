<?php

namespace App\Services;

use App\Models\Cliente;
use App\Models\CrmMensajeLog;
use App\Models\User;
use Illuminate\Support\Facades\URL;

class HabeasDataService
{
    public const VALIDEZ_ENLACE_DIAS = 7;

    public function __construct(
        protected CrmWhatsAppService $whatsAppService,
        protected AuditoriaService $auditoriaService,
    ) {}

    /**
     * Genera un enlace firmado temporal (7 días) para que el propio cliente
     * revise y acepte/rechace la política de Habeas Data (Ley 1581 de 2012).
     */
    public function generarEnlaceConsentimiento(Cliente $cliente): string
    {
        return URL::temporarySignedRoute(
            'cliente.habeas-data.mostrar',
            now()->addDays(self::VALIDEZ_ENLACE_DIAS),
            ['cliente' => $cliente->id]
        );
    }

    /**
     * Envía al WhatsApp del cliente la solicitud de autorización de Habeas Data.
     *
     * @return array{enviado: bool, mensaje: string, enlace: ?string, log: ?CrmMensajeLog}
     */
    public function enviarSolicitudWhatsApp(
        Cliente $cliente,
        ?int $sucursalId = null,
        ?User $solicitadoPor = null
    ): array {
        $telefono = trim((string) ($cliente->telefono ?? ''));
        if ($telefono === '') {
            return [
                'enviado' => false,
                'mensaje' => 'El cliente no tiene número de WhatsApp registrado.',
                'enlace' => null,
                'log' => null,
            ];
        }

        if ($cliente->acepta_tratamiento_datos) {
            return [
                'enviado' => false,
                'mensaje' => 'El cliente ya autorizó previamente el tratamiento de sus datos.',
                'enlace' => null,
                'log' => null,
            ];
        }

        $enlace = $this->generarEnlaceConsentimiento($cliente);
        $nombreRestaurante = (string) config('app.name', 'RestoMaster');
        $primerNombre = explode(' ', trim($cliente->nombre))[0] ?: 'Cliente';

        $texto = "Hola {$primerNombre} 👋, gracias por visitarnos en *{$nombreRestaurante}*.\n\n"
            ."En cumplimiento de la *Ley 1581 de 2012 (Habeas Data)*, necesitamos *tu autorización directa* para guardar tus datos de contacto, emitir facturación electrónica, acumular puntos de fidelidad y enviarte estado de pedidos o promociones.\n\n"
            ."👉 Revisa y elige tus permisos aquí:\n{$enlace}\n\n"
            .'También puedes responder *ACEPTO* a este mensaje si autorizas el tratamiento de datos y notificaciones por WhatsApp. Si no deseas autorizar, simplemente ignora este mensaje o responde *NO ACEPTO*.';

        $log = $this->whatsAppService->enviarMensaje(
            telefono: $telefono,
            contenido: $texto,
            clienteId: $cliente->id,
            sucursalId: $sucursalId,
        );

        $this->auditoriaService->registrar(
            usuario: $solicitadoPor ?? auth()->user(),
            accion: 'habeas_data.solicitud_whatsapp_enviada',
            entidad: 'cliente',
            entidadId: $cliente->id,
            descripcion: "Solicitud de autorización Habeas Data enviada por WhatsApp a {$cliente->nombre} ({$telefono}).",
            datos: [
                'telefono' => $telefono,
                'log_id' => $log->id,
                'estado_envio' => $log->estado,
            ],
        );

        return [
            'enviado' => true,
            'mensaje' => "Solicitud de autorización Habeas Data enviada al WhatsApp {$telefono}.",
            'enlace' => $enlace,
            'log' => $log,
        ];
    }

    /**
     * Registra la decisión directa del cliente (evidencia legal auditable).
     */
    public function registrarDecisionCliente(
        Cliente $cliente,
        bool $aceptaDatos,
        bool $autorizaWhatsapp,
        bool $autorizaEmail,
        string $canal = 'whatsapp_link',
        ?string $ipCliente = null
    ): Cliente {
        $cliente->update([
            'acepta_tratamiento_datos' => $aceptaDatos,
            'fecha_autorizacion_datos' => $aceptaDatos ? now() : null,
            'canal_autorizacion_datos' => $aceptaDatos ? $canal : 'rechazado_cliente',
            'autoriza_whatsapp' => $aceptaDatos && $autorizaWhatsapp,
            'autoriza_email' => $aceptaDatos && $autorizaEmail,
        ]);

        $this->auditoriaService->registrar(
            usuario: null,
            accion: $aceptaDatos ? 'habeas_data.autorizado_por_cliente' : 'habeas_data.rechazado_por_cliente',
            entidad: 'cliente',
            entidadId: $cliente->id,
            descripcion: $aceptaDatos
                ? "El cliente {$cliente->nombre} aceptó directamente el tratamiento de datos vía {$canal}."
                : "El cliente {$cliente->nombre} rechazó o revocó la autorización de tratamiento de datos vía {$canal}.",
            datos: [
                'canal' => $canal,
                'acepta_tratamiento_datos' => $aceptaDatos,
                'autoriza_whatsapp' => $aceptaDatos && $autorizaWhatsapp,
                'autoriza_email' => $aceptaDatos && $autorizaEmail,
                'ip_cliente' => $ipCliente,
                'fecha_utc' => now()->toIso8601String(),
            ],
        );

        return $cliente->fresh();
    }
}
