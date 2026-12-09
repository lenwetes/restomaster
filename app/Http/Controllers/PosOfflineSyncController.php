<?php

namespace App\Http\Controllers;

use App\Models\Mesa;
use App\Models\Pedido;
use App\Services\PedidoService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PosOfflineSyncController extends Controller
{
    public function __construct(
        protected PedidoService $pedidoService
    ) {}

    /**
     * Sincroniza en lote comandas generadas offline en IndexedDB.
     */
    public function sincronizar(Request $request): JsonResponse
    {
        $usuario = $request->user();
        if (! $usuario) {
            return response()->json(['error' => 'No autenticado.'], 401);
        }

        $validated = $request->validate([
            'comandas' => ['required', 'array', 'min:1', 'max:50'],
            'comandas.*.uuid' => ['required', 'string', 'max:100'],
            'comandas.*.mesa_id' => ['nullable', 'integer'],
            'comandas.*.sucursal_id' => ['nullable', 'integer'],
            'comandas.*.cliente_id' => ['nullable', 'integer'],
            'comandas.*.nombre_cliente' => ['nullable', 'string', 'max:150'],
            'comandas.*.items' => ['required', 'array', 'min:1'],
            'comandas.*.items.*.producto_id' => ['required', 'integer'],
            'comandas.*.items.*.cantidad' => ['required', 'integer', 'min:1', 'max:100'],
            'comandas.*.items.*.notas' => ['nullable', 'string', 'max:255'],
        ]);

        $comandas = $validated['comandas'];
        $sincronizados = [];
        $fallidos = [];

        foreach ($comandas as $c) {
            $uuid = (string) $c['uuid'];

            // 1. Idempotencia: Si ya fue sincronizada previamente
            $existente = Pedido::where('idempotencia_uuid', $uuid)->first();
            if ($existente) {
                $sincronizados[] = [
                    'uuid' => $uuid,
                    'pedido_id' => $existente->id,
                    'codigo' => $existente->codigo,
                    'estado' => 'ya_existia',
                ];

                continue;
            }

            try {
                $pedido = DB::transaction(function () use ($c, $uuid, $usuario) {
                    $mesaId = $c['mesa_id'] ?? null;
                    $mesa = $mesaId ? Mesa::find($mesaId) : null;
                    $sucursalId = $usuario->isAdmin()
                        ? (int) ($c['sucursal_id'] ?? $mesa?->sucursal_id ?? $usuario->sucursal_id ?? 1)
                        : (int) ($usuario->sucursal_id ?? 1);

                    if ($mesa && ! $usuario->isAdmin() && $mesa->sucursal_id && (int) $mesa->sucursal_id !== $sucursalId) {
                        throw new AuthorizationException('La mesa no pertenece a tu sucursal.');
                    }

                    $items = array_map(fn ($it) => [
                        'producto_id' => (int) $it['producto_id'],
                        'cantidad' => (int) ($it['cantidad'] ?? 1),
                        'notas' => $it['notas'] ?? null,
                    ], $c['items']);

                    $pedidoData = [
                        'tipo' => 'mesa',
                        'estado' => 'abierto',
                        'sucursal_id' => $sucursalId,
                        'mesa_id' => $mesa?->id,
                        'cliente_id' => $c['cliente_id'] ?? null,
                        'nombre_cliente' => $c['nombre_cliente'] ?? null,
                        'mesero_id' => $usuario->id,
                        'idempotencia_uuid' => $uuid,
                        'canal_origen' => 'pos_offline',
                    ];

                    $nuevoPedido = $this->pedidoService->crearPedido($pedidoData, $items, $usuario);
                    $nuevoPedido = $this->pedidoService->enviarACocina($nuevoPedido);

                    // Actualizar estado de mesa a ocupada
                    if ($mesa) {
                        $mesa->update([
                            'estado' => 'ocupada',
                            'mesero_id' => $usuario->id,
                        ]);
                    }

                    return $nuevoPedido;
                });

                $sincronizados[] = [
                    'uuid' => $uuid,
                    'pedido_id' => $pedido->id,
                    'codigo' => $pedido->codigo,
                    'estado' => 'creado',
                ];
            } catch (\Throwable $e) {
                Log::error("Fallo al sincronizar comanda offline {$uuid}: {$e->getMessage()}");
                $fallidos[] = [
                    'uuid' => $uuid,
                    'error' => 'No fue posible sincronizar esta comanda.',
                ];
            }
        }

        return response()->json([
            'status' => 'success',
            'sincronizados' => $sincronizados,
            'fallidos' => $fallidos,
            'total_procesados' => count($sincronizados),
        ]);
    }
}
