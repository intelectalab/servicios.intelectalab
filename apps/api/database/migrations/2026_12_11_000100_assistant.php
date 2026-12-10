<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Asistente de preguntas (botón flotante, Alt+K): responde con los datos que la persona puede ver.
 *
 * - assistant_aliases: palabras propias de cada empresa ("guía" = orden de trabajo), que el
 *   administrador le enseña. Con aislamiento por empresa (RLS).
 * - assistant_questions: qué se preguntó, si se entendió y si sirvió, para mejorar las reglas.
 *   El texto solo se guarda cuando no se entendió, sin números ni códigos, y se borra a los 90 días.
 *
 * Solo añade. Se ejecuta con el usuario dueño de las tablas (erp_user).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS assistant_aliases (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                term varchar(60) NOT NULL,
                meaning varchar(80) NOT NULL,
                created_by uuid REFERENCES users(id) ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT assistant_aliases_term_check CHECK (length(btrim(term)) BETWEEN 2 AND 60),
                CONSTRAINT assistant_aliases_meaning_check CHECK (length(btrim(meaning)) BETWEEN 2 AND 80)
            );
            CREATE UNIQUE INDEX IF NOT EXISTS assistant_aliases_term_uq ON assistant_aliases (tenant_id, lower(term));

            ALTER TABLE assistant_aliases ENABLE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS tenant_isolation ON assistant_aliases;
            CREATE POLICY tenant_isolation ON assistant_aliases USING (tenant_id = app_tenant_id()) WITH CHECK (tenant_id = app_tenant_id());
            REVOKE ALL ON assistant_aliases FROM erp_app;
            GRANT SELECT, INSERT, UPDATE, DELETE ON assistant_aliases TO erp_app;
            DROP TRIGGER IF EXISTS trg_assistant_aliases_updated_at ON assistant_aliases;
            CREATE TRIGGER trg_assistant_aliases_updated_at BEFORE UPDATE ON assistant_aliases FOR EACH ROW EXECUTE FUNCTION set_updated_at();

            CREATE TABLE IF NOT EXISTS assistant_questions (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                user_id uuid REFERENCES users(id) ON DELETE SET NULL,
                intent varchar(60),
                outcome varchar(10) NOT NULL,
                question varchar(200),
                helpful boolean,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT assistant_questions_outcome_check CHECK (outcome IN ('ANSWERED', 'DENIED', 'UNKNOWN')),
                CONSTRAINT assistant_questions_text_check CHECK (outcome = 'UNKNOWN' OR question IS NULL)
            );
            CREATE INDEX IF NOT EXISTS assistant_questions_tenant_idx ON assistant_questions (tenant_id, created_at DESC);

            ALTER TABLE assistant_questions ENABLE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS tenant_isolation ON assistant_questions;
            CREATE POLICY tenant_isolation ON assistant_questions USING (tenant_id = app_tenant_id()) WITH CHECK (tenant_id = app_tenant_id());
            REVOKE ALL ON assistant_questions FROM erp_app;
            GRANT SELECT, INSERT, DELETE ON assistant_questions TO erp_app;
            -- De una pregunta solo se marca después si sirvió.
            GRANT UPDATE (helpful) ON assistant_questions TO erp_app;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS assistant_questions;
            DROP TABLE IF EXISTS assistant_aliases;
        SQL);
    }
};
