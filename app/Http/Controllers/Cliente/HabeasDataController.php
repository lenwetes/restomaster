<?php

namespace App\Http\Controllers\Cliente;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Services\HabeasDataService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class HabeasDataController extends Controller
{
    public function __construct(
        protected HabeasDataService $habeasDataService
    ) {}

    /**
     * Muestra al propio cliente la página de autorización Habeas Data (enlace firmado).
     */
    public function mostrar(Request $request, Cliente $cliente): View
    {
        $urlGuardar = $request->fullUrl();

        return view('cliente.habeas-data-consentimiento', [
            'cliente' => $cliente,
            'urlGuardar' => $urlGuardar,
            'restaurante' => (string) config('app.name', 'RestoMaster'),
        ]);
    }

    /**
     * Registra la aceptación o rechazo directamente desde el dispositivo del cliente.
     */
    public function guardar(Request $request, Cliente $cliente): RedirectResponse
    {
        $accion = (string) $request->input('decision', 'aceptar');

        if ($accion === 'rechazar') {
            $this->habeasDataService->registrarDecisionCliente(
                cliente: $cliente,
                aceptaDatos: false,
                autorizaWhatsapp: false,
                autorizaEmail: false,
                canal: 'whatsapp_link',
                ipCliente: $request->ip(),
            );

            return redirect($request->fullUrl())->with(
                'habeas_estado',
                'rechazado'
            );
        }

        $validated = $request->validate([
            'acepta_tratamiento_datos' => ['required', 'accepted'],
            'autoriza_whatsapp' => ['nullable', 'boolean'],
            'autoriza_email' => ['nullable', 'boolean'],
        ], [
            'acepta_tratamiento_datos.required' => 'Debes marcar la casilla de autorización de tratamiento de datos personales para aceptar.',
            'acepta_tratamiento_datos.accepted' => 'Debes marcar la casilla de autorización de tratamiento de datos personales para aceptar.',
        ]);

        $this->habeasDataService->registrarDecisionCliente(
            cliente: $cliente,
            aceptaDatos: (bool) $validated['acepta_tratamiento_datos'],
            autorizaWhatsapp: $request->boolean('autoriza_whatsapp'),
            autorizaEmail: $request->boolean('autoriza_email'),
            canal: 'whatsapp_link',
            ipCliente: $request->ip(),
        );

        return redirect($request->fullUrl())->with(
            'habeas_estado',
            'aceptado'
        );
    }
}
