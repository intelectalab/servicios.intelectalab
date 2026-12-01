<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Casos de clientes del bloque «Casos» de la landing: testimonio, quién lo dice, hasta dos cifras
 * y el orden. Los escribe el superadmin en la consola; solo se publica uno con la autorización del
 * cliente marcada. Sin casos publicados, la landing no muestra el bloque. Es de la plataforma.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS landing_cases (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                author_name varchar(120) NOT NULL,
                author_detail varchar(160) NOT NULL,
                quote varchar(600) NOT NULL,
                metrics jsonb NOT NULL DEFAULT '[]'::jsonb,
                position integer NOT NULL DEFAULT 0,
                published boolean NOT NULL DEFAULT false,
                consent_confirmed boolean NOT NULL DEFAULT false,
                updated_by uuid,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT landing_cases_text_check CHECK (btrim(author_name) <> '' AND btrim(author_detail) <> '' AND btrim(quote) <> ''),
                CONSTRAINT landing_cases_metrics_check CHECK (jsonb_typeof(metrics) = 'array' AND jsonb_array_length(metrics) <= 2),
                CONSTRAINT landing_cases_consent_check CHECK (NOT published OR consent_confirmed)
            );
            CREATE INDEX IF NOT EXISTS ix_landing_cases_published ON landing_cases (published, position);

            REVOKE ALL ON landing_cases FROM erp_app;
            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'erp_platform') THEN
                    GRANT SELECT, INSERT, UPDATE, DELETE ON landing_cases TO erp_platform;
                END IF;
            END $$;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS landing_cases;');
    }
};
