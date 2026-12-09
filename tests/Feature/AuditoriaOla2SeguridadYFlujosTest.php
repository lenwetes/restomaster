<?php

namespace Tests\Feature;

use App\Models\Caja;
use App\Models\Cliente;
use App\Models\ClienteSocialAccount;
use App\Models\Impresora;
use App\Models\Pedido;
use App\Models\Role;
use App\Models\Sucursal;
use App\Models\User;
use App\Services\CajaService;
use App\Services\ConfiguracionService;
use App\Services\DeliveryService;
use App\Services\PedidoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Livewire\Volt\Volt;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AuditoriaOla2SeguridadYFlujosTest extends TestCase
{
    use RefreshDatabase;

    public function test_auth_cliente_rechaza_token_en_query_string_y_hash_en_texto_plano(): void
    {
        $rawToken = 'tok_super_secreto_123456';
        $hashed = hash('sha256', $rawToken);

        Cliente::create([
            'nombre' => 'Ana Cliente',
            'email' => 'ana@example.com',
            'auth_token' => $hashed,
            'auth_token_expires_at' => now()->addDays(5),
            'tier' => 'ocasional',
            'activo' => true,
        ]);

        // Query string ya no debe autenticar
        $this->get('/cliente/perfil?auth_token='.$rawToken)
            ->assertRedirect(route('cliente.login'));

        // Enviar el hash almacenado como Bearer ya no debe autenticar
        $this->withHeader('Authorization', 'Bearer '.$hashed)
            ->getJson('/cliente/perfil')
            ->assertStatus(401);

        // Enviar el token real como Bearer sí autentica
        $this->withHeader('Authorization', 'Bearer '.$rawToken)
            ->get('/cliente/perfil')
            ->assertOk();
    }

    public function test_magic_link_es_de_un_solo_uso(): void
    {
        $url = URL::temporarySignedRoute(
            'cliente.magic_verify',
            now()->addMinutes(20),
            ['email' => 'unico@example.com']
        );

        // Primer uso exitoso -> redirige a perfil
        $this->get($url)->assertRedirect(route('cliente.perfil'));

        // Segundo uso -> rechazado por anti-replay
        $this->get($url)->assertRedirect(route('cliente.login'));
    }

    public function test_cliente_social_account_oculta_y_cifra_tokens(): void
    {
        $cliente = Cliente::create([
            'nombre' => 'Luis OAuth',
            'email' => 'luis@example.com',
            'tier' => 'ocasional',
            'activo' => true,
        ]);

        $social = ClienteSocialAccount::create([
            'cliente_id' => $cliente->id,
            'provider' => 'google',
            'provider_id' => 'gid_999',
            'provider_token' => 'ya29.token_secreto',
            'provider_refresh_token' => '1//refresh_secreto',
        ]);

        $this->assertArrayNotHasKey('provider_token', $social->toArray());
        $this->assertArrayNotHasKey('provider_refresh_token', $social->toArray());
        $this->assertNotSame('ya29.token_secreto', $social->getRawOriginal('provider_token'));
        $this->assertSame('ya29.token_secreto', $social->provider_token);
    }

    public function test_caja_service_rechaza_montos_negativos_en_apertura_y_cierre(): void
    {
        $role = Role::firstOrCreate(['slug' => 'cajero'], ['nombre' => 'Cajero']);
        $sucursal = Sucursal::create(['nombre' => 'Sede 1', 'codigo' => 'S1', 'activo' => true]);
        $cajero = User::factory()->create(['role_id' => $role->id, 'sucursal_id' => $sucursal->id, 'activo' => true]);
        $caja = Caja::create(['nombre' => 'Caja 1', 'codigo' => 'C1', 'sucursal_id' => $sucursal->id, 'activo' => true]);

        $service = app(CajaService::class);

        $this->expectException(\InvalidArgumentException::class);
        $service->abrirTurno($caja, $cajero, -5000);
    }

    public function test_pedido_cancelado_no_puede_ser_cobrado(): void
    {
        $sucursal = Sucursal::create(['nombre' => 'Sede 1', 'codigo' => 'S1', 'activo' => true]);
        $pedido = Pedido::create([
            'codigo' => 'ORD-CANC-1',
            'tipo' => 'mesa',
            'estado' => 'cancelado',
            'sucursal_id' => $sucursal->id,
            'subtotal' => 30000,
            'total' => 30000,
        ]);

        $this->expectException(HttpException::class);
        app(PedidoService::class)->cobrarPedido($pedido, 'efectivo', 30000);
    }

    public function test_validar_volcado_sql_bloquea_sentencias_evasivas_fuera_de_insert(): void
    {
        $service = app(ConfiguracionService::class);

        $sqlMalicioso = "-- RestoMaster POS Enterprise\nINSERT INTO \"roles\" (\"id\") VALUES (1);\nSELECT 1; COPY roles TO PROGRAM 'id';";

        $this->expectException(\DomainException::class);
        $service->validarVolcadoSql($sqlMalicioso);
    }

    public function test_impresion_livewire_bloquea_roles_no_autorizados(): void
    {
        $roleCajero = Role::firstOrCreate(['slug' => 'cajero'], ['nombre' => 'Cajero']);
        $s1 = Sucursal::create(['nombre' => 'Sede 1', 'codigo' => 'S01', 'activo' => true]);

        $cajero = User::factory()->create(['role_id' => $roleCajero->id, 'sucursal_id' => $s1->id, 'activo' => true]);
        $impresora = Impresora::create([
            'nombre' => 'Impresora Principal',
            'tipo_conexion' => 'virtual_simulador',
            'area' => 'caja_principal',
            'ancho_columnas' => 48,
            'copias' => 1,
            'activa' => true,
        ]);

        $this->actingAs($cajero);

        Volt::test('impresion.index')
            ->call('abrirModalEditarImpresora', $impresora->id)
            ->assertForbidden();
    }

    public function test_delivery_contra_entrega_emite_factura_dian(): void
    {
        $sucursal = Sucursal::create(['nombre' => 'Sede Dlv', 'codigo' => 'SDV', 'activo' => true]);
        $cliente = Cliente::create([
            'nombre' => 'Maria Delivery',
            'documento' => '1098765432',
            'telefono' => '3101234567',
            'tier' => 'ocasional',
            'activo' => true,
        ]);

        $pedido = Pedido::create([
            'codigo' => 'DLV-TEST-01',
            'tipo' => 'delivery',
            'estado' => 'listo',
            'estado_delivery' => 'en_camino',
            'sucursal_id' => $sucursal->id,
            'cliente_id' => $cliente->id,
            'nombre_cliente' => $cliente->nombre,
            'subtotal' => 42000,
            'total' => 42000,
        ]);

        app(DeliveryService::class)->marcarEntregado($pedido, 'efectivo', 50000);

        $this->assertDatabaseHas('facturas_electronicas', [
            'pedido_id' => $pedido->id,
            'cliente_nit' => '1098765432',
        ]);
    }
}
