<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Usuario del portal que ingresa sin código de verificación.
 *
 * En el portal el código por correo es obligatorio. La empresa (no el cliente desde su
 * portal) puede eximir a un usuario concreto; queda auditado y a la vista en Seguridad.
 * Si la política de la empresa exige el código a todos, la exención no aplica.
 * Solo añade una columna en falso: nada cambia para nadie. Se ejecuta con erp_user.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE portal_users ADD COLUMN IF NOT EXISTS mfa_exempt boolean NOT NULL DEFAULT false;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE portal_users DROP COLUMN IF EXISTS mfa_exempt;');
    }
};
