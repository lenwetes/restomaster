<?php

namespace App\Services\Ai\AdminTools;

use App\Models\Role;
use App\Models\User;
use App\Services\Ai\AdminTools\Contracts\AdminAiToolInterface;
use App\Services\AuditoriaService;
use App\Services\TrabajadorService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use InvalidArgumentException;

class PersonalTool implements AdminAiToolInterface
{
    public function __construct(
        protected TrabajadorService $trabajadorService
    ) {}

    public function name(): string
    {
        return 'gestionar_personal';
    }

    public function etiqueta(): string
    {
        return 'Gestión de Personal y Usuarios (Solo Admin)';
    }

    public function icono(): string
    {
        return 'badge';
    }

    public function descripcion(): string
    {
        return 'Exclusivo Administrador: crea un nuevo usuario/trabajador con rol asignado y contraseña temporal segura, o desactiva una cuenta existente.';
    }

    public function soloAdmin(): bool
    {
        return true;
    }

    public function declaracionGemini(): array
    {
        return [
            'name' => $this->name(),
            'description' => $this->descripcion().' Siempre requiere confirmación explícita del Administrador.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'operacion' => [
                        'type' => 'string',
                        'description' => 'crear_usuario o desactivar_usuario',
                    ],
                    'nombre' => ['type' => 'string', 'description' => 'Nombre completo del trabajador'],
                    'email' => ['type' => 'string', 'description' => 'Correo electrónico único para iniciar sesión'],
                    'rol' => ['type' => 'string', 'description' => 'Slug del rol: mesero, cajero, cocina, bar, domiciliario, gerente, admin'],
                    'telefono' => ['type' => 'string', 'description' => 'Teléfono de contacto (opcional)'],
                ],
                'required' => ['operacion'],
            ],
        ];
    }

    public function camposDefinicion(array $datosActuales = []): array
    {
        $operacion = (string) ($datosActuales['operacion'] ?? 'crear_usuario');

        if ($operacion === 'desactivar_usuario') {
            return [
                [
                    'key' => 'email',
                    'label' => 'Email o nombre del usuario',
                    'type' => 'text',
                    'required' => true,
                    'pregunta' => '¿Cuál es el **correo electrónico** (o nombre) del trabajador que deseas desactivar?',
                ],
            ];
        }

        $roles = Role::orderBy('nombre')->pluck('nombre', 'slug')->all();
        if (empty($roles)) {
            $roles = [
                'mesero' => 'Mesero',
                'cajero' => 'Cajero',
                'cocina' => 'Cocina',
                'bar' => 'Bar',
                'domiciliario' => 'Domiciliario',
                'gerente' => 'Gerente',
            ];
        }

        return [
            [
                'key' => 'nombre',
                'label' => 'Nombre completo',
                'type' => 'text',
                'required' => true,
                'pregunta' => '¿Cuál es el **nombre completo** del nuevo trabajador?',
                'placeholder' => 'Ej. Laura Martínez',
            ],
            [
                'key' => 'email',
                'label' => 'Correo electrónico (acceso)',
                'type' => 'email',
                'required' => true,
                'pregunta' => '¿Qué **correo electrónico** usará para iniciar sesión?',
                'placeholder' => 'laura@restomaster.com',
            ],
            [
                'key' => 'rol',
                'label' => 'Rol en el sistema',
                'type' => 'select',
                'required' => true,
                'options' => $roles,
                'pregunta' => '¿Qué **rol** tendrá? (*mesero*, *cajero*, *cocina*, *bar*, *domiciliario* o *gerente*)',
            ],
            [
                'key' => 'telefono',
                'label' => 'Teléfono (opcional)',
                'type' => 'text',
                'required' => false,
                'placeholder' => '3001234567',
            ],
        ];
    }

    public function coincideIntencion(string $mensajeNormalizado): bool
    {
        $patrones = [
            '/(?:agregar|agrega|añadir|añade|anadir|anade|crear|crea|nuevo|nueva|registrar|registra).{0,30}(?:usuario|trabajador|empleado|colaborador|mesero|mesera|cajero|cajera|cocinero|chef|bartender|domiciliario|gerente)/iu',
            '/(?:desactivar|desactiva|suspender|suspende|bloquear|bloquea).{0,25}(?:usuario|trabajador|empleado|mesero|cajero)/iu',
        ];

        foreach ($patrones as $patron) {
            if (preg_match($patron, $mensajeNormalizado) === 1) {
                return true;
            }
        }

        return false;
    }

    public function intentarExtraerDeTexto(string $mensaje, array $datosActuales = []): array
    {
        $datos = $datosActuales;
        $norm = Str::lower(trim($mensaje));

        if (empty($datos['operacion'])) {
            $datos['operacion'] = preg_match('/(?:desactivar|suspender|bloquear)/iu', $norm)
                ? 'desactivar_usuario'
                : 'crear_usuario';
        }

        // Email
        if (preg_match('/([a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,})/', $mensaje, $m)) {
            $datos['email'] = Str::lower(trim($m[1]));
        }

        // Rol
        $mapaRoles = [
            'mesero' => '/\b(meser[oa]|camarer[oa])\b/iu',
            'cajero' => '/\b(cajer[oa])\b/iu',
            'cocina' => '/\b(cocin[ae]r[oa]?|chef)\b/iu',
            'bar' => '/\b(bar|bartender|barman)\b/iu',
            'domiciliario' => '/\b(domiciliari[oa]|repartidor|motorizado)\b/iu',
            'gerente' => '/\b(gerente)\b/iu',
            'admin' => '/\b(administrador|admin)\b/iu',
        ];
        foreach ($mapaRoles as $slug => $regex) {
            if (preg_match($regex, $norm)) {
                // Evitar capturar "admin" si el usuario dijo "como usuario admin quiero crear un mesero"
                if ($slug === 'admin' && preg_match('/como\s+(?:usuario\s+)?admin/iu', $norm)) {
                    continue;
                }
                $datos['rol'] = $slug;
                break;
            }
        }

        // Teléfono
        if (preg_match('/(?:tel[eé]fono|cel(?:ular)?)\s*(?::|es)?\s*(\+?[0-9\s\-]{7,15})/iu', $mensaje, $m)) {
            $datos['telefono'] = trim($m[1]);
        }

        // Nombre explícito
        if (empty($datos['nombre'])) {
            if (preg_match('/(?:llamad[oa]|nombre(?:\s+es)?|:)\s*["\']?([A-Za-zÁÉÍÓÚÑáéíóúñ\s]{3,60})["\']?(?=\s+(?:con|correo|email|rol|como|,|\.|$))/iu', $mensaje, $m)) {
                $datos['nombre'] = trim($m[1]);
            }
        }

        if (! empty($datosActuales)) {
            $limpio = trim($mensaje);
            foreach ($this->camposDefinicion($datos) as $campo) {
                $k = $campo['key'];
                if (! $campo['required'] || ! empty($datos[$k])) {
                    continue;
                }
                if ($k === 'email' && filter_var($limpio, FILTER_VALIDATE_EMAIL)) {
                    $datos['email'] = Str::lower($limpio);
                } elseif ($k === 'rol') {
                    foreach (array_keys($mapaRoles) as $slug) {
                        if (str_contains($norm, $slug)) {
                            $datos['rol'] = $slug;
                            break;
                        }
                    }
                } elseif ($k === 'nombre' && ! str_contains($limpio, '@') && mb_strlen($limpio) <= 80) {
                    $datos['nombre'] = $limpio;
                }
                break;
            }
        }

        return $datos;
    }

    public function validarYNormalizar(array $datos, User $usuario): array
    {
        $operacion = (string) ($datos['operacion'] ?? 'crear_usuario');
        $datos['operacion'] = $operacion;

        $faltantes = [];
        $errores = [];
        $alertas = [];

        foreach ($this->camposDefinicion($datos) as $campo) {
            $k = $campo['key'];
            $val = $datos[$k] ?? null;
            if ($campo['required'] && ($val === null || $val === '')) {
                $faltantes[] = $campo;
            }
        }

        if ($operacion === 'crear_usuario') {
            if (! empty($datos['email'])) {
                if (! filter_var($datos['email'], FILTER_VALIDATE_EMAIL)) {
                    $errores[] = "El correo '{$datos['email']}' no tiene un formato válido.";
                } elseif (User::where('email', Str::lower(trim((string) $datos['email'])))->exists()) {
                    $errores[] = "Ya existe un usuario registrado con el correo '{$datos['email']}'.";
                }
            }

            if (! empty($datos['rol'])) {
                $rolModelo = Role::where('slug', Str::lower(trim((string) $datos['rol'])))->first();
                if (! $rolModelo) {
                    $errores[] = "El rol '{$datos['rol']}' no existe en el sistema.";
                } else {
                    $datos['role_id'] = $rolModelo->id;
                    $datos['rol_nombre'] = $rolModelo->nombre;
                }
            }

            $alertas[] = 'Se generará automáticamente una contraseña temporal segura (12 caracteres) que se mostrará una sola vez al confirmar.';
        } else {
            if (! empty($datos['email'])) {
                $objetivo = $this->buscarUsuario((string) $datos['email']);
                if (! $objetivo) {
                    $errores[] = "No encontré ningún trabajador que coincida con '{$datos['email']}'.";
                } elseif ($objetivo->isAdmin()) {
                    $errores[] = 'Por seguridad, no se permite desactivar una cuenta de Administrador desde el Copiloto.';
                } else {
                    $datos['target_user_id'] = $objetivo->id;
                    $datos['nombre'] = $objetivo->name;
                    $datos['email'] = $objetivo->email;
                }
            }
        }

        $resumen = $operacion === 'desactivar_usuario'
            ? [
                ['etiqueta' => 'Operación', 'valor' => 'Desactivar Cuenta de Personal'],
                ['etiqueta' => 'Trabajador', 'valor' => (string) ($datos['nombre'] ?? '—')],
                ['etiqueta' => 'Correo', 'valor' => (string) ($datos['email'] ?? '—')],
            ]
            : [
                ['etiqueta' => 'Operación', 'valor' => 'Crear Nuevo Usuario / Personal'],
                ['etiqueta' => 'Nombre', 'valor' => (string) ($datos['nombre'] ?? '—')],
                ['etiqueta' => 'Correo de acceso', 'valor' => (string) ($datos['email'] ?? '—')],
                ['etiqueta' => 'Rol asignado', 'valor' => (string) ($datos['rol_nombre'] ?? ucfirst((string) ($datos['rol'] ?? '—')))],
                ['etiqueta' => 'Contraseña', 'valor' => 'Generación automática segura (12 caracteres)'],
            ];

        return [
            'datos' => $datos,
            'faltantes' => $faltantes,
            'errores' => $errores,
            'resumen' => $resumen,
            'alertas' => $alertas,
        ];
    }

    public function ejecutar(array $datos, User $usuario): array
    {
        // Doble barrera server-side: jamás ejecutar PersonalTool si no es admin
        if (! $usuario->isAdmin()) {
            throw new AuthorizationException('Solo un Administrador puede gestionar usuarios y roles.');
        }

        $operacion = (string) ($datos['operacion'] ?? 'crear_usuario');

        if ($operacion === 'desactivar_usuario') {
            $objetivo = $this->buscarUsuario((string) ($datos['email'] ?? ''), (int) ($datos['target_user_id'] ?? 0));
            if (! $objetivo) {
                throw new InvalidArgumentException('No se encontró el usuario indicado.');
            }

            $this->trabajadorService->desactivar($objetivo);

            app(AuditoriaService::class)->registrar(
                usuario: $usuario,
                accion: 'ai_copilot.usuario_desactivado',
                entidad: 'usuario',
                entidadId: $objetivo->id,
                descripcion: "Usuario '{$objetivo->name}' ({$objetivo->email}) desactivado desde Copiloto IA Admin.",
            );

            return [
                'mensaje' => "✅ Cuenta de **{$objetivo->name}** (`{$objetivo->email}`) desactivada exitosamente. Su historial de ventas permanece intacto.",
                'entidad' => 'usuario',
                'entidad_id' => $objetivo->id,
                'accion_rapida' => [
                    'etiqueta' => 'Ver Equipo de Trabajo',
                    'url' => '/trabajadores',
                    'icono' => 'badge',
                ],
            ];
        }

        $rolModelo = Role::where('slug', Str::lower(trim((string) ($datos['rol'] ?? ''))))->first();
        if (! $rolModelo) {
            throw new InvalidArgumentException('El rol especificado no existe.');
        }

        $passwordTemporal = Str::password(12, true, true, true, false);

        $nuevoUsuario = $this->trabajadorService->crear([
            'name' => trim((string) $datos['nombre']),
            'email' => Str::lower(trim((string) $datos['email'])),
            'telefono' => ! empty($datos['telefono']) ? trim((string) $datos['telefono']) : null,
            'role_id' => $rolModelo->id,
            'sucursal_id' => $usuario->sucursal_id,
            'password' => $passwordTemporal,
            'activo' => true,
        ]);

        app(AuditoriaService::class)->registrar(
            usuario: $usuario,
            accion: 'ai_copilot.usuario_creado',
            entidad: 'usuario',
            entidadId: $nuevoUsuario->id,
            descripcion: "Usuario '{$nuevoUsuario->name}' ({$nuevoUsuario->email}) con rol '{$rolModelo->slug}' creado desde Copiloto IA Admin.",
            datos: ['role_slug' => $rolModelo->slug, 'sucursal_id' => $nuevoUsuario->sucursal_id],
        );

        return [
            'mensaje' => "✅ Usuario **{$nuevoUsuario->name}** creado exitosamente con rol **{$rolModelo->nombre}**. Entrega estas credenciales temporales (se muestran solo una vez):",
            'entidad' => 'usuario',
            'entidad_id' => $nuevoUsuario->id,
            'credenciales' => [
                'email' => $nuevoUsuario->email,
                'password_temporal' => $passwordTemporal,
                'rol' => $rolModelo->nombre,
            ],
            'accion_rapida' => [
                'etiqueta' => 'Abrir Gestión de Personal',
                'url' => '/trabajadores',
                'icono' => 'badge',
            ],
            'reversible' => [
                'tipo' => 'usuario',
                'entidad_id' => $nuevoUsuario->id,
                'etiqueta' => "Desactivar usuario '{$nuevoUsuario->name}'",
            ],
        ];
    }

    protected function buscarUsuario(string $termino, int $id = 0): ?User
    {
        if ($id > 0) {
            return User::find($id);
        }

        $limpio = Str::lower(trim($termino));
        if ($limpio === '') {
            return null;
        }

        return User::whereRaw('LOWER(email) = ?', [$limpio])->first()
            ?? User::whereRaw('LOWER(name) LIKE ?', ['%'.$limpio.'%'])->first();
    }
}
