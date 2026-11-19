<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gestión de servicios (kit v1.4/v1.5, D-30 a D-33, RN-OPS-11 a 14): el proyecto pasa a ser el
 * expediente del servicio, con fases e hitos, equipo interno, especialistas externos, bitácora
 * técnica, solicitudes de cambio, informes al cliente y rentabilidad.
 *
 * - Fases: agrupan hitos, con fechas; su estado se deduce de sus hitos.
 * - Hitos: Pendiente → En curso → (Por aprobar del cliente ⇄ Observado) → Completado, o Cancelado.
 *   Uno que exige la aprobación del cliente solo se completa desde el portal (la base exige que lo
 *   haya decidido una persona del portal). Con monto a facturar, completarlo deja un evento
 *   CONTRACT_MILESTONE (uno por hito).
 * - Equipo interno: personas del proyecto con su papel y horas asignadas.
 * - Especialistas externos: un proveedor con tarifa por hora o fija; activarse exige una orden de
 *   compra aprobada del mismo proveedor y moneda (la base exige la orden en activa o completada).
 *   La orden de compra queda ligada al proyecto (purchase_orders.project_id).
 * - Bitácora técnica: solo alta y lectura (la aplicación no puede cambiar ni borrar registros).
 * - Solicitudes de cambio: Borrador → En evaluación → Aprobada → Aplicada, o Rechazada (con motivo).
 *   La aprueba alguien distinto de quien la creó (también la base); aplicarla suma horas y monto
 *   al presupuesto del proyecto. Lo decidido no vuelve atrás.
 * - Informes al cliente: periodo, resumen y foto de los datos del periodo; enviado, no cambia.
 * - Aviso de rentabilidad: el proyecto guarda cuándo avisó por horas y por presupuesto (80 %).
 *
 * Sin permisos nuevos: todo cuelga de projects.* (y la bitácora también de tasks.manage).
 * Se ejecuta con el usuario dueño de las tablas (erp_user).
 */
return new class extends Migration
{
    private const TABLES = ['project_phases', 'project_milestones', 'project_members', 'project_external_assignments',
        'project_technical_logs', 'project_change_requests', 'project_reports'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS project_phases (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                project_id uuid NOT NULL REFERENCES projects(id),
                position integer NOT NULL DEFAULT 0,
                name varchar(150) NOT NULL,
                starts_on date,
                ends_on date,
                created_by uuid REFERENCES users(id) ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT project_phases_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT project_phases_name_check CHECK (btrim(name) <> ''),
                CONSTRAINT project_phases_dates_check CHECK (ends_on IS NULL OR starts_on IS NULL OR ends_on >= starts_on)
            );
            CREATE INDEX IF NOT EXISTS project_phases_project_idx ON project_phases (tenant_id, project_id, position);

            CREATE TABLE IF NOT EXISTS project_milestones (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                project_id uuid NOT NULL REFERENCES projects(id),
                phase_id uuid REFERENCES project_phases(id),
                position integer NOT NULL DEFAULT 0,
                name varchar(200) NOT NULL,
                description text,
                due_date date,
                hours_estimated numeric(10,2),
                client_approval_required boolean NOT NULL DEFAULT false,
                billing_amount numeric(14,2),
                status varchar(16) NOT NULL DEFAULT 'PENDING',
                submitted_at timestamptz,
                decided_by_portal_user_id uuid REFERENCES portal_users(id) ON DELETE SET NULL,
                decided_at timestamptz,
                decision_note text,
                completed_on date,
                completed_by uuid REFERENCES users(id) ON DELETE SET NULL,
                cancel_reason text,
                billable_event_id uuid REFERENCES billable_events(id) ON DELETE SET NULL,
                created_by uuid REFERENCES users(id) ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT project_milestones_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT project_milestones_status_check CHECK (status IN ('PENDING', 'IN_PROGRESS', 'AWAITING_CLIENT', 'COMPLETED', 'REJECTED', 'CANCELLED')),
                CONSTRAINT project_milestones_name_check CHECK (btrim(name) <> ''),
                CONSTRAINT project_milestones_amounts_check CHECK ((hours_estimated IS NULL OR hours_estimated >= 0) AND (billing_amount IS NULL OR billing_amount > 0)),
                -- Observado por el cliente: siempre con su motivo.
                CONSTRAINT project_milestones_rejected_check CHECK (status <> 'REJECTED' OR btrim(coalesce(decision_note, '')) <> ''),
                CONSTRAINT project_milestones_cancel_check CHECK (status <> 'CANCELLED' OR btrim(coalesce(cancel_reason, '')) <> ''),
                -- RN-OPS-11: con aprobación del cliente, solo lo completa una persona del portal.
                CONSTRAINT project_milestones_client_check CHECK (status <> 'COMPLETED' OR NOT client_approval_required OR decided_by_portal_user_id IS NOT NULL),
                CONSTRAINT project_milestones_completed_check CHECK (status <> 'COMPLETED' OR completed_on IS NOT NULL)
            );
            CREATE INDEX IF NOT EXISTS project_milestones_project_idx ON project_milestones (tenant_id, project_id, position);
            CREATE INDEX IF NOT EXISTS project_milestones_status_idx ON project_milestones (tenant_id, status);

            CREATE TABLE IF NOT EXISTS project_members (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                project_id uuid NOT NULL REFERENCES projects(id),
                user_id uuid NOT NULL REFERENCES users(id),
                role varchar(100),
                hours_allocated numeric(10,2),
                created_by uuid REFERENCES users(id) ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT project_members_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT project_members_user_key UNIQUE (project_id, user_id),
                CONSTRAINT project_members_hours_check CHECK (hours_allocated IS NULL OR hours_allocated >= 0)
            );
            CREATE INDEX IF NOT EXISTS project_members_user_idx ON project_members (tenant_id, user_id);

            CREATE TABLE IF NOT EXISTS project_external_assignments (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                project_id uuid NOT NULL REFERENCES projects(id),
                phase_id uuid REFERENCES project_phases(id),
                supplier_id uuid NOT NULL REFERENCES suppliers(id),
                scope text NOT NULL,
                rate_type varchar(6) NOT NULL,
                rate_amount numeric(14,2) NOT NULL,
                currency char(3) NOT NULL DEFAULT 'PEN',
                hours_estimated numeric(10,2),
                hours_actual numeric(10,2),
                purchase_order_id uuid REFERENCES purchase_orders(id),
                status varchar(10) NOT NULL DEFAULT 'PROPOSED',
                cancel_reason text,
                activated_by uuid REFERENCES users(id) ON DELETE SET NULL,
                activated_at timestamptz,
                completed_at timestamptz,
                created_by uuid REFERENCES users(id) ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT project_external_assignments_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT project_external_assignments_status_check CHECK (status IN ('PROPOSED', 'ACTIVE', 'COMPLETED', 'CANCELLED')),
                CONSTRAINT project_external_assignments_rate_check CHECK (rate_type IN ('HOURLY', 'FIXED') AND rate_amount > 0),
                CONSTRAINT project_external_assignments_currency_check CHECK (currency IN ('PEN', 'USD')),
                CONSTRAINT project_external_assignments_hours_check CHECK ((rate_type <> 'HOURLY' OR hours_estimated > 0)
                    AND (hours_estimated IS NULL OR hours_estimated >= 0) AND (hours_actual IS NULL OR hours_actual >= 0)),
                CONSTRAINT project_external_assignments_scope_check CHECK (btrim(scope) <> ''),
                -- RN-OPS-12: activa o completada, siempre con su orden de compra.
                CONSTRAINT project_external_assignments_po_check CHECK (status NOT IN ('ACTIVE', 'COMPLETED') OR purchase_order_id IS NOT NULL),
                CONSTRAINT project_external_assignments_cancel_check CHECK (status <> 'CANCELLED' OR btrim(coalesce(cancel_reason, '')) <> '')
            );
            CREATE INDEX IF NOT EXISTS project_external_assignments_project_idx ON project_external_assignments (tenant_id, project_id);
            -- Una orden de compra paga a un solo especialista.
            CREATE UNIQUE INDEX IF NOT EXISTS project_external_assignments_po_key ON project_external_assignments (purchase_order_id)
                WHERE purchase_order_id IS NOT NULL AND status <> 'CANCELLED';

            CREATE TABLE IF NOT EXISTS project_technical_logs (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                project_id uuid NOT NULL REFERENCES projects(id),
                milestone_id uuid REFERENCES project_milestones(id),
                author_user_id uuid NOT NULL REFERENCES users(id),
                supplier_id uuid REFERENCES suppliers(id),
                log_date date NOT NULL,
                category varchar(16) NOT NULL,
                title varchar(200) NOT NULL,
                description text NOT NULL,
                root_cause text,
                solution text,
                minutes integer,
                budget_impact numeric(14,2),
                schedule_impact_days integer,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT project_technical_logs_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT project_technical_logs_category_check CHECK (category IN ('BUG_FIX', 'ARCHITECTURE', 'FEATURE', 'CONFIG', 'PERFORMANCE',
                    'SECURITY', 'INTEGRATION', 'DOCUMENTATION', 'OTHER')),
                CONSTRAINT project_technical_logs_text_check CHECK (btrim(title) <> '' AND btrim(description) <> ''),
                CONSTRAINT project_technical_logs_minutes_check CHECK (minutes IS NULL OR minutes >= 0)
            );
            CREATE INDEX IF NOT EXISTS project_technical_logs_project_idx ON project_technical_logs (tenant_id, project_id, log_date);

            CREATE TABLE IF NOT EXISTS project_change_requests (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                project_id uuid NOT NULL REFERENCES projects(id),
                code varchar(30) NOT NULL,
                title varchar(200) NOT NULL,
                description text NOT NULL,
                origin varchar(8) NOT NULL DEFAULT 'CLIENT',
                requested_by_name varchar(150),
                impact_hours numeric(10,2) NOT NULL DEFAULT 0,
                impact_amount numeric(14,2) NOT NULL DEFAULT 0,
                currency char(3) NOT NULL DEFAULT 'PEN',
                status varchar(10) NOT NULL DEFAULT 'DRAFT',
                submitted_at timestamptz,
                decided_by uuid REFERENCES users(id) ON DELETE SET NULL,
                decided_at timestamptz,
                decision_note text,
                applied_by uuid REFERENCES users(id) ON DELETE SET NULL,
                applied_at timestamptz,
                document_id uuid REFERENCES documents(id),
                created_by uuid NOT NULL REFERENCES users(id),
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT project_change_requests_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT project_change_requests_code_key UNIQUE (tenant_id, code),
                CONSTRAINT project_change_requests_status_check CHECK (status IN ('DRAFT', 'SUBMITTED', 'APPROVED', 'REJECTED', 'APPLIED')),
                CONSTRAINT project_change_requests_origin_check CHECK (origin IN ('CLIENT', 'INTERNAL')),
                CONSTRAINT project_change_requests_currency_check CHECK (currency IN ('PEN', 'USD')),
                CONSTRAINT project_change_requests_impact_check CHECK (impact_hours >= 0 AND impact_amount >= 0),
                CONSTRAINT project_change_requests_text_check CHECK (btrim(title) <> '' AND btrim(description) <> ''),
                CONSTRAINT project_change_requests_rejected_check CHECK (status <> 'REJECTED' OR btrim(coalesce(decision_note, '')) <> ''),
                -- RN-OPS-13: la aprueba alguien distinto de quien la creó.
                CONSTRAINT project_change_requests_segregation_check CHECK (status NOT IN ('APPROVED', 'APPLIED') OR (decided_by IS NOT NULL AND decided_by <> created_by)),
                CONSTRAINT project_change_requests_applied_check CHECK (status <> 'APPLIED' OR applied_at IS NOT NULL)
            );
            CREATE INDEX IF NOT EXISTS project_change_requests_project_idx ON project_change_requests (tenant_id, project_id, status);

            CREATE TABLE IF NOT EXISTS project_reports (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                project_id uuid NOT NULL REFERENCES projects(id),
                code varchar(30) NOT NULL,
                period_start date NOT NULL,
                period_end date NOT NULL,
                summary text NOT NULL,
                snapshot jsonb NOT NULL DEFAULT '{}'::jsonb,
                status varchar(6) NOT NULL DEFAULT 'DRAFT',
                document_id uuid REFERENCES documents(id),
                sent_at timestamptz,
                sent_by uuid REFERENCES users(id) ON DELETE SET NULL,
                sent_to text,
                created_by uuid REFERENCES users(id) ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT project_reports_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT project_reports_code_key UNIQUE (tenant_id, code),
                CONSTRAINT project_reports_status_check CHECK (status IN ('DRAFT', 'SENT')),
                CONSTRAINT project_reports_dates_check CHECK (period_end >= period_start),
                CONSTRAINT project_reports_summary_check CHECK (btrim(summary) <> ''),
                CONSTRAINT project_reports_sent_check CHECK (status <> 'SENT' OR (sent_at IS NOT NULL AND document_id IS NOT NULL))
            );
            CREATE INDEX IF NOT EXISTS project_reports_project_idx ON project_reports (tenant_id, project_id, period_end);

            -- Lo decidido no vuelve atrás.
            CREATE OR REPLACE FUNCTION check_project_milestone_update() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.status IN ('COMPLETED', 'CANCELLED') AND (NEW.status <> OLD.status OR NEW.billing_amount IS DISTINCT FROM OLD.billing_amount
                    OR NEW.client_approval_required IS DISTINCT FROM OLD.client_approval_required) THEN
                    RAISE EXCEPTION 'Un hito completado o cancelado no se modifica.' USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END $$;
            DROP TRIGGER IF EXISTS trg_project_milestone_update ON project_milestones;
            CREATE TRIGGER trg_project_milestone_update BEFORE UPDATE ON project_milestones FOR EACH ROW EXECUTE FUNCTION check_project_milestone_update();

            CREATE OR REPLACE FUNCTION check_project_change_request_update() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.status IN ('REJECTED', 'APPLIED') AND NEW.status <> OLD.status THEN
                    RAISE EXCEPTION 'Una solicitud de cambio rechazada o aplicada no cambia de estado.' USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.status <> 'DRAFT' AND (NEW.impact_hours IS DISTINCT FROM OLD.impact_hours OR NEW.impact_amount IS DISTINCT FROM OLD.impact_amount
                    OR NEW.currency IS DISTINCT FROM OLD.currency OR NEW.created_by IS DISTINCT FROM OLD.created_by) THEN
                    RAISE EXCEPTION 'El impacto de una solicitud enviada no cambia.' USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END $$;
            DROP TRIGGER IF EXISTS trg_project_change_request_update ON project_change_requests;
            CREATE TRIGGER trg_project_change_request_update BEFORE UPDATE ON project_change_requests FOR EACH ROW EXECUTE FUNCTION check_project_change_request_update();

            CREATE OR REPLACE FUNCTION check_project_report_update() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.status = 'SENT' THEN
                    RAISE EXCEPTION 'Un informe enviado no se modifica.' USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END $$;
            DROP TRIGGER IF EXISTS trg_project_report_update ON project_reports;
            CREATE TRIGGER trg_project_report_update BEFORE UPDATE ON project_reports FOR EACH ROW EXECUTE FUNCTION check_project_report_update();

            CREATE OR REPLACE FUNCTION check_project_external_assignment_update() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.status IN ('COMPLETED', 'CANCELLED') AND NEW.status <> OLD.status THEN
                    RAISE EXCEPTION 'Una asignación completada o cancelada no cambia de estado.' USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.status <> 'PROPOSED' AND (NEW.supplier_id IS DISTINCT FROM OLD.supplier_id OR NEW.purchase_order_id IS DISTINCT FROM OLD.purchase_order_id
                    OR NEW.rate_type IS DISTINCT FROM OLD.rate_type OR NEW.rate_amount IS DISTINCT FROM OLD.rate_amount OR NEW.currency IS DISTINCT FROM OLD.currency) THEN
                    RAISE EXCEPTION 'El especialista, la tarifa y la orden de compra no cambian después de activar la asignación.' USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END $$;
            DROP TRIGGER IF EXISTS trg_project_external_assignment_update ON project_external_assignments;
            CREATE TRIGGER trg_project_external_assignment_update BEFORE UPDATE ON project_external_assignments FOR EACH ROW EXECUTE FUNCTION check_project_external_assignment_update();

            ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS project_id uuid REFERENCES projects(id);
            CREATE INDEX IF NOT EXISTS purchase_orders_project_idx ON purchase_orders (project_id) WHERE project_id IS NOT NULL;

            ALTER TABLE projects ADD COLUMN IF NOT EXISTS alert_hours_at timestamptz;
            ALTER TABLE projects ADD COLUMN IF NOT EXISTS alert_budget_at timestamptz;
        SQL);

        $tables = "ARRAY['".implode("', '", self::TABLES)."']";
        DB::unprepared(<<<SQL
            DO \$\$
            DECLARE t text;
            BEGIN
                FOREACH t IN ARRAY {$tables} LOOP
                    EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', t);
                    EXECUTE format('DROP POLICY IF EXISTS tenant_isolation ON %I', t);
                    EXECUTE format('CREATE POLICY tenant_isolation ON %I USING (tenant_id = app_tenant_id()) WITH CHECK (tenant_id = app_tenant_id())', t);
                    EXECUTE format('REVOKE ALL ON %I FROM erp_app', t);
                    EXECUTE format('GRANT SELECT, INSERT, UPDATE ON %I TO erp_app', t);
                    EXECUTE format('DROP TRIGGER IF EXISTS trg_%s_updated_at ON %I', t, t);
                    EXECUTE format('CREATE TRIGGER trg_%s_updated_at BEFORE UPDATE ON %I FOR EACH ROW EXECUTE FUNCTION set_updated_at()', t, t);
                END LOOP;
            END \$\$;
            -- La bitácora es de solo alta y lectura; del equipo se puede quitar a alguien.
            REVOKE UPDATE ON project_technical_logs FROM erp_app;
            GRANT DELETE ON project_members TO erp_app;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE projects DROP COLUMN IF EXISTS alert_budget_at;
            ALTER TABLE projects DROP COLUMN IF EXISTS alert_hours_at;
            DROP INDEX IF EXISTS purchase_orders_project_idx;
            ALTER TABLE purchase_orders DROP COLUMN IF EXISTS project_id;
            DROP TABLE IF EXISTS project_reports, project_change_requests, project_technical_logs, project_external_assignments,
                project_members, project_milestones, project_phases;
            DROP FUNCTION IF EXISTS check_project_milestone_update(), check_project_change_request_update(),
                check_project_report_update(), check_project_external_assignment_update();
        SQL);
    }
};
