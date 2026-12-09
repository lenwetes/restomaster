<?php

namespace App\Jobs;

use App\Models\TrabajoImpresion;
use App\Services\ImpresionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ImprimirTrabajoJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 5;

    public function __construct(public int $trabajoId, public ?string $tipo = null) {}

    public function handle(ImpresionService $impresionService): void
    {
        $trabajo = TrabajoImpresion::with('impresora')->find($this->trabajoId);
        if (! $trabajo) {
            return;
        }

        $exito = $impresionService->procesarTrabajo($trabajo);

        if (! $exito && $this->attempts() < $this->tries) {
            $this->release($this->backoff);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $trabajo = TrabajoImpresion::find($this->trabajoId);
        if ($trabajo) {
            $trabajo->update([
                'estado' => 'error',
                'error_mensaje' => 'Superado el número máximo de reintentos en cola: '.($exception?->getMessage() ?? 'Error desconocido'),
            ]);
        }
    }
}
