<?php

namespace App\Services\Ai\AdminTools;

use App\Models\Categoria;
use App\Models\CrmAutomatizacion;
use App\Models\Insumo;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\User;
use App\Services\Ai\AdminTools\Contracts\AdminAiToolInterface;
use App\Services\AuditoriaService;
use App\Services\MenuService;
use App\Services\ProveedorService;
use App\Services\TrabajadorService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

class AdminAiToolRegistry
{
    /**
     * @var array<string, AdminAiToolInterface>
     */
    protected array $tools = [];

    public function __construct(
        protected AdminAiRoleGatekeeper $gatekeeper,
        protected AdminAiDraftStore $draftStore,
        MenuTool $menuTool,
        InventarioTool $inventarioTool,
        SalonTool $salonTool,
        ProveedorTool $proveedorTool,
        PersonalTool $personalTool,
        RecetaTool $recetaTool,
        AutomatizacionTool $automatizacionTool,
    ) {
        foreach ([$menuTool, $inventarioTool, $salonTool, $proveedorTool, $personalTool, $recetaTool, $automatizacionTool] as $tool) {
            $this->tools[$tool->name()] = $tool;
        }
    }

    /**
     * Devuelve todas las herramientas registradas (para validación interna).
     *
     * @return array<string, AdminAiToolInterface>
     */
    public function todas(): array
    {
        return $this->tools;
    }

    /**
     * Devuelve solo las herramientas autorizadas para el rol del usuario.
     *
     * @return array<string, AdminAiToolInterface>
     */
    public function paraUsuario(User $usuario): array
    {
        return array_filter(
            $this->tools,
            fn (AdminAiToolInterface $tool): bool => $this->gatekeeper->puedeEjecutarTool($usuario, $tool)
        );
    }

    /**
     * Declaraciones Gemini Function Calling filtradas estrictamente por el rol del usuario.
     *
     * @return array<int, array<string, mixed>>
     */
    public function declaracionesGeminiPara(User $usuario): array
    {
        return array_values(array_map(
            fn (AdminAiToolInterface $tool): array => $tool->declaracionGemini(),
            $this->paraUsuario($usuario)
        ));
    }

    public function obtener(string $name): ?AdminAiToolInterface
    {
        return $this->tools[$name] ?? null;
    }

    public function gatekeeper(): AdminAiRoleGatekeeper
    {
        return $this->gatekeeper;
    }

    public function draftStore(): AdminAiDraftStore
    {
        return $this->draftStore;
    }

    /**
     * Procesa un mensaje conversacional buscando:
     * 1) Bloqueo de prompt injection / comandos destructivos
     * 2) Cancelación de borrador activo
     * 3) Continuación de borrador multi-turno activo
     * 4) Inicio de una nueva acción administrativa guiada
     *
     * Devuelve null si el mensaje no corresponde a una acción operativa (pasa a analítica normal).
     *
     * @return array<string, mixed>|null
     */
    public function procesarMensajeOperativo(string $mensaje, User $usuario): ?array
    {
        if (! $this->gatekeeper->puedeUsarCopiloto($usuario)) {
            return [
                'tipo' => 'error_autorizacion',
                'mensaje' => 'Acceso denegado: El Copiloto Ejecutivo IA está restringido a Administradores y Gerentes.',
            ];
        }

        if ($this->gatekeeper->esPeticionProhibida($mensaje)) {
            app(AuditoriaService::class)->registrar(
                usuario: $usuario,
                accion: 'ai_copilot.peticion_bloqueada',
                entidad: 'ai_security',
                descripcion: 'Petición bloqueada por guardrail de seguridad (OWASP LLM01/LLM06).',
                datos: ['extracto' => Str::limit($mensaje, 140)],
            );

            return [
                'tipo' => 'error_autorizacion',
                'mensaje' => '🛡️ **Acción bloqueada por seguridad:** El Copiloto IA no permite ejecutar SQL directo, borrados masivos, saltarse la confirmación humana ni revelar credenciales del sistema.',
            ];
        }

        $norm = Str::lower(trim($mensaje));

        // Cancelación explícita de un borrador en curso
        $borradorActivo = $this->draftStore->obtenerActivo($usuario);
        if ($borradorActivo !== null && preg_match('/^(?:cancelar|cancela|salir|descartar|olv[ií]dalo|no\s+crear)\b/iu', $norm)) {
            $this->draftStore->cancelarActivo($usuario, (string) $borradorActivo['id']);

            return [
                'tipo' => 'texto',
                'mensaje' => '✖️ Borrador cancelado. ¿En qué más te ayudo hoy?',
            ];
        }

        // Detectar si el usuario intenta iniciar una nueva intención operativa
        $toolDetectada = $this->detectarToolPorIntencion($norm);

        if ($toolDetectada !== null) {
            if (! $this->gatekeeper->puedeEjecutarTool($usuario, $toolDetectada)) {
                try {
                    $this->gatekeeper->asegurarAutorizacion($usuario, $toolDetectada);
                } catch (AuthorizationException $e) {
                    return [
                        'tipo' => 'error_autorizacion',
                        'mensaje' => '🔒 **Acceso restringido:** '.$e->getMessage(),
                    ];
                }
            }

            $datosExtraidos = $toolDetectada->intentarExtraerDeTexto($mensaje, []);

            return $this->construirRespuestaBorrador($usuario, $toolDetectada, $datosExtraidos);
        }

        // Si hay un borrador activo en estado 'recolectando', continuar llenando campos
        if ($borradorActivo !== null && ($borradorActivo['estado'] ?? '') === 'recolectando') {
            $tool = $this->obtener((string) ($borradorActivo['tool'] ?? ''));
            if ($tool !== null && $this->gatekeeper->puedeEjecutarTool($usuario, $tool)) {
                $datosActuales = is_array($borradorActivo['datos'] ?? null) ? $borradorActivo['datos'] : [];
                $datosCombinados = $tool->intentarExtraerDeTexto($mensaje, $datosActuales);

                return $this->construirRespuestaBorrador($usuario, $tool, $datosCombinados, (string) $borradorActivo['id']);
            }
        }

        return null;
    }

    /**
     * Prepara un borrador a partir de argumentos estructurados devueltos por Gemini Function Calling.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function prepararDesdeFunctionCall(string $toolName, array $args, User $usuario): array
    {
        $tool = $this->obtener($toolName);
        if (! $tool) {
            return [
                'tipo' => 'error',
                'mensaje' => "La herramienta operativa '{$toolName}' no está disponible.",
            ];
        }

        $this->gatekeeper->asegurarAutorizacion($usuario, $tool);

        return $this->construirRespuestaBorrador($usuario, $tool, $args);
    }

    /**
     * Confirma y ejecuta un borrador guardado en caché (idempotente + validación server-side).
     *
     * @param  array<string, mixed>  $ediciones
     * @return array<string, mixed>
     *
     * @throws AuthorizationException
     */
    public function confirmarBorrador(User $usuario, string $draftId, array $ediciones = []): array
    {
        $borrador = $this->draftStore->obtenerPorId($usuario, $draftId);
        if (! $borrador) {
            return [
                'ok' => false,
                'mensaje' => 'Este borrador ya fue ejecutado o expiró (vigencia 10 min). Puedes iniciar una nueva solicitud.',
            ];
        }

        $tool = $this->obtener((string) ($borrador['tool'] ?? ''));
        if (! $tool) {
            return [
                'ok' => false,
                'mensaje' => 'Herramienta no encontrada para este borrador.',
            ];
        }

        // Re-verificación estricta de rol en servidor antes de tocar la BD
        $this->gatekeeper->asegurarAutorizacion($usuario, $tool);

        $datos = array_merge(
            is_array($borrador['datos'] ?? null) ? $borrador['datos'] : [],
            $ediciones
        );

        $validacion = $tool->validarYNormalizar($datos, $usuario);

        if (! empty($validacion['faltantes'])) {
            $etiquetas = array_map(fn (array $f): string => (string) $f['label'], $validacion['faltantes']);

            return [
                'ok' => false,
                'mensaje' => 'Faltan campos obligatorios antes de confirmar: '.implode(', ', $etiquetas).'.',
            ];
        }

        if (! empty($validacion['errores'])) {
            return [
                'ok' => false,
                'mensaje' => implode(' ', $validacion['errores']),
            ];
        }

        // Consumir atómicamente para evitar doble ejecución por doble clic
        $consumido = $this->draftStore->consumirAtomicamente($usuario, $draftId);
        if (! $consumido) {
            return [
                'ok' => false,
                'mensaje' => 'Esta acción ya se encontraba en proceso o fue confirmada previamente.',
            ];
        }

        $resultado = $tool->ejecutar($validacion['datos'], $usuario);

        $undoToken = null;
        if (! empty($resultado['reversible'])) {
            $undoToken = $this->draftStore->registrarUndo(
                $usuario,
                (string) $resultado['reversible']['tipo'],
                (int) $resultado['reversible']['entidad_id'],
                (string) $resultado['reversible']['etiqueta'],
            );
        }

        return [
            'ok' => true,
            'mensaje' => $resultado['mensaje'],
            'entidad' => $resultado['entidad'],
            'entidad_id' => $resultado['entidad_id'],
            'accion_rapida' => $resultado['accion_rapida'] ?? null,
            'credenciales' => $resultado['credenciales'] ?? null,
            'undo' => $undoToken ? [
                'token' => $undoToken,
                'etiqueta' => (string) $resultado['reversible']['etiqueta'],
            ] : null,
        ];
    }

    /**
     * Deshacer seguro (desactivación lógica en ventana de 5 min, nunca borrado físico).
     *
     * @return array{ok: bool, mensaje: string}
     */
    public function revertirAccion(User $usuario, string $undoToken): array
    {
        if (! $this->gatekeeper->puedeUsarCopiloto($usuario)) {
            throw new AuthorizationException('No tienes permisos para revertir acciones.');
        }

        $registro = $this->draftStore->consumirUndo($usuario, $undoToken);
        if (! $registro) {
            return [
                'ok' => false,
                'mensaje' => 'La ventana de deshacer (5 minutos) expiró o la acción ya fue revertida.',
            ];
        }

        $tipo = (string) $registro['tipo'];
        $id = (int) $registro['entidad_id'];

        if ($tipo === 'producto') {
            $prod = Producto::find($id);
            if ($prod) {
                app(MenuService::class)->desactivarProducto($prod);
            }
        } elseif ($tipo === 'categoria') {
            $cat = Categoria::find($id);
            if ($cat) {
                app(MenuService::class)->desactivarCategoria($cat);
            }
        } elseif ($tipo === 'insumo') {
            $ins = Insumo::find($id);
            if ($ins) {
                $ins->update(['activo' => false]);
            }
        } elseif ($tipo === 'proveedor') {
            $prov = Proveedor::find($id);
            if ($prov) {
                app(ProveedorService::class)->desactivar($prov);
            }
        } elseif ($tipo === 'crm_automatizacion') {
            $auto = CrmAutomatizacion::find($id);
            if ($auto) {
                $auto->update(['activa' => false]);
            }
        } elseif ($tipo === 'usuario') {
            if (! $usuario->isAdmin()) {
                throw new AuthorizationException('Solo un Administrador puede desactivar usuarios.');
            }
            $u = User::find($id);
            if ($u && ! $u->isAdmin()) {
                app(TrabajadorService::class)->desactivar($u);
            }
        }

        app(AuditoriaService::class)->registrar(
            usuario: $usuario,
            accion: 'ai_copilot.undo_ejecutado',
            entidad: $tipo,
            entidadId: $id,
            descripcion: "Desactivación rápida (Undo) ejecutada desde Copiloto IA: {$registro['etiqueta']}.",
        );

        return [
            'ok' => true,
            'mensaje' => "↩️ Acción revertida de forma segura: **{$registro['etiqueta']}**.",
        ];
    }

    protected function detectarToolPorIntencion(string $mensajeNormalizado): ?AdminAiToolInterface
    {
        foreach ($this->tools as $tool) {
            if ($tool->coincideIntencion($mensajeNormalizado)) {
                return $tool;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    protected function construirRespuestaBorrador(
        User $usuario,
        AdminAiToolInterface $tool,
        array $datos,
        ?string $draftIdExistente = null
    ): array {
        $validacion = $tool->validarYNormalizar($datos, $usuario);
        $datosLimpios = $validacion['datos'];
        $faltantes = $validacion['faltantes'];
        $errores = $validacion['errores'];
        $alertas = $validacion['alertas'] ?? [];

        if (! empty($errores)) {
            $borrador = $this->draftStore->guardarBorrador($usuario, $tool->name(), $datosLimpios, 'recolectando', $draftIdExistente);

            return [
                'tipo' => 'borrador_operativo',
                'mensaje' => "⚠️ Necesito ajustar un detalle antes de continuar con **{$tool->etiqueta()}**:\n\n- ".implode("\n- ", $errores),
                'datos' => [
                    'draft_id' => $borrador['id'],
                    'tool' => $tool->name(),
                    'etiqueta' => $tool->etiqueta(),
                    'icono' => $tool->icono(),
                    'solo_admin' => $tool->soloAdmin(),
                    'estado' => 'recolectando',
                    'campos' => $tool->camposDefinicion($datosLimpios),
                    'valores' => $datosLimpios,
                    'resumen' => $validacion['resumen'],
                    'alertas' => $alertas,
                ],
            ];
        }

        if (! empty($faltantes)) {
            $borrador = $this->draftStore->guardarBorrador($usuario, $tool->name(), $datosLimpios, 'recolectando', $draftIdExistente);
            $siguiente = $faltantes[0];
            $pregunta = (string) ($siguiente['pregunta'] ?? "¿Cuál es el valor para **{$siguiente['label']}**?");

            $progreso = '';
            $llenados = array_filter(
                $validacion['resumen'],
                fn (array $item): bool => $item['valor'] !== '—' && $item['etiqueta'] !== 'Operación'
            );
            if (! empty($llenados)) {
                $lineas = array_map(fn (array $i): string => "• **{$i['etiqueta']}:** {$i['valor']}", $llenados);
                $progreso = "\n\n**Datos recolectados hasta ahora:**\n".implode("\n", $lineas);
            }

            return [
                'tipo' => 'borrador_recolectando',
                'mensaje' => "🧭 Perfecto, vamos a completar **{$tool->etiqueta()}**.{$progreso}\n\n👉 {$pregunta}\n\n_(También puedes editar o llenar los campos directamente en la tarjeta, o escribir **cancelar**)_",
                'datos' => [
                    'draft_id' => $borrador['id'],
                    'tool' => $tool->name(),
                    'etiqueta' => $tool->etiqueta(),
                    'icono' => $tool->icono(),
                    'solo_admin' => $tool->soloAdmin(),
                    'estado' => 'recolectando',
                    'campos' => $tool->camposDefinicion($datosLimpios),
                    'valores' => $datosLimpios,
                    'resumen' => $validacion['resumen'],
                    'alertas' => $alertas,
                ],
            ];
        }

        // Todos los campos obligatorios están listos: mostrar tarjeta editable de confirmación
        $borrador = $this->draftStore->guardarBorrador($usuario, $tool->name(), $datosLimpios, 'listo_para_confirmar', $draftIdExistente);

        return [
            'tipo' => 'borrador_operativo',
            'mensaje' => "✨ **Borrador listo para confirmar ({$tool->etiqueta()}):**\nRevisa los datos a continuación (puedes editar cualquier campo inline antes de guardar) y haz clic en **Confirmar y Ejecutar**.",
            'datos' => [
                'draft_id' => $borrador['id'],
                'tool' => $tool->name(),
                'etiqueta' => $tool->etiqueta(),
                'icono' => $tool->icono(),
                'solo_admin' => $tool->soloAdmin(),
                'estado' => 'listo_para_confirmar',
                'campos' => $tool->camposDefinicion($datosLimpios),
                'valores' => $datosLimpios,
                'resumen' => $validacion['resumen'],
                'alertas' => $alertas,
            ],
        ];
    }
}
