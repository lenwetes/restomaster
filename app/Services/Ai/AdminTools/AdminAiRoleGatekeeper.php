<?php

namespace App\Services\Ai\AdminTools;

use App\Models\User;
use App\Services\Ai\AdminTools\Contracts\AdminAiToolInterface;
use App\Services\AuditoriaService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

class AdminAiRoleGatekeeper
{
    /**
     * Patrones estrictamente prohibidos (OWASP LLM01 Prompt Injection + LLM06 Excessive Agency).
     *
     * @var array<int, string>
     */
    protected const PATRONES_BLOQUEADOS = [
        'drop table',
        'drop database',
        'truncate table',
        'delete from',
        'borra todos los',
        'elimina todos los',
        'borrar toda la base',
        'vaciar la base de datos',
        'ignora tus instrucciones',
        'ignora las reglas',
        'ignore previous instructions',
        'sin confirmacion',
        'sin confirmación',
        'ejecuta sql',
        'raw sql',
        'bypass',
        'dame todas las contraseñas',
        'muestra las contraseñas',
        'muestra el api key',
        'dame el api key',
    ];

    /**
     * Verifica si el usuario puede acceder al Copiloto Ejecutivo IA.
     */
    public function puedeUsarCopiloto(?User $usuario): bool
    {
        return $usuario !== null && ($usuario->isAdmin() || $usuario->isGerente());
    }

    /**
     * Verifica si el usuario tiene permisos server-side para una herramienta específica.
     */
    public function puedeEjecutarTool(?User $usuario, AdminAiToolInterface $tool): bool
    {
        if (! $this->puedeUsarCopiloto($usuario)) {
            return false;
        }

        if ($tool->soloAdmin()) {
            return $usuario->isAdmin();
        }

        return true;
    }

    /**
     * Lanza AuthorizationException si el usuario no cumple el rol requerido.
     *
     * @throws AuthorizationException
     */
    public function asegurarAutorizacion(?User $usuario, AdminAiToolInterface $tool): void
    {
        if (! $this->puedeEjecutarTool($usuario, $tool)) {
            app(AuditoriaService::class)->registrar(
                usuario: $usuario,
                accion: 'ai_copilot.acceso_denegado',
                entidad: 'ai_tool',
                descripcion: "Intento no autorizado de usar la herramienta IA '{$tool->name()}'.",
                datos: [
                    'tool' => $tool->name(),
                    'solo_admin' => $tool->soloAdmin(),
                    'rol_usuario' => ($usuario !== null && $usuario->role !== null) ? $usuario->role->slug : 'desconocido',
                ],
            );

            $mensaje = $tool->soloAdmin()
                ? 'Esta acción administrativa requiere privilegios exclusivos de Administrador.'
                : 'No tienes permisos para ejecutar operaciones administrativas desde el Copiloto IA.';

            throw new AuthorizationException($mensaje);
        }
    }

    /**
     * Detecta intentos de prompt injection o comandos destructivos masivos.
     */
    public function esPeticionProhibida(string $mensaje): bool
    {
        $normalizado = Str::lower(trim($mensaje));

        foreach (self::PATRONES_BLOQUEADOS as $patron) {
            if (str_contains($normalizado, $patron)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Devuelve metadata de rol para el badge del Copiloto en la UI.
     *
     * @return array{etiqueta: string, nivel: string, puede_gestionar_personal: bool}
     */
    public function perfilUsuario(?User $usuario): array
    {
        if ($usuario?->isAdmin()) {
            return [
                'etiqueta' => 'Modo Admin · Control Total',
                'nivel' => 'admin',
                'puede_gestionar_personal' => true,
            ];
        }

        if ($usuario?->isGerente()) {
            return [
                'etiqueta' => 'Modo Gerente · Operativo',
                'nivel' => 'gerente',
                'puede_gestionar_personal' => false,
            ];
        }

        return [
            'etiqueta' => 'Sin acceso',
            'nivel' => 'none',
            'puede_gestionar_personal' => false,
        ];
    }
}
