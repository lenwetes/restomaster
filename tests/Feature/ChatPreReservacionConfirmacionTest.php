<?php

namespace Tests\Feature;

use App\Jobs\DespacharMensajeCrmJob;
use App\Models\CrmConfiguracion;
use App\Models\CrmConversacion;
use App\Models\CrmMensaje;
use App\Models\Mesa;
use App\Models\NotificacionUsuario;
use App\Models\Reserva;
use App\Models\Role;
use App\Models\Sucursal;
use App\Models\User;
use App\Services\Ai\CrmAiAgentService;
use App\Services\ReservaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ChatPreReservacionConfirmacionTest extends TestCase
{
    use RefreshDatabase;

    public function test_chat_crea_pre_reservacion_notifica_admin_y_al_confirmar_envia_mensaje_automatico(): void
    {
        Queue::fake();

        $sucursal = Sucursal::create([
            'nombre' => 'Sede Principal',
            'codigo' => 'SED-01',
            'activo' => true,
        ]);

        CrmConfiguracion::create([
            'sucursal_id' => $sucursal->id,
            'ia_activo' => true,
        ]);

        $rolAdmin = Role::firstOrCreate(['slug' => 'admin'], ['nombre' => 'Administrador']);
        $admin = User::factory()->create([
            'name' => 'Admin Reservas',
            'email' => 'admin.reservas@restomaster.test',
            'role_id' => $rolAdmin->id,
            'sucursal_id' => $sucursal->id,
            'activo' => true,
        ]);

        $mesa = Mesa::create([
            'sucursal_id' => $sucursal->id,
            'numero' => '7',
            'capacidad' => 4,
            'zona' => 'salon',
            'estado' => 'libre',
        ]);

        $conversacion = CrmConversacion::create([
            'canal' => 'whatsapp',
            'identificador_remoto' => '573001112233',
            'nombre_contacto' => 'WhatsApp 573001112233',
            'modo_atencion' => 'ia',
            'estado' => 'activa',
            'no_leidos_staff' => 0,
            'no_leidos_cliente' => 0,
        ]);

        $agent = app(CrmAiAgentService::class);
        $manana = today()->addDay()->toDateString();

        // 1. Cliente solicita reserva desde el chat con todos los datos
        $resp = $agent->procesarMensaje(
            mensaje: "Quiero reservar una mesa para 4 personas mañana {$manana} a las 19:30 a nombre de Laura Pérez teléfono 3001112233",
            telefono: '3001112233',
            sucursalId: $sucursal->id,
            clienteId: null,
            conversacion: $conversacion,
        );

        $this->assertStringContainsString('pre-reservación', mb_strtolower($resp['respuesta']));

        $reserva = Reserva::latest('id')->first();
        $this->assertNotNull($reserva);
        $this->assertSame('solicitada', $reserva->estado);
        $this->assertSame('ia_concierge', $reserva->origen);
        $this->assertCount(0, $reserva->mesas);
        $this->assertStringContainsString("[conv:{$conversacion->id}]", (string) $reserva->notas);

        // Se notificó al administrador para que la confirme
        $this->assertTrue(
            NotificacionUsuario::where('user_id', $admin->id)
                ->where('tipo', 'reserva_pendiente')
                ->exists()
        );

        // 2. Administrador confirma la pre-reservación (sin necesitar regla CrmAutomatizacion previa)
        $confirmada = app(ReservaService::class)->confirmar($reserva, $admin, [$mesa->id]);

        $this->assertSame('confirmada', $confirmada->estado);
        $this->assertCount(1, $confirmada->mesas);

        // Se publicó el mensaje automático de confirmación en el chat CRM del cliente
        $this->assertTrue(
            CrmMensaje::where('crm_conversacion_id', $conversacion->id)
                ->where('emisor', 'bot')
                ->where('contenido', 'like', '%CONFIRMADA%')
                ->exists()
        );

        // Se despachó el mensaje automático de WhatsApp al teléfono del cliente
        Queue::assertPushed(DespacharMensajeCrmJob::class, function (DespacharMensajeCrmJob $job) use ($reserva): bool {
            return $job->canal === 'whatsapp'
                && $job->reservaId === $reserva->id
                && str_contains($job->contenido, 'CONFIRMADA');
        });
    }
}
