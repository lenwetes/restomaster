<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full dark">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ config('app.name', 'RestoMaster') }} — Sistema de Gestión Gastronómica & POS</title>

        <!-- Favicon -->
        <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">

        <!-- PWA Web App Manifest & Mobile Meta -->
        <link rel="manifest" href="/manifest.json">
        <meta name="theme-color" content="#e0442e">
        <meta name="mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
        <meta name="apple-mobile-web-app-title" content="RestoMaster">

        <!-- Stitch Design System Typography & Icons (Aura Gastro Expressive OS) -->
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:ital,wght@0,400;0,500;0,600;0,700;0,800;1,400&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
        <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200" rel="stylesheet" />

        <style>
            @layer base {
                html, body {
                    margin: 0;
                    padding: 0;
                }
                body {
                    overscroll-behavior: none;
                    padding-top: env(safe-area-inset-top);
                    padding-bottom: env(safe-area-inset-bottom);
                }
            }
            /* Barra de desplazamiento temática gastro-luxe accesible por defecto */
            * {
                scrollbar-width: thin;
                scrollbar-color: rgba(122, 90, 82, 0.45) transparent;
            }
            ::-webkit-scrollbar {
                width: 6px;
                height: 6px;
            }
            ::-webkit-scrollbar-track {
                background: transparent;
            }
            ::-webkit-scrollbar-thumb {
                background: rgba(122, 90, 82, 0.45);
                border-radius: 9999px;
            }
            ::-webkit-scrollbar-thumb:hover {
                background: rgba(224, 68, 46, 0.7);
            }
            .no-scrollbar {
                scrollbar-width: none;
            }
            .no-scrollbar::-webkit-scrollbar {
                display: none;
            }
            .material-symbols-outlined {
                font-variation-settings: 'FILL' 0, 'wght' 400, 'GRAD' 0, 'opsz' 24;
                vertical-align: middle;
            }
            .material-symbols-outlined.fill {
                font-variation-settings: 'FILL' 1, 'wght' 400, 'GRAD' 0, 'opsz' 24;
            }

            /* Estilos de Impresión Térmica Directa (@media print 80mm / 58mm) */
            @media print {
                @page {
                    size: 80mm auto;
                    margin: 0mm;
                }
                html, body {
                    background: #ffffff !important;
                    color: #000000 !important;
                    margin: 0 !important;
                    padding: 0 !important;
                    width: 80mm !important;
                    font-size: 11px !important;
                }
                nav, header, aside, .no-print, [role="navigation"], button, input, select, .lg\:pl-64 > header, #btnCatNavLeft, #btnCatNavRight {
                    display: none !important;
                }
                .min-h-screen, main, .lg\:pl-64 {
                    padding: 0 !important;
                    margin: 0 !important;
                    background: transparent !important;
                }
                .print-ticket-termico {
                    display: block !important;
                    visibility: visible !important;
                    position: absolute !important;
                    left: 0 !important;
                    top: 0 !important;
                    width: 78mm !important;
                    max-width: 80mm !important;
                    margin: 0 !important;
                    padding: 2mm !important;
                    font-family: 'Courier New', Courier, monospace !important;
                    font-size: 11px !important;
                    line-height: 1.25 !important;
                    background: #ffffff !important;
                    color: #000000 !important;
                    border: none !important;
                    box-shadow: none !important;
                }
                .print-ticket-termico * {
                    visibility: visible !important;
                    color: #000000 !important;
                    background: transparent !important;
                    border-color: #555555 !important;
                    text-shadow: none !important;
                    box-shadow: none !important;
                }
                .print-ticket-termico pre {
                    font-family: 'Courier New', Courier, monospace !important;
                    font-size: 11px !important;
                    white-space: pre-wrap !important;
                    color: #000000 !important;
                }
            }
        </style>

        <!-- Scripts & Styles -->
        @vite(['resources/css/app.css', 'resources/js/app.js'])

        <script>
            // Asegurar persistencia y estado del menú lateral antes del primer renderizado visual
            document.addEventListener('alpine:init', () => {
                if (window.Alpine && !window.Alpine.store('sidebar')) {
                    window.Alpine.store('sidebar', {
                        collapsed: localStorage.getItem('resto_sidebar_collapsed') === 'true',
                        toggle() {
                            this.collapsed = !this.collapsed;
                            localStorage.setItem('resto_sidebar_collapsed', this.collapsed);
                        }
                    });
                }
            });

            // Registro de Service Worker para PWA y soporte offline en tablets/POS
            if ('serviceWorker' in navigator && window.location.protocol.startsWith('http')) {
                window.addEventListener('load', () => {
                    navigator.serviceWorker.register('/sw.js').catch(() => {});
                });
            }
        </script>
    </head>
    <body class="h-full font-sans antialiased bg-background text-on-surface selection:bg-primary-container selection:text-on-primary">
        <div class="min-h-screen bg-background" x-data>
            <!-- Navigation (Aura Gastro Top Bar + Sidebar + Mobile Drawer) -->
            <livewire:layout.navigation />

            <!-- Main Application Content Area -->
            <div class="flex flex-col flex-1 min-h-screen bg-background pt-[calc(4rem+env(safe-area-inset-top))] lg:pl-64 transition-all duration-300 ease-in-out"
                 :class="$store.sidebar?.collapsed ? 'lg:!pl-20' : 'lg:pl-64'">
                <!-- Page Heading (Optional) -->
                @if (isset($header))
                    <header class="bg-surface-container-lowest border-b border-surface-container-highest px-4 py-4 sm:px-6 lg:px-8">
                        <div class="max-w-7xl mx-auto">
                            {{ $header }}
                        </div>
                    </header>
                @endif

                <!-- Page Content -->
                <main class="flex-1 p-4 sm:p-6 lg:p-8 bg-background">
                    <div class="max-w-[1680px] mx-auto">
                        {{ $slot }}
                    </div>
                </main>
            </div>
        </div>

        <!-- Toast global de notificaciones (eventos Livewire 'notificacion') -->
        <div id="app-toasts" aria-live="polite" aria-atomic="true" class="fixed bottom-4 right-4 z-[100] flex flex-col gap-2 items-end"></div>

        <!-- Alerta flotante de alta visibilidad: Cocina a Mesero (Tiempo Real) -->
        <x-alerta-cocina-mesero />

        @if(auth()->check() && (auth()->user()->isAdmin() || auth()->user()->isGerente()))
            <!-- Copiloto Ejecutivo IA (Asistente Interno Administrativo) -->
            <livewire:admin.copilot-drawer />
        @endif

        <!-- Resiliencia Offline: IndexedDB y Sincronización Automática -->
        <script src="/js/pos-offline.js" defer data-navigate-once></script>

        @stack('scripts')
    </body>
</html>
