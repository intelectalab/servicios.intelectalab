<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Consumo desde la app del técnico sin señal: la clave del cambio en la cola queda en el
 * movimiento. Si el envío llegó pero la respuesta se perdió y se reenvía días después (la
 * idempotencia por cabecera dura 24 horas), el material no se descuenta dos veces.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE inv_movements ADD COLUMN IF NOT EXISTS client_op_id uuid;
            CREATE UNIQUE INDEX IF NOT EXISTS ux_inv_movements_client_op ON inv_movements (tenant_id, client_op_id) WHERE client_op_id IS NOT NULL;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP INDEX IF EXISTS ux_inv_movements_client_op;
            ALTER TABLE inv_movements DROP COLUMN IF EXISTS client_op_id;
        SQL);
    }
};
