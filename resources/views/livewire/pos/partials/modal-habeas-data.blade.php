<!-- Modal Registro Rápido de Comensal (Consentimiento Habeas Data vía WhatsApp del Cliente) -->
@if($mostrarModalHabeasData)
    <div x-data @keydown.escape.window="$wire.set('mostrarModalHabeasData', false)" class="fixed inset-0 z-50 flex items-center justify-center bg-scrim/80 backdrop-blur-sm p-4 animate-fade-in">
        <div role="dialog" aria-modal="true" aria-labelledby="modal-habeas-title" class="w-full max-w-lg rounded-3xl bg-surface-container-lowest p-6 shadow-2xl border border-surface-container-highest max-h-[90vh] overflow-y-auto">
            <div class="flex items-center justify-between border-b border-surface-container-high pb-3">
                <div class="flex items-center gap-2">
                    <div class="w-8 h-8 rounded-lg bg-primary-fixed text-primary flex items-center justify-center">
                        <span class="material-symbols-outlined text-[20px]">person_add</span>
                    </div>
                    <div>
                        <h3 id="modal-habeas-title" class="text-base font-extrabold text-on-surface">Datos de Contacto del Comensal</h3>
                        <p class="text-[11px] text-on-surface-variant">Registro rápido · Habeas Data (Ley 1581 de 2012) aceptado por el cliente</p>
                    </div>
                </div>
                <button wire:click="$set('mostrarModalHabeasData', false)" aria-label="Cerrar modal" class="min-h-[44px] min-w-[44px] flex items-center justify-center rounded-full text-on-surface-variant hover:text-on-surface cursor-pointer">
                    <span class="material-symbols-outlined text-[20px]">close</span>
                </button>
            </div>

            <div class="mt-4 space-y-4">
                <!-- Estado de Consentimiento del Cliente (solo lectura: el staff nunca acepta en nombre del cliente) -->
                @if($habeasAcepta)
                    <div class="rounded-2xl bg-emerald-500/10 border border-emerald-500/30 p-3.5 text-[11px] text-emerald-300 space-y-1">
                        <p class="font-bold flex items-center gap-1.5">
                            <span class="material-symbols-outlined text-[16px]">verified_user</span>
                            Autorización Habeas Data confirmada por el cliente
                        </p>
                        <p class="leading-relaxed opacity-90">
                            Este comensal ya aceptó directamente el tratamiento de sus datos personales.
                        </p>
                    </div>
                @else
                    <div class="rounded-2xl bg-surface-container-low border border-surface-container-high p-3.5 text-[11px] text-on-surface-variant space-y-1.5">
                        <p class="font-bold text-on-surface flex items-center gap-1.5">
                            <span class="material-symbols-outlined text-[16px] text-primary">chat</span>
                            Solicitud automática por WhatsApp (Ley 1581 de 2012)
                        </p>
                        <p class="leading-relaxed">
                            Puedes registrar al cliente sin marcar ninguna casilla legal. Al ingresar su número de WhatsApp, el sistema le enviará automáticamente una notificación para que <strong>el propio cliente</strong> revise y acepte el tratamiento de sus datos desde su celular.
                        </p>
                    </div>
                @endif

                <!-- Campos de Contacto -->
                <div class="space-y-3">
                    <div>
                        <label class="text-xs font-bold text-on-surface-variant block mb-1">Nombre Completo del Comensal *:</label>
                        <input
                            type="text"
                            wire:model="habeasNombre"
                            placeholder="Ej: Valentina Gómez"
                            class="w-full rounded-xl border border-surface-container-high bg-surface-container-low px-3.5 py-2 text-xs font-medium text-on-surface focus:border-primary focus:ring-0"
                        />
                        @error('habeasNombre') <span class="text-error text-[11px]">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <label class="text-xs font-bold text-on-surface-variant block mb-1">Teléfono Móvil (WhatsApp para enviar solicitud):</label>
                        <input
                            type="tel"
                            wire:model="habeasTelefono"
                            placeholder="Ej: 3001234567"
                            class="w-full rounded-xl border border-surface-container-high bg-surface-container-low px-3.5 py-2 text-xs font-medium text-on-surface focus:border-primary focus:ring-0"
                        />
                        @error('habeasTelefono') <span class="text-error text-[11px]">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <label class="text-xs font-bold text-on-surface-variant block mb-1">Correo Electrónico (Facturación / Opcional):</label>
                        <input
                            type="email"
                            wire:model="habeasEmail"
                            placeholder="comensal@ejemplo.com"
                            class="w-full rounded-xl border border-surface-container-high bg-surface-container-low px-3.5 py-2 text-xs font-medium text-on-surface focus:border-primary focus:ring-0"
                        />
                        @error('habeasEmail') <span class="text-error text-[11px]">{{ $message }}</span> @enderror
                    </div>

                    <div>
                        <label class="text-xs font-bold text-on-surface-variant block mb-1">Dirección para Domicilios (Opcional):</label>
                        <input
                            type="text"
                            wire:model="habeasDireccion"
                            placeholder="Calle 123 #45-67, Apto 101"
                            class="w-full rounded-xl border border-surface-container-high bg-surface-container-low px-3.5 py-2 text-xs font-medium text-on-surface focus:border-primary focus:ring-0"
                        />
                        @error('habeasDireccion') <span class="text-error text-[11px]">{{ $message }}</span> @enderror
                    </div>
                </div>

                <!-- Botones de Acción -->
                <div class="pt-3 grid grid-cols-2 gap-2 border-t border-surface-container-high">
                    <button
                        type="button"
                        wire:click="$set('mostrarModalHabeasData', false)"
                        class="rounded-xl border border-surface-container-high bg-surface-container py-2.5 text-xs font-bold text-on-surface hover:bg-surface-container-high cursor-pointer"
                    >
                        Cancelar
                    </button>
                    <button
                        type="button"
                        wire:click="guardarHabeasData"
                        class="rounded-xl bg-primary py-2.5 text-xs font-black text-on-primary shadow-md hover:bg-primary-container cursor-pointer flex items-center justify-center gap-1.5"
                    >
                        <span class="material-symbols-outlined text-[16px]">{{ ! $habeasAcepta ? 'send' : 'save' }}</span>
                        <span>{{ ! $habeasAcepta ? 'Guardar y Solicitar Permiso' : 'Guardar Cambios' }}</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
@endif
