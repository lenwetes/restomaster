<?php

namespace Tests\Feature;

use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\Insumo;
use App\Models\Mesa;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\Role;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EstadoCeroOperativoCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_conserva_credenciales_platos_insumos_y_mesas_libres_pero_purga_operacion_y_es_idempotente(): void
    {
        $role = Role::firstOrCreate(['slug' => 'admin'], ['nombre' => 'Administrador']);
        $sucursal = Sucursal::create(['nombre' => 'Sede Principal', 'codigo' => 'SP1', 'activo' => true]);
        $user = User::factory()->create(['role_id' => $role->id, 'sucursal_id' => $sucursal->id, 'activo' => true]);

        $cat = Categoria::create(['nombre' => 'Parrilla', 'slug' => 'parrilla', 'orden' => 1, 'activo' => true]);
        $producto = Producto::create([
            'categoria_id' => $cat->id,
            'nombre' => 'Bife de Chorizo',
            'slug' => 'bife-chorizo',
            'precio' => 65000,
            'area_cocina' => 'caliente',
            'activo' => true,
        ]);
        $insumo = Insumo::create([
            'nombre' => 'Lomo Ancho',
            'codigo' => 'INS-LOMO-1',
            'unidad_medida' => 'kg',
            'stock_actual' => 0,
            'stock_minimo' => 8,
            'costo_unitario' => 45000,
            'activo' => true,
        ]);
        $mesa = Mesa::create([
            'sucursal_id' => $sucursal->id,
            'numero' => '1',
            'capacidad' => 4,
            'zona' => 'salon',
            'estado' => 'ocupada',
            'mesero_id' => $user->id,
        ]);

        // Datos operativos a purgar
        $cliente = Cliente::create(['nombre' => 'Cliente Histórico', 'telefono' => '3001234567', 'tier' => 'vip', 'activo' => true]);
        Pedido::create([
            'codigo' => 'ORD-HIST-1',
            'tipo' => 'mesa',
            'estado' => 'pagado',
            'sucursal_id' => $sucursal->id,
            'mesa_id' => $mesa->id,
            'cliente_id' => $cliente->id,
            'subtotal' => 65000,
            'total' => 65000,
        ]);

        // 1. Primera ejecución: limpia operación y conserva base
        $this->artisan('restomaster:estado-cero-operativo', ['--force' => true, '--solo-una-vez' => true])
            ->assertExitCode(0);

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseHas('productos', ['id' => $producto->id]);
        $this->assertDatabaseHas('insumos', ['id' => $insumo->id]);
        $this->assertSame(0, Pedido::count());
        $this->assertSame(0, Cliente::count());

        $mesa->refresh();
        $this->assertSame('libre', $mesa->estado);
        $this->assertNull($mesa->mesero_id);

        $insumo->refresh();
        $this->assertGreaterThan(0, (float) $insumo->stock_actual);

        // 2. Segunda ejecución con --solo-una-vez: NO borra pedidos reales nuevos
        Pedido::create([
            'codigo' => 'ORD-NUEVO-REAL',
            'tipo' => 'mesa',
            'estado' => 'abierto',
            'sucursal_id' => $sucursal->id,
            'mesa_id' => $mesa->id,
            'subtotal' => 65000,
            'total' => 65000,
        ]);

        $this->artisan('restomaster:estado-cero-operativo', ['--force' => true, '--solo-una-vez' => true])
            ->assertExitCode(0);

        $this->assertDatabaseHas('pedidos', ['codigo' => 'ORD-NUEVO-REAL']);
    }
}
