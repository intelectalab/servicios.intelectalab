<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SLA por contrato y por servicio (kit v1.4, D-34, RN-SUP-07, P-SUP-03).
 *
 * - Reglas por prioridad para un contrato, un servicio o los dos, con sus minutos de respuesta y
 *   resolución, horario hábil o 24×7 y penalidad por incumplimiento con tope.
 * - SLA de un ticket: regla contrato + servicio > regla del contrato > regla del servicio >
 *   política de la empresa (con el factor Premium solo en ese último caso). El ticket guarda de
 *   dónde salió su SLA.
 * - Una regla activa por contrato, servicio y prioridad. No se borran: se desactivan.
 * - El ticket guarda cuándo avisó que su SLA estaba en riesgo y cuándo venció (una vez cada uno). Los
 *   que ya estaban vencidos o en riesgo al desplegar quedan como avisados: no llega una ola de avisos.
 *
 * Sin permisos nuevos: ver es sla.view y configurar, sla.manage.
 * Se ejecuta con el usuario dueño de las tablas (erp_user).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS support_sla_rules (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                contract_id uuid REFERENCES contracts(id),
                service_id uuid REFERENCES services(id),
                priority varchar(2) NOT NULL,
                response_minutes integer NOT NULL,
                resolution_minutes integer NOT NULL,
                calendar_mode varchar(8) NOT NULL DEFAULT 'BUSINESS',
                penalty_pct numeric(6,2) NOT NULL DEFAULT 0,
                penalty_cap_pct numeric(6,2) NOT NULL DEFAULT 0,
                notes varchar(500),
                active boolean NOT NULL DEFAULT true,
                lock_version integer NOT NULL DEFAULT 0,
                created_by uuid REFERENCES users(id) ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT support_sla_rules_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT support_sla_rules_target_check CHECK (contract_id IS NOT NULL OR service_id IS NOT NULL),
                CONSTRAINT support_sla_rules_priority_check CHECK (priority IN ('P1', 'P2', 'P3', 'P4')),
                CONSTRAINT support_sla_rules_mode_check CHECK (calendar_mode IN ('BUSINESS', '24X7')),
                CONSTRAINT support_sla_rules_minutes_check CHECK (response_minutes > 0 AND resolution_minutes >= response_minutes AND resolution_minutes <= 43200),
                CONSTRAINT support_sla_rules_penalty_check CHECK (penalty_pct BETWEEN 0 AND 100 AND penalty_cap_pct BETWEEN 0 AND 100)
            );
            -- Una regla activa por contrato, servicio y prioridad (los vacíos cuentan como iguales).
            CREATE UNIQUE INDEX IF NOT EXISTS support_sla_rules_target_key ON support_sla_rules (tenant_id,
                coalesce(contract_id, '00000000-0000-0000-0000-000000000000'::uuid),
                coalesce(service_id, '00000000-0000-0000-0000-000000000000'::uuid), priority) WHERE active;

            ALTER TABLE support_tickets ADD COLUMN IF NOT EXISTS sla_source varchar(16);
            ALTER TABLE support_tickets ADD COLUMN IF NOT EXISTS sla_rule_id uuid REFERENCES support_sla_rules(id) ON DELETE SET NULL;
            ALTER TABLE support_tickets ADD COLUMN IF NOT EXISTS sla_risk_notified_at timestamptz;
            ALTER TABLE support_tickets ADD COLUMN IF NOT EXISTS sla_breached_notified_at timestamptz;
            ALTER TABLE support_tickets DROP CONSTRAINT IF EXISTS support_tickets_sla_source_check;
            ALTER TABLE support_tickets ADD CONSTRAINT support_tickets_sla_source_check
                CHECK (sla_source IS NULL OR sla_source IN ('CONTRACT_SERVICE', 'CONTRACT', 'SERVICE', 'TENANT'));
            CREATE INDEX IF NOT EXISTS support_tickets_sla_watch_idx ON support_tickets (tenant_id, resolution_due_at)
                WHERE resolved_at IS NULL AND resolution_due_at IS NOT NULL;
            -- Los tickets que ya estaban vencidos o en riesgo al desplegar no se avisan de golpe:
            -- solo se avisan los que entren en riesgo o venzan desde ahora.
            UPDATE support_tickets SET sla_breached_notified_at = now(), sla_risk_notified_at = now()
            WHERE resolved_at IS NULL AND resolution_due_at IS NOT NULL AND resolution_due_at < now() AND sla_breached_notified_at IS NULL;
            UPDATE support_tickets SET sla_risk_notified_at = now()
            WHERE resolved_at IS NULL AND resolution_due_at IS NOT NULL AND sla_risk_notified_at IS NULL
              AND now() >= COALESCE(sla_started_at, opened_at) + (resolution_due_at - COALESCE(sla_started_at, opened_at)) * 0.75;

            ALTER TABLE support_sla_rules ENABLE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS tenant_isolation ON support_sla_rules;
            CREATE POLICY tenant_isolation ON support_sla_rules USING (tenant_id = app_tenant_id()) WITH CHECK (tenant_id = app_tenant_id());
            REVOKE ALL ON support_sla_rules FROM erp_app;
            GRANT SELECT, INSERT, UPDATE ON support_sla_rules TO erp_app;
            DROP TRIGGER IF EXISTS trg_support_sla_rules_updated_at ON support_sla_rules;
            CREATE TRIGGER trg_support_sla_rules_updated_at BEFORE UPDATE ON support_sla_rules FOR EACH ROW EXECUTE FUNCTION set_updated_at();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP INDEX IF EXISTS support_tickets_sla_watch_idx;
            ALTER TABLE support_tickets DROP CONSTRAINT IF EXISTS support_tickets_sla_source_check;
            ALTER TABLE support_tickets DROP COLUMN IF EXISTS sla_breached_notified_at, DROP COLUMN IF EXISTS sla_risk_notified_at,
                DROP COLUMN IF EXISTS sla_rule_id, DROP COLUMN IF EXISTS sla_source;
            DROP TABLE IF EXISTS support_sla_rules;
        SQL);
    }
};
