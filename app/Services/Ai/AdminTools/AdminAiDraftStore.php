<?php

namespace App\Services\Ai\AdminTools;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class AdminAiDraftStore
{
    public const DRAFT_TTL_SECONDS = 600; // 10 minutos

    public const UNDO_TTL_SECONDS = 300; // 5 minutos

    /**
     * Crea o actualiza el borrador activo de un usuario en caché con UUID de un solo uso.
     *
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    public function guardarBorrador(
        User $usuario,
        string $toolName,
        array $datos,
        string $estado = 'recolectando',
        ?string $draftIdExistente = null
    ): array {
        $draftId = $draftIdExistente ?: (string) Str::uuid();
        $expira = now()->addSeconds(self::DRAFT_TTL_SECONDS);

        $borrador = [
            'id' => $draftId,
            'tool' => $toolName,
            'user_id' => $usuario->id,
            'sucursal_id' => $usuario->sucursal_id,
            'datos' => $datos,
            'estado' => $estado, // recolectando | listo_para_confirmar
            'updated_at' => now()->toIso8601String(),
            'expires_at' => $expira->toIso8601String(),
        ];

        Cache::put($this->claveBorrador($usuario->id, $draftId), $borrador, self::DRAFT_TTL_SECONDS);
        Cache::put($this->claveActivo($usuario->id), $draftId, self::DRAFT_TTL_SECONDS);

        return $borrador;
    }

    /**
     * Obtiene el borrador activo actual del usuario (si no expiró).
     *
     * @return array<string, mixed>|null
     */
    public function obtenerActivo(User $usuario): ?array
    {
        $draftId = Cache::get($this->claveActivo($usuario->id));
        if (! is_string($draftId) || $draftId === '') {
            return null;
        }

        return $this->obtenerPorId($usuario, $draftId);
    }

    /**
     * Obtiene un borrador específico validando pertenencia al usuario.
     *
     * @return array<string, mixed>|null
     */
    public function obtenerPorId(User $usuario, string $draftId): ?array
    {
        $borrador = Cache::get($this->claveBorrador($usuario->id, $draftId));
        if (! is_array($borrador)) {
            return null;
        }

        if ((int) ($borrador['user_id'] ?? 0) !== (int) $usuario->id) {
            return null;
        }

        return $borrador;
    }

    /**
     * Consume el borrador de forma atómica (idempotente: doble clic no duplica registros).
     *
     * @return array<string, mixed>|null
     */
    public function consumirAtomicamente(User $usuario, string $draftId): ?array
    {
        $borrador = Cache::pull($this->claveBorrador($usuario->id, $draftId));

        if (! is_array($borrador)) {
            return null;
        }

        if ((int) ($borrador['user_id'] ?? 0) !== (int) $usuario->id) {
            return null;
        }

        $activoId = Cache::get($this->claveActivo($usuario->id));
        if ($activoId === $draftId) {
            Cache::forget($this->claveActivo($usuario->id));
        }

        return $borrador;
    }

    /**
     * Cancela y limpia el borrador activo del usuario.
     */
    public function cancelarActivo(User $usuario, ?string $draftId = null): void
    {
        $idObjetivo = $draftId ?: Cache::get($this->claveActivo($usuario->id));
        if (is_string($idObjetivo) && $idObjetivo !== '') {
            Cache::forget($this->claveBorrador($usuario->id, $idObjetivo));
        }

        Cache::forget($this->claveActivo($usuario->id));
    }

    /**
     * Registra un token temporal (5 min) para deshacer/desactivar de forma segura una creación reciente.
     */
    public function registrarUndo(User $usuario, string $tipo, int $entidadId, string $etiqueta): string
    {
        $undoId = (string) Str::uuid();

        Cache::put($this->claveUndo($usuario->id, $undoId), [
            'id' => $undoId,
            'user_id' => $usuario->id,
            'tipo' => $tipo,
            'entidad_id' => $entidadId,
            'etiqueta' => $etiqueta,
            'created_at' => now()->toIso8601String(),
        ], self::UNDO_TTL_SECONDS);

        return $undoId;
    }

    /**
     * Consume un token de deshacer temporal de forma atómica.
     *
     * @return array<string, mixed>|null
     */
    public function consumirUndo(User $usuario, string $undoId): ?array
    {
        $registro = Cache::pull($this->claveUndo($usuario->id, $undoId));
        if (! is_array($registro) || (int) ($registro['user_id'] ?? 0) !== (int) $usuario->id) {
            return null;
        }

        return $registro;
    }

    protected function claveBorrador(int $userId, string $draftId): string
    {
        return "ai_admin_draft:{$userId}:{$draftId}";
    }

    protected function claveActivo(int $userId): string
    {
        return "ai_admin_active_draft:{$userId}";
    }

    protected function claveUndo(int $userId, string $undoId): string
    {
        return "ai_admin_undo:{$userId}:{$undoId}";
    }
}
