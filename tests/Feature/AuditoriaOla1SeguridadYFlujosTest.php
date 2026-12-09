<?php

namespace Tests\Feature;

use App\Models\AsientoContable;
use App\Models\Caja;
use App\Models\Cliente;
use App\Models\CrmConfiguracion;
use App\Models\CuentaPorPagar;
use App\Models\Impresora;
use App\Models\Insumo;
use App\Models\PagoPasarela;
use App\Models\Pedido;
use App\Models\Role;
use App\Models\Sucursal;
use App\Models\TurnoCaja;
use App\Models\User;
use App\Services\CuentasPorPagarService;
use App\Services\Dian\DianPosElectronicoService;
use App\Services\Pasarela\PasarelaPagoService;
use App\Services\ReposicionRapidaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\TestCase;

class AuditoriaOla1SeguridadYFlujosTest extends TestCase
{
    use RefreshDatabase;

    public function test_bold_webhook_rechaza_solicitud_sin_firma_fail_closed(): void
    {
        config(['services.bold.secret_key' => 'bold_prod_secret_123']);

        $service = app(PasarelaPagoService::class);
        $payload = ['reference' => 'REF-1', 'status' => 'APPROVED', 'amount' => 50000];

        $this->assertFalse($service->verificarFirmaWebhook('bold', $payload, null));
        $this->assertFalse($service->verificarFirmaWebhook('bold', $payload, ''));
        $this->assertFalse($service->verificarFirmaWebhook('bold', $payload, 'firma_invalida'));

        $firmaValida = hash_hmac('sha256', (string) json_encode($payload), 'bold_prod_secret_123');
        $this->assertTrue($service->verificarFirmaWebhook('bold', $payload, $firmaValida));
    }

    public function test_wompi_webhook_rechaza_sin_secreto_y_por_discrepancia_de_monto(): void
    {
        $service = app(PasarelaPagoService::class);
        config(['services.wompi.events_secret' => null]);

        $this->assertFalse($service->verificarFirmaWebhook('wompi', [
            'signature' => ['properties' => ['transaction.id'], 'checksum' => 'abc'],
        ]));

        // Discrepancia de monto no debe aprobar el pago
        $sucursal = Sucursal::create(['nombre' => 'Sede Test', 'codigo' => 'ST1', 'activo' => true]);
        $pedido = Pedido::create([
            'codigo' => 'ORD-WMP-1',
            'tipo' => 'mesa',
            'estado' => 'pendiente_cobro',
            'sucursal_id' => $sucursal->id,
            'subtotal' => 100000,
            'total' => 100000,
        ]);

        $pago = PagoPasarela::create([
            'pedido_id' => $pedido->id,
            'sucursal_id' => $sucursal->id,
            'proveedor' => 'wompi',
            'referencia' => 'RESTO-FRAUDE-1',
            'monto' => 100000,
            'moneda' => 'COP',
            'estado' => 'pendiente',
        ]);

        $service->procesarWebhook('wompi', [
            'data' => [
                'transaction' => [
                    'id' => 'tx_1',
                    'reference' => 'RESTO-FRAUDE-1',
                    'status' => 'APPROVED',
                    'amount_in_cents' => 10000, // $100 en vez de $100.000
                ],
            ],
        ]);

        $pago->refresh();
        $this->assertSame('pendiente', $pago->estado);
    }

    public function test_crm_webhook_whatsapp_rechaza_post_sin_secreto_configurado(): void
    {
        config(['services.whatsapp.app_secret' => '']);
        CrmConfiguracion::activa()->update(['whatsapp_webhook_secret' => null]);

        $response = $this->postJson(route('crm.webhook.recibir'), ['entry' => []]);
        $response->assertStatus(403);
    }

    public function test_impresora_rechaza_caracteres_de_inyeccion_de_comandos(): void
    {
        $impresora = new Impresora([
            'nombre' => 'Maliciosa',
            'tipo_conexion' => 'usb_local',
            'driver_nombre' => 'POS-80" & calc.exe & "',
        ]);

        $res = $impresora->probarConexion();

        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('caracteres no permitidos', $res['mensaje']);
    }

    public function test_cxp_parcial_aparece_en_saldos_por_proveedor_y_listado(): void
    {
        $roleGerente = Role::firstOrCreate(['slug' => 'gerente'], ['nombre' => 'Gerente']);
        $gerente = User::factory()->create(['role_id' => $roleGerente->id, 'activo' => true]);

        $cxpService = app(CuentasPorPagarService::class);
        $cuenta = CuentaPorPagar::create([
            'proveedor_nombre' => 'Carnes Antioquia SAS',
            'proveedor_nit' => '900111222-1',
            'numero_factura' => 'FAC-PARC-01',
            'concepto' => 'Lote res',
            'monto_total' => 500000,
            'saldo_pendiente' => 500000,
            'fecha_emision' => now()->toDateString(),
            'estado' => 'pendiente',
            'user_id' => $gerente->id,
        ]);

        $cxpService->registrarPago($cuenta, 200000, $gerente, 'transferencia', 'Abono 1');

        $cuenta->refresh();
        $this->assertSame('parcial', $cuenta->estado);
        $this->assertEquals(300000.0, (float) $cuenta->saldo_pendiente);

        $saldos = $cxpService->saldosPorProveedor();
        $this->assertCount(1, $saldos);
        $this->assertEquals(300000.0, (float) $saldos->first()->saldo_pendiente);

        $this->actingAs($gerente);
        Volt::test('cxp.index')
            ->assertSee('FAC-PARC-01')
            ->assertSee('Carnes Antioquia SAS');
    }

    public function test_dian_usa_documento_del_cliente_y_no_consumidor_final(): void
    {
        $sucursal = Sucursal::create(['nombre' => 'Sede DIAN', 'codigo' => 'SD1', 'activo' => true]);
        $cliente = Cliente::create([
            'nombre' => 'Carlos Restrepo',
            'documento' => '1037654321',
            'telefono' => '3001112233',
            'tier' => 'frecuente',
            'activo' => true,
        ]);

        $pedido = Pedido::create([
            'codigo' => 'ORD-DIAN-DOC',
            'tipo' => 'mesa',
            'estado' => 'pagado',
            'sucursal_id' => $sucursal->id,
            'cliente_id' => $cliente->id,
            'nombre_cliente' => $cliente->nombre,
            'subtotal' => 80000,
            'total' => 80000,
        ]);

        $factura = app(DianPosElectronicoService::class)->emitirPosElectronico($pedido);

        $this->assertSame('1037654321', $factura->cliente_nit);
        $this->assertSame('Carlos Restrepo', $factura->cliente_nombre);
    }

    public function test_reposicion_caja_menor_recalcula_efectivo_esperado_y_crea_asiento(): void
    {
        $roleAdmin = Role::firstOrCreate(['slug' => 'admin'], ['nombre' => 'Administrador']);
        $sucursal = Sucursal::create(['nombre' => 'Sede Caja', 'codigo' => 'SC1', 'activo' => true]);
        $admin = User::factory()->create(['role_id' => $roleAdmin->id, 'sucursal_id' => $sucursal->id, 'activo' => true]);

        $caja = Caja::create([
            'nombre' => 'Caja Principal',
            'codigo' => 'CAJ-01',
            'sucursal_id' => $sucursal->id,
            'activo' => true,
        ]);

        $turno = TurnoCaja::create([
            'caja_id' => $caja->id,
            'user_id' => $admin->id,
            'apertura_en' => now(),
            'monto_inicial' => 500000,
        ]);
        $turno->forceFill([
            'estado' => 'abierto',
            'monto_esperado_efectivo' => 500000,
            'total_egresos' => 0,
        ])->save();

        $insumo = Insumo::create([
            'nombre' => 'Aceite Vegetal',
            'codigo' => 'INS-ACE-01',
            'unidad_medida' => 'L',
            'stock_actual' => 2,
            'stock_minimo' => 10,
            'costo_unitario' => 12000,
            'activo' => true,
        ]);

        $resultado = app(ReposicionRapidaService::class)->ingresarStockDirecto(
            insumoId: $insumo->id,
            cantidad: 5,
            costoUnitario: 12000,
            fuentePago: 'caja_menor',
            usuario: $admin
        );

        $this->assertTrue($resultado['egreso_caja_registrado']);

        $turno->refresh();
        $this->assertEquals(60000.0, (float) $turno->total_egresos);
        $this->assertEquals(440000.0, (float) $turno->monto_esperado_efectivo);
        $this->assertTrue(AsientoContable::where('referencia_tipo', 'movimiento_caja')->where('monto', 60000)->exists());
    }

    public function test_modal_cobro_unificado_bloquea_cajero_de_otra_sucursal(): void
    {
        $roleCajero = Role::firstOrCreate(['slug' => 'cajero'], ['nombre' => 'Cajero']);
        $s1 = Sucursal::create(['nombre' => 'Sede 1', 'codigo' => 'S01', 'activo' => true]);
        $s2 = Sucursal::create(['nombre' => 'Sede 2', 'codigo' => 'S02', 'activo' => true]);

        $cajeroS1 = User::factory()->create(['role_id' => $roleCajero->id, 'sucursal_id' => $s1->id, 'activo' => true]);
        $pedidoS2 = Pedido::create([
            'codigo' => 'ORD-S2-99',
            'tipo' => 'mesa',
            'estado' => 'pendiente_cobro',
            'sucursal_id' => $s2->id,
            'subtotal' => 45000,
            'total' => 45000,
        ]);

        $this->actingAs($cajeroS1);

        Volt::test('caja.modal-cobro-unificado')
            ->call('abrir', $pedidoS2->id)
            ->assertForbidden();
    }
}
