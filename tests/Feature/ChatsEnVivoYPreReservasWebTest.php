<?php

namespace Tests\Feature;

use App\Jobs\DespacharMensajeCrmJob;
use App\Models\CrmConversacion;
use App\Models\Mesa;
use App\Models\NotificacionUsuario;
use App\Models\Reserva;
use App\Models\Role;
use App\Models\Sucursal;
use App\Models\User;
use App\Services\ReservaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ChatsEnVivoYPreReservasWebTest extends TestCase
{
    use RefreshDatabase;

    public function test_reserva_publica_web_crea_pre_reservacion_notifica_admin_y_envia_aviso_al_rechazar(): void
    {
        Queue::fake();

        $sucursal = Sucursal::create([
            'nombre' => 'Sede Principal',
            'codigo' => 'SED-01',
            'activo' => true,
        ]);

        $rolAdmin = Role::firstOrCreate(['slug' => 'admin'], ['nombre' => 'Administrador']);
        $admin = User::factory()->create([
            'name' => 'Admin Principal',
            'email' => 'admin.web@restomaster.test',
            'role_id' => $rolAdmin->id,
            'sucursal_id' => $sucursal->id,
            'activo' => true,
        ]);

        $manana = today()->addDay()->toDateString();

        $this->post('/reservas/crear', [
            'nombre' => 'Andrés Mejía',
            'telefono' => '3007778899',
            'fecha' => $manana,
            'hora' => '20:00',
            'personas' => 4,
            'notas' => 'Mesa cerca a la ventana',
        ])->assertRedirect();

        $reserva = Reserva::latest('id')->first();
        $this->assertNotNull($reserva);
        $this->assertSame('solicitada', $reserva->estado);
        $this->assertSame('publico', $reserva->origen);

        // Notificación creada para el administrador con link directo a pre-reservas pendientes
        $notif = NotificacionUsuario::where('user_id', $admin->id)
            ->where('tipo', 'reserva_pendiente')
            ->first();
        $this->assertNotNull($notif);
        $this->assertSame('/reservas?estado=solicitadas_pendientes', $notif->datos['url'] ?? null);

        // Acuse de pre-reservación despachado por WhatsApp
        Queue::assertPushed(DespacharMensajeCrmJob::class, function (DespacharMensajeCrmJob $job) use ($reserva): bool {
            return $job->reservaId === $reserva->id
                && str_contains($job->contenido, 'Pre-reservación');
        });

        // Rechazar la pre-reservación despacha mensaje automático de rechazo al cliente
        app(ReservaService::class)->cancelar($reserva, 'Aforo completo en esa franja.');
        $this->assertSame('cancelada', $reserva->fresh()->estado);

        Queue::assertPushed(DespacharMensajeCrmJob::class, function (DespacharMensajeCrmJob $job) use ($reserva): bool {
            return $job->reservaId === $reserva->id
                && str_contains($job->contenido, 'no pudimos confirmar');
        });
    }

    public function test_pantalla_exclusiva_chats_en_vivo_es_accesible_y_conectada_a_pos_y_reservas(): void
    {
        $sucursal = Sucursal::create([
            'nombre' => 'Sede Principal',
            'codigo' => 'SED-01',
            'activo' => true,
        ]);

        $rolAdmin = Role::firstOrCreate(['slug' => 'admin'], ['nombre' => 'Administrador']);
        $rolCocina = Role::firstOrCreate(['slug' => 'cocina'], ['nombre' => 'Cocina']);

        $admin = User::factory()->create([
            'role_id' => $rolAdmin->id,
            'sucursal_id' => $sucursal->id,
            'activo' => true,
        ]);

        $cocinero = User::factory()->create([
            'role_id' => $rolCocina->id,
            'sucursal_id' => $sucursal->id,
            'activo' => true,
        ]);

        Mesa::create([
            'sucursal_id' => $sucursal->id,
            'numero' => '10',
            'capacidad' => 4,
            'zona' => 'salon',
            'estado' => 'libre',
        ]);

        CrmConversacion::create([
            'canal' => 'whatsapp',
            'identificador_remoto' => '573005556677',
            'nombre_contacto' => 'María Camila',
            'modo_atencion' => 'ia',
            'estado' => 'activa',
            'no_leidos_staff' => 2,
            'no_leidos_cliente' => 0,
            'ultimo_mensaje_texto' => 'Hola, quiero hacer un pedido',
            'ultimo_mensaje_at' => now(),
        ]);

        // Cocina no tiene permiso para /chats
        $this->actingAs($cocinero)->get('/chats')->assertStatus(403);

        // Admin accede a la pantalla exclusiva /chats con puentes a POS y Pre-reservas
        $this->actingAs($admin)
            ->get('/chats')
            ->assertOk()
            ->assertSee('Chats en Vivo')
            ->assertSee('María Camila')
            ->assertSee('Tomar Pedido en POS')
            ->assertSee('Pre-reservas');
    }
}
