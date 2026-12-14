<?php

namespace App\Services\Ai\AdminTools;

use App\Models\Categoria;
use App\Models\CrmConfiguracion;
use App\Models\Insumo;
use App\Models\InsumoSucursal;
use App\Models\Producto;
use App\Models\User;
use App\Services\AuditoriaService;
use App\Services\MenuService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AdminAiBatchImportService
{
    public const BATCH_TTL_SECONDS = 600;

    public const MAX_ITEMS_POR_LOTE = 50;

    public function __construct(
        protected AdminAiRoleGatekeeper $gatekeeper,
        protected MenuService $menuService,
        protected AuditoriaService $auditoriaService,
    ) {}

    /**
     * Extrae un lote estructurado de platos o insumos desde texto pegado o imagen (Gemini Vision)
     * y lo guarda en caché como borrador editable para confirmación humana.
     *
     * @return array{
     *     ok: bool,
     *     batch_id?: string,
     *     tipo?: string,
     *     items?: array<int, array<string, mixed>>,
     *     mensaje: string
     * }
     *
     * @throws AuthorizationException
     */
    public function extraerBorradorLote(
        User $usuario,
        string $tipo,
        ?string $texto = null,
        ?string $imagenBase64 = null,
        ?string $mimeType = null
    ): array {
        if (! $this->gatekeeper->puedeUsarCopiloto($usuario)) {
            throw new AuthorizationException('No tienes permisos para importar lotes desde el Copiloto IA.');
        }

        $tipo = in_array($tipo, ['productos', 'insumos'], true) ? $tipo : 'productos';
        $items = [];

        if (! empty($imagenBase64) && ! empty($mimeType) && ! app()->environment('testing')) {
            $items = $this->extraerConGeminiVision($usuario, $tipo, $imagenBase64, $mimeType);
        }

        if (empty($items) && ! empty($texto)) {
            $items = $this->extraerDesdeTexto($tipo, $texto);
        }

        $items = array_slice($items, 0, self::MAX_ITEMS_POR_LOTE);

        if (empty($items)) {
            return [
                'ok' => false,
                'mensaje' => 'No pude extraer registros válidos. Usa una línea por ítem, por ejemplo: `Lomo Saltado - Parrilla - 58000` (o sube una foto nítida de la carta/factura).',
            ];
        }

        $batchId = (string) Str::uuid();
        Cache::put($this->claveLote($usuario->id, $batchId), [
            'id' => $batchId,
            'user_id' => $usuario->id,
            'tipo' => $tipo,
            'items' => $items,
            'created_at' => now()->toIso8601String(),
        ], self::BATCH_TTL_SECONDS);

        return [
            'ok' => true,
            'batch_id' => $batchId,
            'tipo' => $tipo,
            'items' => $items,
            'mensaje' => 'Se extrajeron **'.count($items).'** registros en borrador. Revisa la tabla y haz clic en **Aprobar e Importar Lote**.',
        ];
    }

    /**
     * Ejecuta la importación atómica e idempotente de un lote previamente extraído.
     *
     * @param  array<int, array<string, mixed>>|null  $itemsEditados
     * @return array{ok: bool, creados: int, omitidos: int, errores: array<int, string>, mensaje: string}
     *
     * @throws AuthorizationException
     */
    public function confirmarLote(User $usuario, string $batchId, ?array $itemsEditados = null): array
    {
        if (! $this->gatekeeper->puedeUsarCopiloto($usuario)) {
            throw new AuthorizationException('No tienes permisos para confirmar importaciones.');
        }

        $lote = Cache::pull($this->claveLote($usuario->id, $batchId));
        if (! is_array($lote) || (int) ($lote['user_id'] ?? 0) !== (int) $usuario->id) {
            return [
                'ok' => false,
                'creados' => 0,
                'omitidos' => 0,
                'errores' => [],
                'mensaje' => 'Este lote ya fue importado o expiró (vigencia 10 min).',
            ];
        }

        $tipo = (string) ($lote['tipo'] ?? 'productos');
        $items = is_array($itemsEditados) && ! empty($itemsEditados) ? $itemsEditados : ($lote['items'] ?? []);
        $items = array_slice($items, 0, self::MAX_ITEMS_POR_LOTE);

        $creados = 0;
        $omitidos = 0;
        $errores = [];

        if ($tipo === 'insumos') {
            foreach ($items as $item) {
                if (isset($item['incluir']) && ! $item['incluir']) {
                    $omitidos++;

                    continue;
                }
                $nombre = trim((string) ($item['nombre'] ?? ''));
                if ($nombre === '') {
                    $omitidos++;

                    continue;
                }
                if (Insumo::whereRaw('LOWER(nombre) = ?', [Str::lower($nombre)])->exists()) {
                    $omitidos++;
                    $errores[] = "'{$nombre}' ya existe en inventario (omitido).";

                    continue;
                }

                try {
                    DB::transaction(function () use ($item, $nombre, $usuario): void {
                        $unidad = (string) ($item['unidad_medida'] ?? 'und');
                        $costo = max(0.0, (float) ($item['costo_unitario'] ?? 0));
                        $minimo = max(0.0, (float) ($item['stock_minimo'] ?? 5));
                        $inicial = max(0.0, (float) ($item['stock_inicial'] ?? 0));

                        $ins = Insumo::create([
                            'nombre' => $nombre,
                            'codigo' => 'INS-'.strtoupper(Str::random(6)),
                            'categoria' => ! empty($item['categoria']) ? trim((string) $item['categoria']) : 'General',
                            'unidad_medida' => $unidad,
                            'stock_actual' => $inicial,
                            'stock_minimo' => $minimo,
                            'costo_unitario' => $costo,
                            'activo' => true,
                        ]);

                        if ($usuario->sucursal_id) {
                            InsumoSucursal::create([
                                'sucursal_id' => $usuario->sucursal_id,
                                'insumo_id' => $ins->id,
                                'stock_actual' => $inicial,
                                'stock_minimo' => $minimo,
                                'costo_unitario' => $costo,
                                'activo' => true,
                            ]);
                        }
                    });
                    $creados++;
                } catch (\Throwable $e) {
                    $errores[] = "Error en '{$nombre}': ".$e->getMessage();
                }
            }
        } else {
            foreach ($items as $item) {
                if (isset($item['incluir']) && ! $item['incluir']) {
                    $omitidos++;

                    continue;
                }
                $nombre = trim((string) ($item['nombre'] ?? ''));
                $precio = (float) ($item['precio'] ?? 0);
                if ($nombre === '' || $precio <= 0) {
                    $omitidos++;

                    continue;
                }
                if (Producto::whereRaw('LOWER(nombre) = ?', [Str::lower($nombre)])->exists()) {
                    $omitidos++;
                    $errores[] = "'{$nombre}' ya existe en la carta (omitido).";

                    continue;
                }

                try {
                    $catNombre = trim((string) ($item['categoria'] ?? 'Platos Fuertes')) ?: 'Platos Fuertes';
                    $categoria = Categoria::whereRaw('LOWER(nombre) = ?', [Str::lower($catNombre)])->first();
                    if (! $categoria) {
                        $categoria = $this->menuService->crearCategoria([
                            'nombre' => $catNombre,
                            'icono' => '🍽️',
                            'activo' => true,
                        ]);
                    }

                    $this->menuService->crearProducto([
                        'categoria_id' => $categoria->id,
                        'nombre' => $nombre,
                        'precio' => $precio,
                        'area_cocina' => (string) ($item['area_cocina'] ?? 'caliente'),
                        'descripcion' => ! empty($item['descripcion']) ? trim((string) $item['descripcion']) : null,
                        'activo' => true,
                    ]);
                    $creados++;
                } catch (\Throwable $e) {
                    $errores[] = "Error en '{$nombre}': ".$e->getMessage();
                }
            }
        }

        $this->auditoriaService->registrar(
            usuario: $usuario,
            accion: 'ai_copilot.lote_importado',
            entidad: $tipo,
            descripcion: "Importación por lote desde Copiloto IA ({$tipo}): {$creados} creados, {$omitidos} omitidos.",
            datos: ['tipo' => $tipo, 'creados' => $creados, 'omitidos' => $omitidos],
        );

        $etiquetaTipo = $tipo === 'insumos' ? 'insumo(s)' : 'plato(s)';

        return [
            'ok' => true,
            'creados' => $creados,
            'omitidos' => $omitidos,
            'errores' => $errores,
            'mensaje' => "✅ Importación completada: **{$creados} {$etiquetaTipo} creados**".($omitidos > 0 ? " ({$omitidos} omitidos)." : '.'),
        ];
    }

    /**
     * Parser determinista de texto pegado (1 línea por plato o insumo).
     *
     * Formatos soportados:
     * - Productos: "Nombre - Categoría - Precio [- Estación]" o "Nombre | Categoría | Precio" o "Nombre $45.000"
     * - Insumos:   "Nombre - Unidad - Costo [- StockMinimo]"
     *
     * @return array<int, array<string, mixed>>
     */
    protected function extraerDesdeTexto(string $tipo, string $texto): array
    {
        $lineas = preg_split('/\r\n|\r|\n/', trim($texto)) ?: [];
        $items = [];

        foreach ($lineas as $linea) {
            $linea = trim($linea, " \t•-*");
            if ($linea === '' || mb_strlen($linea) < 3) {
                continue;
            }

            $partes = preg_split('/\s*[\|\-;]\s*/', $linea) ?: [$linea];

            if ($tipo === 'insumos') {
                $nombre = trim((string) $partes[0]);
                $unidad = trim($partes[1] ?? 'kg');
                $costoRaw = $partes[2] ?? '0';
                $minimoRaw = $partes[3] ?? '5';

                $costo = (float) (preg_replace('/[^\d]/', '', $costoRaw) ?: 0);
                $minimo = (float) (str_replace(',', '.', preg_replace('/[^\d.,]/', '', $minimoRaw) ?: '5'));

                if ($nombre !== '') {
                    $items[] = [
                        'incluir' => true,
                        'nombre' => $nombre,
                        'unidad_medida' => in_array($unidad, ['kg', 'g', 'L', 'ml', 'und', 'lb'], true) ? $unidad : 'kg',
                        'costo_unitario' => $costo,
                        'stock_minimo' => $minimo > 0 ? $minimo : 5,
                        'stock_inicial' => 0,
                    ];
                }
            } else {
                if (count($partes) >= 3) {
                    $nombre = trim($partes[0]);
                    $categoria = trim($partes[1]) ?: 'Platos Fuertes';
                    $precio = (float) (preg_replace('/[^\d]/', '', $partes[2]) ?: 0);
                    $estacion = isset($partes[3]) ? Str::lower(trim($partes[3])) : $this->inferirEstacion($categoria);
                } elseif (preg_match('/^(.+?)\s+\$?\s*(\d{1,3}(?:[.,]\d{3})+|\d{4,7})\s*$/u', $linea, $m)) {
                    $nombre = trim($m[1], " -:\t");
                    $categoria = 'Platos Fuertes';
                    $precio = (float) (preg_replace('/[^\d]/', '', $m[2]) ?: 0);
                    $estacion = 'caliente';
                } else {
                    continue;
                }

                if ($nombre !== '' && $precio > 0) {
                    $items[] = [
                        'incluir' => true,
                        'nombre' => $nombre,
                        'categoria' => $categoria,
                        'precio' => $precio,
                        'area_cocina' => in_array($estacion, ['caliente', 'fria', 'parrilla', 'bar', 'postres'], true) ? $estacion : 'caliente',
                    ];
                }
            }
        }

        return $items;
    }

    /**
     * Extrae platos o insumos desde una imagen (foto de carta o factura) usando Gemini Vision.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function extraerConGeminiVision(User $usuario, string $tipo, string $imagenBase64, string $mimeType): array
    {
        $config = CrmConfiguracion::activa($usuario->sucursal_id);
        $apiKey = $config->obtenerApiKeyIa() ?: (string) config('services.gemini.key', '');
        if ($apiKey === '' || str_starts_with($apiKey, 'dummy')) {
            return [];
        }

        $modelo = $config->ia_modelo ?: 'gemini-2.5-flash';
        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$modelo}:generateContent?key={$apiKey}";

        $instruccion = $tipo === 'insumos'
            ? 'Extrae todos los insumos/productos de esta factura o lista en JSON estricto: [{"nombre":"...", "unidad_medida":"kg|g|L|ml|und|lb", "costo_unitario": 10000, "stock_minimo": 5, "stock_inicial": 1}]. Solo JSON array.'
            : 'Extrae todos los platos/bebidas de esta carta de restaurante en JSON estricto: [{"nombre":"...", "categoria":"...", "precio": 35000, "area_cocina":"caliente|fria|parrilla|bar|postres"}]. Solo JSON array.';

        try {
            $response = Http::timeout(25)->post($url, [
                'contents' => [
                    [
                        'role' => 'user',
                        'parts' => [
                            ['text' => $instruccion],
                            [
                                'inline_data' => [
                                    'mime_type' => $mimeType,
                                    'data' => $imagenBase64,
                                ],
                            ],
                        ],
                    ],
                ],
                'generationConfig' => [
                    'temperature' => 0.1,
                    'responseMimeType' => 'application/json',
                ],
            ]);

            if (! $response->successful()) {
                return [];
            }

            $raw = (string) $response->json('candidates.0.content.parts.0.text', '');
            $clean = trim(Str::replace(['```json', '```'], '', $raw));
            $decoded = json_decode($clean, true);

            if (! is_array($decoded)) {
                return [];
            }

            return array_values(array_map(function (mixed $row): array {
                $arr = is_array($row) ? $row : [];
                $arr['incluir'] = true;

                return $arr;
            }, $decoded));
        } catch (\Throwable $e) {
            Log::warning('Error extrayendo lote con Gemini Vision: '.$e->getMessage());

            return [];
        }
    }

    protected function inferirEstacion(string $categoria): string
    {
        $c = Str::lower($categoria);
        if (str_contains($c, 'bebida') || str_contains($c, 'coctel') || str_contains($c, 'bar')) {
            return 'bar';
        }
        if (str_contains($c, 'parrilla') || str_contains($c, 'carne') || str_contains($c, 'asado')) {
            return 'parrilla';
        }
        if (str_contains($c, 'postre') || str_contains($c, 'dulce')) {
            return 'postres';
        }
        if (str_contains($c, 'sushi') || str_contains($c, 'ensalada') || str_contains($c, 'fría') || str_contains($c, 'fria')) {
            return 'fria';
        }

        return 'caliente';
    }

    protected function claveLote(int $userId, string $batchId): string
    {
        return "ai_admin_batch:{$userId}:{$batchId}";
    }
}
