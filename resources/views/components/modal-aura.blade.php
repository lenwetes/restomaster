@props([
    'id' => 'modal-aura',
    'title' => '',
    'subtitle' => null,
    'maxWidth' => 'max-w-lg',
    'closeAction' => null,
])

<div
    x-data
    @if($closeAction)
        @keydown.escape.window="{{ $closeAction }}"
    @endif
    class="fixed inset-0 z-50 flex items-center justify-center bg-scrim/80 backdrop-blur-sm p-4 animate-fade-in"
>
    <div
        role="dialog"
        aria-modal="true"
        aria-labelledby="{{ $id }}-title"
        class="w-full {{ $maxWidth }} rounded-3xl bg-surface-container-lowest p-6 shadow-2xl border border-surface-container-highest max-h-[92vh] flex flex-col overflow-hidden"
    >
        @if($title !== '' || $closeAction)
            <div class="flex items-center justify-between gap-3 border-b border-surface-container-high pb-3 shrink-0">
                <div class="min-w-0">
                    @if($title !== '')
                        <h3 id="{{ $id }}-title" class="text-base font-extrabold text-on-surface truncate">{{ $title }}</h3>
                    @endif
                    @if($subtitle)
                        <p class="text-[11px] text-on-surface-variant">{{ $subtitle }}</p>
                    @endif
                </div>
                @if($closeAction)
                    <button
                        type="button"
                        @click="{{ $closeAction }}"
                        aria-label="Cerrar modal"
                        class="min-h-[44px] min-w-[44px] flex items-center justify-center rounded-full text-on-surface-variant hover:text-on-surface hover:bg-surface-container transition-colors cursor-pointer shrink-0"
                    >
                        <span class="material-symbols-outlined text-[20px]" aria-hidden="true">close</span>
                    </button>
                @endif
            </div>
        @endif

        <div class="overflow-y-auto flex-1 mt-4">
            {{ $slot }}
        </div>
    </div>
</div>
