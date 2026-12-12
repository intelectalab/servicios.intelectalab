<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Colores propios de los documentos (PDF y Excel), elegidos en Configuración → Marca de la empresa.
 *
 * `doc_primary_color` nulo = los documentos usan los colores de la apariencia (lo de siempre).
 * `doc_secondary_color` solo tiene sentido con un principal propio. Mismo formato que los otros
 * colores (#RRGGBB en mayúsculas). Solo añade columnas nulas: nada cambia para las empresas.
 * Se ejecuta con el usuario dueño (erp_user).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE company_branding
                ADD COLUMN IF NOT EXISTS doc_primary_color character(7),
                ADD COLUMN IF NOT EXISTS doc_secondary_color character(7);

            ALTER TABLE company_branding DROP CONSTRAINT IF EXISTS company_branding_doc_primary;
            ALTER TABLE company_branding ADD CONSTRAINT company_branding_doc_primary
                CHECK (doc_primary_color IS NULL OR doc_primary_color ~ '^#[0-9A-F]{6}$');

            ALTER TABLE company_branding DROP CONSTRAINT IF EXISTS company_branding_doc_secondary;
            ALTER TABLE company_branding ADD CONSTRAINT company_branding_doc_secondary
                CHECK (doc_secondary_color IS NULL OR (doc_primary_color IS NOT NULL AND doc_secondary_color ~ '^#[0-9A-F]{6}$'));
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE company_branding
                DROP CONSTRAINT IF EXISTS company_branding_doc_secondary,
                DROP CONSTRAINT IF EXISTS company_branding_doc_primary,
                DROP COLUMN IF EXISTS doc_secondary_color,
                DROP COLUMN IF EXISTS doc_primary_color;
        SQL);
    }
};
