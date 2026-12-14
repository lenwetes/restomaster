<?php

namespace App\Http\Controllers;

use App\Jobs\DespacharMensajeCrmJob;
use App\Models\NotificacionUsuario;
use App\Models\User;
use App\Models\Zona;
use App\Services\ReservaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class ReservaPublicaController extends Controller
{
    public function create(Request $request): View
    {
        $fecha = $request->query('fecha', now()->toDateString());
        if ($fecha < now()->toDateString()) {
            $fecha = now()->toDateString();
        }

        $franjas = collect();
        $inicio = Carbon::createFromTime(12, 0);
        $fin = Carbon::createFromTime(21, 30);
        $personas = max(1, (int) $request->query('personas', 2));
        $service = app(ReservaService::class);

        $esHoy = ($fecha === now()->toDateString());
        $horaLimiteHoy = now()->addMinutes(15)->format('H:i');

        for ($t = $inicio->copy(); $t->lte($fin); $t->addMinutes(30)) {
            $horaStr = $t->format('H:i');
            $esPasado = $esHoy && ($horaStr <= $horaLimiteHoy);
            $disponible = ! $esPasado && $service->verificarDisponibilidad($fecha, $horaStr, $personas)->isNotEmpty();
            $franjas->push(['hora' => $horaStr, 'disponible' => $disponible]);
        }

        return view('reservas.crear', [
            'fecha' => $fecha,
            'personas' => $personas,
            'franjas' => $franjas,
            'zonas' => Zona::activas()->orderBy('orden')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        if ($request->filled('empresa')) {
            return back();
        }

        $validated = $request->validate([
            'nombre' => ['required', 'string', 'max:255'],
            'telefono' => ['required', 'string', 'max:30'],
            'fecha' => ['required', 'date', 'after_or_equal:'.now()->toDateString()],
            'hora' => ['required', 'date_format:H:i'],
            'personas' => ['required', 'integer', 'min:1'],
            'zona_preferida_id' => ['nullable', 'integer', 'exists:zonas,id'],
            'notas' => ['nullable', 'string', 'max:500'],
        ]);

        $notas = trim((string) ($validated['notas'] ?? ''));
        $notasFinales = $notas !== ''
            ? "Pre-reservación Web: {$notas}"
            : 'Pre-reservación recibida desde la página web del restaurante (pendiente de confirmación).';

        $reserva = app(ReservaService::class)->crear([
            'nombre_contacto' => $validated['nombre'],
            'telefono_contacto' => $validated['telefono'],
            'fecha' => $validated['fecha'],
            'hora_llegada' => $validated['hora'],
            'personas' => (int) $validated['personas'],
            'zona_preferida_id' => $validated['zona_preferida_id'] ?? null,
            'notas' => $notasFinales,
        ], 'publico');

        // Notificar inmediatamente a administradores y gerentes para confirmar o rechazar
        $admins = User::where('activo', true)
            ->whereHas('role', fn ($q) => $q->whereIn('slug', ['admin', 'gerente']))
            ->get(['id']);

        foreach ($admins as $adminUser) {
            NotificacionUsuario::create([
                'user_id' => $adminUser->id,
                'tipo' => 'reserva_pendiente',
                'titulo' => "Nueva pre-reservación web #{$reserva->id}",
                'cuerpo' => "{$validated['nombre']} solicita mesa para {$validated['personas']} personas el {$validated['fecha']} a las {$validated['hora']}. Ábrela en Reservas para confirmar o rechazar.",
                'datos' => [
                    'reserva_id' => $reserva->id,
                    'url' => '/reservas?estado=solicitadas_pendientes',
                ],
                'leida' => false,
                'created_at' => now(),
            ]);
        }

        // Enviar acuse de recibo automático por WhatsApp indicando que es una pre-reservación
        $telefono = trim((string) $validated['telefono']);
        $soloDigitos = preg_replace('/[^\d]/', '', $telefono);
        if (is_string($soloDigitos) && strlen($soloDigitos) >= 7) {
            $restaurante = (string) config('app.name', 'RestoMaster');
            $fechaFmt = Carbon::parse($validated['fecha'])->format('d/m/Y');
            $acuse = "⏳ *¡Pre-reservación #{$reserva->id} recibida en {$restaurante}!*\n\n"
                ."Hola {$validated['nombre']}, registramos tu solicitud para *{$validated['personas']} personas* el *{$fechaFmt}* a las *{$validated['hora']}*.\n\n"
                .'Nuestro equipo revisará la disponibilidad y recibirás un mensaje automático apenas sea confirmada.';

            dispatch(new DespacharMensajeCrmJob(
                canal: 'whatsapp',
                destinatario: $telefono,
                contenido: $acuse,
                reservaId: $reserva->id,
                sucursalId: $reserva->sucursal_id,
            ));
        }

        return back()->with('reservado', 'ok');
    }
}
