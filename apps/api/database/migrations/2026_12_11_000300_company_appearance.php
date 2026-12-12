<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Apariencia de cada empresa (Configuración → Apariencia y Página de ingreso), en su fila de
 * `company_branding` (aislada por empresa con la regla de siempre):
 *
 * - `font` y `default_theme`: tipografía del sistema y modo con el que abre (cada persona puede
 *   cambiarlo en su navegador). Solo los valores de la lista.
 * - `logo_dark` y `favicon`: imágenes ya limpias (el servidor las vuelve a dibujar), con su huella.
 * - Página de ingreso: fondo del panel (patrón, liso o imagen limpia), su lado, título con una
 *   parte resaltada y un aviso temporal con fecha de fin.
 *
 * El color de acento es el `secondary_color` que ya existía. Solo añade columnas con valor por
 * defecto: las empresas siguen viéndose igual. Se ejecuta con el usuario dueño (erp_user).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE company_branding
                ADD COLUMN IF NOT EXISTS font varchar(16) NOT NULL DEFAULT 'poppins',
                ADD COLUMN IF NOT EXISTS default_theme varchar(8) NOT NULL DEFAULT 'system',
                ADD COLUMN IF NOT EXISTS logo_dark bytea,
                ADD COLUMN IF NOT EXISTS logo_dark_width integer,
                ADD COLUMN IF NOT EXISTS logo_dark_height integer,
                ADD COLUMN IF NOT EXISTS logo_dark_sha256 char(64),
                ADD COLUMN IF NOT EXISTS favicon bytea,
                ADD COLUMN IF NOT EXISTS favicon_sha256 char(64),
                ADD COLUMN IF NOT EXISTS login_background varchar(8) NOT NULL DEFAULT 'lines',
                ADD COLUMN IF NOT EXISTS login_bg_image bytea,
                ADD COLUMN IF NOT EXISTS login_bg_sha256 char(64),
                ADD COLUMN IF NOT EXISTS login_panel_side varchar(5) NOT NULL DEFAULT 'left',
                ADD COLUMN IF NOT EXISTS login_title varchar(80),
                ADD COLUMN IF NOT EXISTS login_highlight varchar(80),
                ADD COLUMN IF NOT EXISTS login_notice varchar(240),
                ADD COLUMN IF NOT EXISTS login_notice_until timestamptz;

            ALTER TABLE company_branding
                DROP CONSTRAINT IF EXISTS company_branding_font,
                DROP CONSTRAINT IF EXISTS company_branding_default_theme,
                DROP CONSTRAINT IF EXISTS company_branding_logo_dark,
                DROP CONSTRAINT IF EXISTS company_branding_favicon,
                DROP CONSTRAINT IF EXISTS company_branding_login_background,
                DROP CONSTRAINT IF EXISTS company_branding_login_bg_image,
                DROP CONSTRAINT IF EXISTS company_branding_login_panel_side;

            ALTER TABLE company_branding
                ADD CONSTRAINT company_branding_font CHECK (font IN ('poppins', 'inter', 'source_sans', 'nunito_sans', 'system')),
                ADD CONSTRAINT company_branding_default_theme CHECK (default_theme IN ('system', 'light', 'dark')),
                ADD CONSTRAINT company_branding_logo_dark CHECK ((logo_dark IS NULL) = (logo_dark_sha256 IS NULL) AND (logo_dark IS NULL OR octet_length(logo_dark) <= 524288)),
                ADD CONSTRAINT company_branding_favicon CHECK ((favicon IS NULL) = (favicon_sha256 IS NULL) AND (favicon IS NULL OR octet_length(favicon) <= 65536)),
                ADD CONSTRAINT company_branding_login_background CHECK (login_background IN ('lines', 'grid', 'dots', 'waves', 'plain', 'image') AND (login_background <> 'image' OR login_bg_image IS NOT NULL)),
                ADD CONSTRAINT company_branding_login_bg_image CHECK ((login_bg_image IS NULL) = (login_bg_sha256 IS NULL) AND (login_bg_image IS NULL OR octet_length(login_bg_image) <= 786432)),
                ADD CONSTRAINT company_branding_login_panel_side CHECK (login_panel_side IN ('left', 'right'));
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE company_branding
                DROP CONSTRAINT IF EXISTS company_branding_font,
                DROP CONSTRAINT IF EXISTS company_branding_default_theme,
                DROP CONSTRAINT IF EXISTS company_branding_logo_dark,
                DROP CONSTRAINT IF EXISTS company_branding_favicon,
                DROP CONSTRAINT IF EXISTS company_branding_login_background,
                DROP CONSTRAINT IF EXISTS company_branding_login_bg_image,
                DROP CONSTRAINT IF EXISTS company_branding_login_panel_side,
                DROP COLUMN IF EXISTS font, DROP COLUMN IF EXISTS default_theme,
                DROP COLUMN IF EXISTS logo_dark, DROP COLUMN IF EXISTS logo_dark_width, DROP COLUMN IF EXISTS logo_dark_height, DROP COLUMN IF EXISTS logo_dark_sha256,
                DROP COLUMN IF EXISTS favicon, DROP COLUMN IF EXISTS favicon_sha256,
                DROP COLUMN IF EXISTS login_background, DROP COLUMN IF EXISTS login_bg_image, DROP COLUMN IF EXISTS login_bg_sha256,
                DROP COLUMN IF EXISTS login_panel_side, DROP COLUMN IF EXISTS login_title, DROP COLUMN IF EXISTS login_highlight,
                DROP COLUMN IF EXISTS login_notice, DROP COLUMN IF EXISTS login_notice_until;
        SQL);
    }
};
