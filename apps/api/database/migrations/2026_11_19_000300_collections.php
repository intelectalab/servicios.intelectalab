<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cobranza automática (kit v1.4/v1.5, P-FIN-08, RN-FIN-16/17) y promesa de pago.
 *
 * - Reglas: una escalera de días respecto del vencimiento (de −30 a +365) con una acción: correo
 *   al cliente, aviso en su portal, aviso interno o WhatsApp (sin proveedor: queda omitido). Una
 *   regla activa por día y acción. Las reglas no se borran: se desactivan.
 * - Envíos: cada regla se aplica una sola vez por cuenta por cobrar (lo garantiza la base). Si se
 *   juntan varios pasos (la tarea no corrió unos días), sale el más avanzado y los demás quedan
 *   omitidos como superados.
 * - Promesa de pago: la cuenta por cobrar guarda la fecha prometida y su nota; hasta esa fecha no
 *   se le aplica la cobranza.
 *
 * Sin permisos nuevos: ver es receivables.view y configurar o correr, receivables.manage.
 * Se ejecuta con el usuario dueño de las tablas (erp_user).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS collection_rules (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                name varchar(150) NOT NULL,
                days_offset integer NOT NULL,
                action varchar(14) NOT NULL,
                min_amount numeric(14,2) NOT NULL DEFAULT 0,
                active boolean NOT NULL DEFAULT true,
                lock_version integer NOT NULL DEFAULT 0,
                created_by uuid REFERENCES users(id) ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT collection_rules_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT collection_rules_action_check CHECK (action IN ('EMAIL', 'PORTAL_NOTICE', 'INTERNAL', 'WHATSAPP')),
                CONSTRAINT collection_rules_offset_check CHECK (days_offset BETWEEN -30 AND 365),
                CONSTRAINT collection_rules_amount_check CHECK (min_amount >= 0),
                CONSTRAINT collection_rules_name_check CHECK (btrim(name) <> '')
            );
            -- Una regla activa por día y acción.
            CREATE UNIQUE INDEX IF NOT EXISTS collection_rules_step_key ON collection_rules (tenant_id, days_offset, action) WHERE active;

            CREATE TABLE IF NOT EXISTS collection_runs (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                rule_id uuid NOT NULL,
                receivable_id uuid NOT NULL REFERENCES receivables(id),
                run_date date NOT NULL,
                action varchar(14) NOT NULL,
                status varchar(8) NOT NULL,
                detail varchar(500),
                origin varchar(8) NOT NULL DEFAULT 'SCHEDULE',
                created_by uuid REFERENCES users(id) ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT collection_runs_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT fk_collection_runs_rule FOREIGN KEY (tenant_id, rule_id) REFERENCES collection_rules(tenant_id, id),
                -- RN-FIN-17: cada regla, una sola vez por cuenta por cobrar.
                CONSTRAINT collection_runs_once_key UNIQUE (rule_id, receivable_id),
                CONSTRAINT collection_runs_status_check CHECK (status IN ('SENT', 'SKIPPED', 'FAILED')),
                CONSTRAINT collection_runs_origin_check CHECK (origin IN ('SCHEDULE', 'MANUAL'))
            );
            CREATE INDEX IF NOT EXISTS collection_runs_date_idx ON collection_runs (tenant_id, run_date DESC);
            CREATE INDEX IF NOT EXISTS collection_runs_receivable_idx ON collection_runs (receivable_id);

            ALTER TABLE receivables ADD COLUMN IF NOT EXISTS promise_date date;
            ALTER TABLE receivables ADD COLUMN IF NOT EXISTS promise_note varchar(500);
            ALTER TABLE receivables ADD COLUMN IF NOT EXISTS promise_by uuid REFERENCES users(id) ON DELETE SET NULL;
            ALTER TABLE receivables ADD COLUMN IF NOT EXISTS promise_at timestamptz;
            ALTER TABLE receivables DROP CONSTRAINT IF EXISTS receivables_promise_check;
            ALTER TABLE receivables ADD CONSTRAINT receivables_promise_check
                CHECK (promise_date IS NULL OR (btrim(coalesce(promise_note, '')) <> '' AND promise_at IS NOT NULL));

            ALTER TABLE collection_rules ENABLE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS tenant_isolation ON collection_rules;
            CREATE POLICY tenant_isolation ON collection_rules USING (tenant_id = app_tenant_id()) WITH CHECK (tenant_id = app_tenant_id());
            REVOKE ALL ON collection_rules FROM erp_app;
            GRANT SELECT, INSERT, UPDATE ON collection_rules TO erp_app;
            DROP TRIGGER IF EXISTS trg_collection_rules_updated_at ON collection_rules;
            CREATE TRIGGER trg_collection_rules_updated_at BEFORE UPDATE ON collection_rules FOR EACH ROW EXECUTE FUNCTION set_updated_at();

            -- La bitácora de envíos es de solo alta y lectura.
            ALTER TABLE collection_runs ENABLE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS tenant_isolation ON collection_runs;
            CREATE POLICY tenant_isolation ON collection_runs USING (tenant_id = app_tenant_id()) WITH CHECK (tenant_id = app_tenant_id());
            REVOKE ALL ON collection_runs FROM erp_app;
            GRANT SELECT, INSERT ON collection_runs TO erp_app;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE receivables DROP CONSTRAINT IF EXISTS receivables_promise_check;
            ALTER TABLE receivables DROP COLUMN IF EXISTS promise_at, DROP COLUMN IF EXISTS promise_by,
                DROP COLUMN IF EXISTS promise_note, DROP COLUMN IF EXISTS promise_date;
            DROP TABLE IF EXISTS collection_runs, collection_rules;
        SQL);
    }
};
