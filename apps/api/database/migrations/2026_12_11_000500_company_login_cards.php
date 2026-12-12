<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tarjetas informativas del panel de la página de ingreso (Configuración → Página de ingreso).
 *
 * Hasta 3 tarjetas: [{"icon": "layers", "title": "Fases", "text": "Seguimiento por fases…"}].
 * El ícono es una clave de una lista fija (Branding::LOGIN_CARD_ICONS), no un nombre libre.
 * Nulo = sin tarjetas (lo de siempre). Solo añade una columna nula: nada cambia para las empresas.
 * Se ejecuta con el usuario dueño (erp_user).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE company_branding ADD COLUMN IF NOT EXISTS login_cards jsonb;

            ALTER TABLE company_branding DROP CONSTRAINT IF EXISTS company_branding_login_cards;
            ALTER TABLE company_branding ADD CONSTRAINT company_branding_login_cards
                CHECK (login_cards IS NULL OR (jsonb_typeof(login_cards) = 'array' AND jsonb_array_length(login_cards) BETWEEN 1 AND 3));
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE company_branding
                DROP CONSTRAINT IF EXISTS company_branding_login_cards,
                DROP COLUMN IF EXISTS login_cards;
        SQL);
    }
};
