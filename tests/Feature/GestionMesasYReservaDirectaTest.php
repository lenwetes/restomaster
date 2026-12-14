<?php

namespace Tests\Feature;

use App\Jobs\DespacharMensajeCrmJob;
use App\Models\Mesa;
use App\Models\Reserva;
use App\Models\Role;
use App\Models\Sucursal;
use App\Models\User;
use App\Services\MesaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Volt\Volt;
use Tests\TestCase;

class GestionMesasYReservaDirectaTest extends TestCase
{
    use RefreshDatabase;

    protected Sucursal $sucursal;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sucursal = Sucursal::create([
            'nombre' => 'Sede Principal',
            'codigo' => 'SED-01',
            'activo' => true,
        ]);

        $rolAdmin = Role::firstOrCreate(['slug' => 'admin'], ['nombre' => 'Administrador']);
        $this->admin = User::factory()->create([
            'role_id' => $rolAdmin->id,
            'sucursal_id' => $this->sucursal->id,
            'activo' => true,
        ]);
    }

    public function test_admin_puede_crear_mesas_en_orden_consecutivo_y_eliminar_mesa_con_reserva_historica(): void
    {
        $this->actingAs($this->admin);

        // Crear 3 mesas ordenadas consecutivas desde el #1
        Volt::test('mesas.index')
            ->call('abrirModalNuevaMesa')
            ->set('formMesa.numero', '1')
            ->set('formMesa.cantidad', 3)
            ->set('formMesa.zona', 'salon')
            ->set('formMesa.capacidad', 4)
            ->call('guardarMesa')
            ->assertHasNoErrors();

        $this->assertEquals(['1', '2', '3'], Mesa::orderBy('numero')->pluck('numero')->all());

        // Asociar una reserva histórica cancelada a la mesa #2
        $mesa2 = Mesa::where('numero', '2')->firstOrFail();
        $reservaVieja = Reserva::create([
            'sucursal_id' => $this->sucursal->id,
            'nombre_contacto' => 'Cliente Histórico',
            'telefono_contacto' => '3000000000',
            'fecha' => today()->subDays(5)->toDateString(),
            'hora_llegada' => '19:00',
            'duracion_min' => 120,
            'personas' => 2,
            'estado' => 'cancelada',
            'origen' => 'sistema',
            'token_publico' => 'hist-tok-123',
        ]);
        $reservaVieja->mesas()->attach($mesa2->id);

        // Admin SÍ puede eliminar la mesa #2 porque su reserva es histórica/cancelada
        $eliminada = app(MesaService::class)->eliminarMesa($mesa2, $this->admin);
        $this->assertTrue($eliminada);
        $this->assertNull(Mesa::find($mesa2->id));
    }

    public function test_admin_puede_crear_reservacion_directa_al_seleccionar_mesa(): void
    {
        Queue::fake();
        $this->actingAs($this->admin);

        $mesa = Mesa::create([
            'sucursal_id' => $this->sucursal->id,
            'numero' => '5',
            'capacidad' => 4,
            'zona' => 'salon',
            'estado' => 'libre',
        ]);

        Volt::test('mesas.index')
            ->call('abrirModalReservaDirecta', $mesa->id)
            ->set('formReservaDirecta.nombre_contacto', 'Valentina Gómez')
            ->set('formReservaDirecta.telefono_contacto', '3001234567')
            ->set('formReservaDirecta.fecha', today()->addDay()->toDateString())
            ->set('formReservaDirecta.hora_llegada', '20:00')
            ->set('formReservaDirecta.personas', 4)
            ->set('formReservaDirecta.confirmar_ahora', true)
            ->call('guardarReservaDirecta')
            ->assertHasNoErrors();

        $this->assertSame('reservada', $mesa->fresh()->estado);
        $reserva = Reserva::latest('id')->first();
        $this->assertNotNull($reserva);
        $this->assertSame('confirmada', $reserva->estado);

        Queue::assertPushed(DespacharMensajeCrmJob::class, function (DespacharMensajeCrmJob $job) use ($reserva): bool {
            return $job->reservaId === $reserva->id && str_contains($job->contenido, 'CONFIRMADA');
        });
    }
}
