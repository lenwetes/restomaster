<?php

namespace App\Services\Ai\AdminTools;

use App\Models\Cliente;
use App\Models\CuentaPorPagar;
use App\Models\Insumo;
use App\Models\Producto;
use App\Models\User;

class AdminAiBriefingService
{
    /**
     * Genera el Briefing Proactivo en vivo para el Administrador/Gerente
     * con alertas operativas accionables en 1 clic.
     *
     * @return array{
     *     generado_at: string,
     *     total_alertas: int,
     *     items: array<int, array{
     *         severidad: string,
     *         icono: string,
     *         titulo: string,
     *         detalle: string,
     *         url?: string,
     *         etiqueta_url?: string,
     *         prompt_accion?: string,
     *         etiqueta_prompt?: string
     *     }>
     * }
     */
    public function generarBriefing(User $usuario): array
    {
        $items = [];

        // 1. Insumos bajo stock mínimo
        $insumosCriticos = Insumo::where('activo', true)
            ->whereColumn('stock_actual', '<=', 'stock_minimo')
            ->orderBy('stock_actual')
            ->limit(5)
            ->get(['nombre', 'stock_actual', 'stock_minimo', 'unidad_medida']);

        $totalCriticos = Insumo::where('activo', true)
            ->whereColumn('stock_actual', '<=', 'stock_minimo')
            ->count();

        if ($totalCriticos > 0) {
            $nombres = $insumosCriticos->pluck('nombre')->take(3)->implode(', ');
            $items[] = [
                'severidad' => 'alta',
                'icono' => 'warning',
                'titulo' => "{$totalCriticos} insumo(s) en stock crítico",
                'detalle' => "Bajo mínimo: {$nombres}".($totalCriticos > 3 ? ' y más.' : '.'),
                'url' => '/inventario',
                'etiqueta_url' => 'Ver Inventario',
                'prompt_accion' => '⚠️ Insumos críticos',
                'etiqueta_prompt' => 'Auditar aquí',
            ];
        }

        // 2. Cuentas por Pagar vencidas o que vencen hoy
        $cxpUrgentes = CuentaPorPagar::whereIn('estado', ['pendiente', 'parcial'])
            ->whereDate('fecha_vencimiento', '<=', today())
            ->get(['saldo_pendiente']);

        if ($cxpUrgentes->isNotEmpty()) {
            $saldo = (float) $cxpUrgentes->sum('saldo_pendiente');
            $items[] = [
                'severidad' => 'alta',
                'icono' => 'request_quote',
                'titulo' => "{$cxpUrgentes->count()} factura(s) CxP vencidas o por vencer hoy",
                'detalle' => 'Saldo acumulado urgente: $'.number_format($saldo, 0, ',', '.').'.',
                'url' => '/cxp',
                'etiqueta_url' => 'Gestionar CxP',
            ];
        }

        // 3. Platos activos con Food Cost alto (> 35%)
        $platosMargenBajo = Producto::where('activo', true)
            ->where('precio', '>', 0)
            ->where('costo', '>', 0)
            ->whereRaw('(costo / precio) > 0.35')
            ->count();

        if ($platosMargenBajo > 0) {
            $items[] = [
                'severidad' => 'media',
                'icono' => 'trending_down',
                'titulo' => "{$platosMargenBajo} plato(s) con Food Cost superior al 35%",
                'detalle' => 'Revisa sus precios o escandallo para proteger el margen bruto.',
                'url' => '/menu',
                'etiqueta_url' => 'Revisar Menú',
            ];
        }

        // 4. Clientes con WhatsApp pendientes de aceptar Habeas Data
        $pendientesHabeas = Cliente::where('activo', true)
            ->whereNotNull('telefono')
            ->where('telefono', '!=', '')
            ->where('acepta_tratamiento_datos', false)
            ->count();

        if ($pendientesHabeas > 0) {
            $items[] = [
                'severidad' => 'info',
                'icono' => 'verified_user',
                'titulo' => "{$pendientesHabeas} cliente(s) con WhatsApp pendientes de Habeas Data",
                'detalle' => 'Puedes reenviarles la solicitud de permiso desde su ficha de cliente.',
                'url' => '/clientes',
                'etiqueta_url' => 'Ir a Clientes',
            ];
        }

        return [
            'generado_at' => now()->format('H:i'),
            'total_alertas' => count($items),
            'items' => $items,
        ];
    }
}
