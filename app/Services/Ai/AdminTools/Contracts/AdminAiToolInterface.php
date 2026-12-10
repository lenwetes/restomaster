<?php

namespace App\Services\Ai\AdminTools\Contracts;

use App\Models\User;

interface AdminAiToolInterface
{
    /**
     * Identificador único de la herramienta (snake_case) para Function Calling y routing.
     */
    public function name(): string;

    /**
     * Nombre amigable mostrado en la tarjeta de vista previa.
     */
    public function etiqueta(): string;

    /**
     * Ícono de Material Symbols.
     */
    public function icono(): string;

    /**
     * Descripción breve de la herramienta.
     */
    public function descripcion(): string;

    /**
     * Si es true, solo usuarios con rol 'admin' pueden usar o ejecutar esta herramienta.
     * Si es false, está permitida para 'admin' y 'gerente'.
     */
    public function soloAdmin(): bool;

    /**
     * Declaración compatible con Gemini Function Calling.
     *
     * @return array{name: string, description: string, parameters: array<string, mixed>}
     */
    public function declaracionGemini(): array;

    /**
     * Definición de campos para recolección guiada y edición inline en la tarjeta de confirmación.
     *
     * @return array<int, array{
     *     key: string,
     *     label: string,
     *     type: string,
     *     required: bool,
     *     pregunta?: string,
     *     placeholder?: string,
     *     options?: array<int|string, string>
     * }>
     */
    public function camposDefinicion(array $datosActuales = []): array;

    /**
     * Evalúa si un mensaje en español inicia una intención operativa para esta herramienta.
     */
    public function coincideIntencion(string $mensajeNormalizado): bool;

    /**
     * Extrae campos estructurados desde lenguaje natural y los combina con los datos ya recolectados.
     *
     * @param  array<string, mixed>  $datosActuales
     * @return array<string, mixed>
     */
    public function intentarExtraerDeTexto(string $mensaje, array $datosActuales = []): array;

    /**
     * Valida y normaliza el borrador. Devuelve campos faltantes, errores y resumen legible.
     *
     * @param  array<string, mixed>  $datos
     * @return array{
     *     datos: array<string, mixed>,
     *     faltantes: array<int, array<string, mixed>>,
     *     errores: array<int, string>,
     *     resumen: array<int, array{etiqueta: string, valor: string}>,
     *     alertas?: array<int, string>
     * }
     */
    public function validarYNormalizar(array $datos, User $usuario): array;

    /**
     * Ejecuta la operación usando los servicios de dominio reales tras confirmación humana.
     *
     * @param  array<string, mixed>  $datos
     * @return array{
     *     mensaje: string,
     *     entidad: string,
     *     entidad_id: int,
     *     accion_rapida?: array{etiqueta: string, url: string, icono: string},
     *     credenciales?: array{email: string, password_temporal: string, rol: string},
     *     reversible?: array{tipo: string, entidad_id: int, etiqueta: string}
     * }
     */
    public function ejecutar(array $datos, User $usuario): array;
}
