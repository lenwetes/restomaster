<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pedidos')) {
            Schema::table('pedidos', function (Blueprint $table) {
                $table->index(['sucursal_id', 'estado', 'pagado_en'], 'idx_pedidos_sucursal_estado_pagado');
                $table->index(['sucursal_id', 'estado', 'updated_at'], 'idx_pedidos_sucursal_estado_updated');
            });
        }

        if (Schema::hasTable('items_pedido')) {
            Schema::table('items_pedido', function (Blueprint $table) {
                $table->index(['pedido_id', 'estado_cocina'], 'idx_items_pedido_estado_cocina');
            });
        }

        if (Schema::hasTable('movimientos_inventario')) {
            Schema::table('movimientos_inventario', function (Blueprint $table) {
                $table->index(['tipo', 'created_at'], 'idx_mov_inv_tipo_created');
            });
        }

        if (Schema::hasTable('notificaciones_usuario')) {
            Schema::table('notificaciones_usuario', function (Blueprint $table) {
                $table->index(['user_id', 'leida', 'id'], 'idx_notif_user_leida_id');
                $table->index(['tipo', 'leida'], 'idx_notif_tipo_leida');
            });
        }

        if (Schema::hasTable('turnos_caja')) {
            Schema::table('turnos_caja', function (Blueprint $table) {
                $table->index(['estado', 'apertura_en'], 'idx_turnos_estado_apertura');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('pedidos')) {
            Schema::table('pedidos', function (Blueprint $table) {
                $table->dropIndex('idx_pedidos_sucursal_estado_pagado');
                $table->dropIndex('idx_pedidos_sucursal_estado_updated');
            });
        }

        if (Schema::hasTable('items_pedido')) {
            Schema::table('items_pedido', function (Blueprint $table) {
                $table->dropIndex('idx_items_pedido_estado_cocina');
            });
        }

        if (Schema::hasTable('movimientos_inventario')) {
            Schema::table('movimientos_inventario', function (Blueprint $table) {
                $table->dropIndex('idx_mov_inv_tipo_created');
            });
        }

        if (Schema::hasTable('notificaciones_usuario')) {
            Schema::table('notificaciones_usuario', function (Blueprint $table) {
                $table->dropIndex('idx_notif_user_leida_id');
                $table->dropIndex('idx_notif_tipo_leida');
            });
        }

        if (Schema::hasTable('turnos_caja')) {
            Schema::table('turnos_caja', function (Blueprint $table) {
                $table->dropIndex('idx_turnos_estado_apertura');
            });
        }
    }
};
