<?php

namespace Tests\Feature;

use App\Models\Auditoria;
use App\Models\Cliente;
use App\Models\CrmMensajeLog;
use App\Services\Ai\CrmChatOrchestratorService;
use App\Services\ClienteService;
use App\Services\HabeasDataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HabeasDataWhatsAppOptInTest extends TestCase
{
    use RefreshDatabase;

    public function test_envia_solicitud_whatsapp_y_requiere_enlace_firmado_para_aceptar(): void
    {
        $cliente = app(ClienteService::class)->crear([
            'nombre' => 'Valentina Gómez',
            'telefono' => '3001234567',
            'email' => 'valentina@ejemplo.com',
        ]);

        // Por defecto, al crearse internamente NO debe estar autorizado
        $this->assertFalse((bool) $cliente->acepta_tratamiento_datos);
        $this->assertFalse((bool) $cliente->autoriza_whatsapp);
        $this->assertFalse((bool) $cliente->autoriza_email);

        // Enviar solicitud de permiso por WhatsApp
        $res = app(HabeasDataService::class)->enviarSolicitudWhatsApp($cliente);
        $this->assertTrue($res['enviado']);
        $this->assertNotEmpty($res['enlace']);

        $this->assertTrue(
            CrmMensajeLog::where('cliente_id', $cliente->id)
                ->where('canal', 'whatsapp')
                ->exists()
        );
        $this->assertTrue(
            Auditoria::where('accion', 'habeas_data.solicitud_whatsapp_enviada')
                ->where('entidad_id', $cliente->id)
                ->exists()
        );

        // Sin firma criptográfica válida -> 403
        $this->get('/autorizacion-datos/'.$cliente->id)->assertStatus(403);

        // Con enlace firmado -> carga vista del cliente
        $this->get($res['enlace'])
            ->assertOk()
            ->assertSee('Valentina Gómez')
            ->assertSee('Ley 1581 de 2012');

        // El propio cliente acepta desde su celular
        $this->post($res['enlace'], [
            'decision' => 'aceptar',
            'acepta_tratamiento_datos' => '1',
            'autoriza_whatsapp' => '1',
            'autoriza_email' => '0',
        ])->assertRedirect($res['enlace']);

        $cliente->refresh();
        $this->assertTrue((bool) $cliente->acepta_tratamiento_datos);
        $this->assertTrue((bool) $cliente->autoriza_whatsapp);
        $this->assertFalse((bool) $cliente->autoriza_email);
        $this->assertSame('whatsapp_link', $cliente->canal_autorizacion_datos);
        $this->assertNotNull($cliente->fecha_autorizacion_datos);

        $this->assertTrue(
            Auditoria::where('accion', 'habeas_data.autorizado_por_cliente')
                ->where('entidad_id', $cliente->id)
                ->exists()
        );
    }

    public function test_cliente_puede_rechazar_desde_el_enlace_firmado(): void
    {
        $cliente = app(ClienteService::class)->crear([
            'nombre' => 'Carlos Méndez',
            'telefono' => '3009876543',
        ]);

        $enlace = app(HabeasDataService::class)->generarEnlaceConsentimiento($cliente);

        $this->post($enlace, [
            'decision' => 'rechazar',
        ])->assertRedirect($enlace);

        $cliente->refresh();
        $this->assertFalse((bool) $cliente->acepta_tratamiento_datos);
        $this->assertFalse((bool) $cliente->autoriza_whatsapp);
        $this->assertSame('rechazado_cliente', $cliente->canal_autorizacion_datos);
    }

    public function test_cliente_puede_aceptar_o_rechazar_respondiendo_en_whatsapp(): void
    {
        $cliente = app(ClienteService::class)->crear([
            'nombre' => 'Sofía Torres',
            'telefono' => '573001112233',
            'email' => 'sofia@ejemplo.com',
        ]);

        $orchestrator = app(CrmChatOrchestratorService::class);
        $conversacion = $orchestrator->obtenerOCrearConversacion('whatsapp', '573001112233', $cliente->nombre, $cliente->id);

        // Responde ACEPTO en WhatsApp
        $orchestrator->procesarMensajeCliente($conversacion, 'ACEPTO');

        $cliente->refresh();
        $this->assertTrue((bool) $cliente->acepta_tratamiento_datos);
        $this->assertTrue((bool) $cliente->autoriza_whatsapp);
        $this->assertTrue((bool) $cliente->autoriza_email);
        $this->assertSame('whatsapp_reply', $cliente->canal_autorizacion_datos);

        // Luego responde NO ACEPTO para revocar
        $orchestrator->procesarMensajeCliente($conversacion, 'NO ACEPTO');

        $cliente->refresh();
        $this->assertFalse((bool) $cliente->acepta_tratamiento_datos);
        $this->assertFalse((bool) $cliente->autoriza_whatsapp);
        $this->assertFalse((bool) $cliente->autoriza_email);
    }
}
