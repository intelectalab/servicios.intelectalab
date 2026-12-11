<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Secciones nuevas de la landing, armadas por el superadmin desde un modelo (texto con imagen,
 * tarjetas, testimonios, preguntas, llamado a la acción, logos, video, texto libre). Cada una
 * guarda el borrador (lo que se edita) y lo publicado (lo que ven los visitantes) por separado.
 * El contenido es JSON con los campos del modelo, ya validado y saneado por la API. Su lugar en
 * la landing y si está oculta van en el orden de bloques (platform_settings.landing_blocks).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS landing_sections (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                key varchar(16) NOT NULL UNIQUE,
                type varchar(20) NOT NULL,
                name varchar(80) NOT NULL,
                draft jsonb NOT NULL,
                published jsonb,
                published_at timestamptz,
                lock_version integer NOT NULL DEFAULT 1,
                updated_by uuid,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT landing_sections_key_check CHECK (key ~ '^s-[0-9a-f]{8}$'),
                CONSTRAINT landing_sections_type_check CHECK (type IN ('text_image', 'cards', 'testimonials', 'faq', 'cta', 'logos', 'video', 'rich')),
                CONSTRAINT landing_sections_name_check CHECK (btrim(name) <> ''),
                CONSTRAINT landing_sections_json_check CHECK (jsonb_typeof(draft) = 'object' AND (published IS NULL OR jsonb_typeof(published) = 'object'))
            );

            REVOKE ALL ON landing_sections FROM erp_app;
            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'erp_platform') THEN
                    GRANT SELECT, INSERT, UPDATE, DELETE ON landing_sections TO erp_platform;
                END IF;
            END $$;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS landing_sections;');
    }
};
