<?php

namespace App\Console\Commands;

use App\Models\Configuracion;
use App\Models\Insumo;
use App\Models\Mesa;
use App\Models\Producto;
use App\Models\Sucursal;
use App\Models\User;
use App\Models\Zona;
use Illuminate\Console\Attributes\Aliases;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

#[Aliases(['db:estado-cero-operativo'])]
#[Description('Deja la BD en Estado 0 Estricto (Sede Única): conserva solo usuario admin, platos, inventario base, mesas libres y zonas; purga todo lo demás')]
#[Signature('restomaster:estado-cero-operativo {--force : Ejecutar sin confirmación interactiva} {--solo-una-vez : Solo ejecutar si no se ha aplicado la marca estado_cero_estricto_v2}')]
class EstadoCeroOperativoCommand extends Command
{
    public const MARCA_CLAVE = 'estado_cero_estricto_v2';

    /**
     * Tablas operativas/transaccionales a purgar en orden hijo -> padre.
     *
     * @var list<string>
     */
    public const TABLAS_OPERATIVAS = [
        'items_pedido',
        'facturas_electronicas',
        'pagos_pasarela',
        'notas_credito',
        'pedidos',
        'movimientos_caja',
        'asientos_contables',
        'turnos_caja',
        'compra_lineas',
        'pagos_cxps',
        'pagos_cxp',
        'cuentas_por_pagar',
        'compras',
        'movimientos_inventario',
        'reserva_mesa',
        'reservas',
        'encuesta_respuestas',
        'encuesta_envios',
        'encuestas',
        'crm_mensajes',
        'crm_conversaciones',
        'crm_mensaje_logs',
        'automatizacion_auditorias',
        'automatizacion_pasos',
        'automatizacion_flujos',
        'crm_automatizaciones',
        'vip_invitaciones',
        'movimientos_puntos',
        'cliente_social_accounts',
        'direcciones_cliente',
        'clientes',
        'promociones',
        'notificaciones_usuario',
        'trabajos_impresion',
        'auditoria_logs',
        'turnos_semanales',
        'turno_mesero_zonas',
        'rotacion_zonas',
        'sessions',
    ];

    public function handle(): int
    {
        if ($this->option('solo-una-vez') && Schema::hasTable('configuraciones')) {
            $yaAplicado = Configuracion::where('clave', self::MARCA_CLAVE)->value('valor');
            if ($yaAplicado === '1') {
                $this->info('==> Estado 0 Operativo ya fue aplicado anteriormente. Omitiendo para proteger operaciones reales.');

                return self::SUCCESS;
            }
        }

        if (! $this->option('force')) {
            if (! $this->confirm('¿Confirmas purgar toda la operación histórica y conservar solo credenciales, platos e inventario base?', false)) {
                $this->warn('Operación cancelada.');

                return self::SUCCESS;
            }
        }

        // Si la BD está totalmente vacía (despliegue fresco), sembrar primero catálogo/usuarios base
        if (Schema::hasTable('users') && Schema::hasTable('productos') && (User::count() === 0 || Producto::count() === 0)) {
            $this->info('==> Base vacía detectada: cargando estructura base, credenciales, platos e inventario...');
            Artisan::call('db:seed', ['--force' => true], $this->output);
        }

        $this->info('==> Purgando tablas operativas para dejar sistema en ESTADO 0 OPERATIVO...');

        $tablasExistentes = array_values(array_filter(
            self::TABLAS_OPERATIVAS,
            fn (string $tabla) => Schema::hasTable($tabla)
        ));

        DB::transaction(function () use ($tablasExistentes) {
            // Desvincular proveedor_id en insumos y eliminar proveedores con DELETE (sin CASCADE)
            // para evitar que TRUNCATE ... CASCADE borre la tabla insumos/recetas en PostgreSQL.
            if (Schema::hasTable('insumos') && Schema::hasColumn('insumos', 'proveedor_id')) {
                DB::table('insumos')->update(['proveedor_id' => null]);
            }

            if (DB::getDriverName() === 'pgsql' && ! empty($tablasExistentes)) {
                $lista = implode(', ', array_map(fn (string $t) => '"'.$t.'"', $tablasExistentes));
                DB::statement("TRUNCATE TABLE {$lista} RESTART IDENTITY CASCADE");
            } else {
                foreach ($tablasExistentes as $tabla) {
                    DB::table($tabla)->delete();
                }
            }

            if (Schema::hasTable('proveedores')) {
                DB::table('proveedores')->delete();
            }

            // Modo Sede Única: unificar a la sucursal principal y eliminar sucursales secundarias
            $sedePrincipalId = Schema::hasTable('sucursales')
                ? (Sucursal::orderBy('id')->value('id') ?? 1)
                : 1;

            // Conservar ÚNICAMENTE usuarios con rol 'admin'
            if (Schema::hasTable('users') && Schema::hasTable('roles')) {
                $adminRoleId = DB::table('roles')->where('slug', 'admin')->value('id');
                if ($adminRoleId) {
                    User::where('role_id', '!=', $adminRoleId)->delete();
                    User::where('role_id', $adminRoleId)->update([
                        'sucursal_id' => $sedePrincipalId,
                        'activo' => true,
                    ]);
                }
            }

            // Conservar mesas y zonas únicamente de la sede principal, todas libres y sin mesero
            if (Schema::hasTable('mesas')) {
                Mesa::where('sucursal_id', '!=', $sedePrincipalId)->delete();
                Mesa::query()->update([
                    'sucursal_id' => $sedePrincipalId,
                    'estado' => 'libre',
                    'mesero_id' => null,
                ]);
            }

            if (Schema::hasTable('zonas')) {
                Zona::where('sucursal_id', '!=', $sedePrincipalId)->delete();
            }

            if (Schema::hasTable('cajas')) {
                DB::table('cajas')->where('sucursal_id', '!=', $sedePrincipalId)->delete();
            }

            if (Schema::hasTable('insumo_sucursal')) {
                DB::table('insumo_sucursal')->where('sucursal_id', '!=', $sedePrincipalId)->delete();
            }

            if (Schema::hasTable('crm_configuraciones')) {
                DB::table('crm_configuraciones')
                    ->whereNotNull('sucursal_id')
                    ->where('sucursal_id', '!=', $sedePrincipalId)
                    ->delete();
            }

            if (Schema::hasTable('sucursales')) {
                Sucursal::where('id', '!=', $sedePrincipalId)->delete();
            }

            // Asegurar stock positivo en insumos base que hayan quedado en 0 por ventas históricas
            if (Schema::hasTable('insumos')) {
                Insumo::where('stock_actual', '<=', 0)->get()->each(function (Insumo $insumo) {
                    $base = max(10.0, round(((float) $insumo->stock_minimo) * 2, 2));
                    $insumo->update(['stock_actual' => $base]);
                });
            }

            // Registrar marca idempotente
            if (Schema::hasTable('configuraciones')) {
                Configuracion::updateOrCreate(
                    ['clave' => self::MARCA_CLAVE],
                    [
                        'valor' => '1',
                        'grupo' => 'sistema',
                        'descripcion' => 'Marca idempotente de Estado 0 Estricto (Sede Única, solo Admin) aplicado en despliegue.',
                    ]
                );
            }
        });

        Cache::flush();

        $this->info('✓ Sistema restablecido a ESTADO 0 ESTRICTO (Sede Única) exitosamente.');
        $this->line(sprintf(
            '  Conservados -> Admins: %d | Platos/Productos: %d | Insumos: %d | Mesas libres: %d | Zonas: %d | Sucursales: %d',
            Schema::hasTable('users') ? User::count() : 0,
            Schema::hasTable('productos') ? Producto::count() : 0,
            Schema::hasTable('insumos') ? Insumo::count() : 0,
            Schema::hasTable('mesas') ? Mesa::where('estado', 'libre')->count() : 0,
            Schema::hasTable('zonas') ? Zona::count() : 0,
            Schema::hasTable('sucursales') ? Sucursal::count() : 0
        ));
        $this->line(sprintf(
            '  En cero (0) -> Pedidos: %d | Turnos Caja: %d | Facturas DIAN: %d | Clientes: %d | Reservas: %d | CxP: %d',
            Schema::hasTable('pedidos') ? DB::table('pedidos')->count() : 0,
            Schema::hasTable('turnos_caja') ? DB::table('turnos_caja')->count() : 0,
            Schema::hasTable('facturas_electronicas') ? DB::table('facturas_electronicas')->count() : 0,
            Schema::hasTable('clientes') ? DB::table('clientes')->count() : 0,
            Schema::hasTable('reservas') ? DB::table('reservas')->count() : 0,
            Schema::hasTable('cuentas_por_pagar') ? DB::table('cuentas_por_pagar')->count() : 0
        ));

        return self::SUCCESS;
    }
}
