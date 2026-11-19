<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Bolsas de horas (kit v1.5, D-39, RN-COM-19/20): horas prepagadas por contrato y servicio.
 *
 * - Una bolsa por contrato y servicio contratado (vigente o suspendida a la vez), con horas por
 *   periodo (mensual, trimestral o anual), tarifa de la hora extra, umbral de alerta y arrastre del
 *   saldo al periodo siguiente (con tope).
 * - Cada periodo lleva las horas incluidas, las arrastradas, las usadas y el exceso. Las horas
 *   aprobadas de las OT y los proyectos de ese contrato y servicio se descuentan del periodo abierto.
 * - Al cerrar el periodo, el exceso queda como evento facturable HOUR_BANK_OVERAGE (uno por periodo)
 *   y el saldo no usado pasa al siguiente si la bolsa lo permite.
 * - La base garantiza: horas y tarifa positivas, umbral entre 1 y 100 %, fechas coherentes, una
 *   bolsa abierta por contrato y servicio, un periodo por fecha de inicio, un periodo cerrado no se
 *   reabre ni cambia, y nada de esto se borra.
 * - Permisos hour_banks.* con la matriz del kit y alcance por rol (propio = del vendedor del
 *   contrato; sede = de la sede del contrato). Cuelga del módulo Contratos.
 *
 * Se ejecuta con el usuario dueño de las tablas (erp_user).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS hour_banks (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                code varchar(30) NOT NULL,
                contract_id uuid NOT NULL REFERENCES contracts(id),
                contracted_service_id uuid NOT NULL REFERENCES contracted_services(id),
                service_id uuid NOT NULL REFERENCES services(id),
                customer_id uuid NOT NULL REFERENCES customers(id),
                branch_id uuid REFERENCES branches(id) ON DELETE SET NULL,
                owner_user_id uuid REFERENCES users(id) ON DELETE SET NULL,
                hours_per_period numeric(10,2) NOT NULL,
                frequency varchar(10) NOT NULL DEFAULT 'MONTHLY',
                rollover varchar(12) NOT NULL DEFAULT 'NONE',
                max_rollover_hours numeric(10,2) NOT NULL DEFAULT 0,
                overage_rate numeric(14,2) NOT NULL,
                currency char(3) NOT NULL DEFAULT 'PEN',
                alert_pct numeric(5,2) NOT NULL DEFAULT 80,
                starts_on date NOT NULL,
                ends_on date,
                status varchar(10) NOT NULL DEFAULT 'ACTIVE',
                status_reason varchar(500),
                notes text,
                lock_version integer NOT NULL DEFAULT 0,
                created_by uuid REFERENCES users(id) ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT hour_banks_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT hour_banks_code_key UNIQUE (tenant_id, code),
                CONSTRAINT hour_banks_frequency_check CHECK (frequency IN ('MONTHLY', 'QUARTERLY', 'YEARLY')),
                CONSTRAINT hour_banks_rollover_check CHECK (rollover IN ('NONE', 'NEXT_PERIOD')),
                CONSTRAINT hour_banks_status_check CHECK (status IN ('ACTIVE', 'SUSPENDED', 'CLOSED')),
                CONSTRAINT hour_banks_currency_check CHECK (currency IN ('PEN', 'USD')),
                CONSTRAINT hour_banks_hours_check CHECK (hours_per_period > 0 AND max_rollover_hours >= 0 AND overage_rate > 0),
                CONSTRAINT hour_banks_alert_check CHECK (alert_pct >= 1 AND alert_pct <= 100),
                CONSTRAINT hour_banks_dates_check CHECK (ends_on IS NULL OR ends_on >= starts_on),
                CONSTRAINT hour_banks_rollover_cap_check CHECK (rollover = 'NEXT_PERIOD' OR max_rollover_hours = 0),
                CONSTRAINT hour_banks_reason_check CHECK (status = 'ACTIVE' OR btrim(coalesce(status_reason, '')) <> '')
            );
            -- Una sola bolsa abierta (vigente o suspendida) por servicio contratado.
            CREATE UNIQUE INDEX IF NOT EXISTS hour_banks_open_key ON hour_banks (tenant_id, contracted_service_id) WHERE status <> 'CLOSED';
            CREATE INDEX IF NOT EXISTS hour_banks_contract_idx ON hour_banks (tenant_id, contract_id, service_id);

            CREATE TABLE IF NOT EXISTS hour_bank_periods (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                hour_bank_id uuid NOT NULL,
                period varchar(10) NOT NULL,
                period_start date NOT NULL,
                period_end date NOT NULL,
                hours_included numeric(10,2) NOT NULL,
                hours_rolled_in numeric(10,2) NOT NULL DEFAULT 0,
                hours_used numeric(10,2) NOT NULL DEFAULT 0,
                overage_hours numeric(10,2) NOT NULL DEFAULT 0,
                hours_rolled_out numeric(10,2) NOT NULL DEFAULT 0,
                alert_sent_at timestamptz,
                status varchar(8) NOT NULL DEFAULT 'OPEN',
                closed_at timestamptz,
                closed_by uuid REFERENCES users(id) ON DELETE SET NULL,
                billable_event_id uuid REFERENCES billable_events(id) ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT hour_bank_periods_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT hour_bank_periods_start_key UNIQUE (hour_bank_id, period_start),
                CONSTRAINT fk_hour_bank_periods_bank FOREIGN KEY (tenant_id, hour_bank_id) REFERENCES hour_banks(tenant_id, id),
                CONSTRAINT hour_bank_periods_status_check CHECK (status IN ('OPEN', 'CLOSED')),
                CONSTRAINT hour_bank_periods_dates_check CHECK (period_end >= period_start),
                CONSTRAINT hour_bank_periods_hours_check CHECK (hours_included >= 0 AND hours_rolled_in >= 0 AND hours_used >= 0 AND overage_hours >= 0 AND hours_rolled_out >= 0),
                CONSTRAINT hour_bank_periods_closed_check CHECK (status = 'OPEN' OR closed_at IS NOT NULL)
            );
            CREATE INDEX IF NOT EXISTS hour_bank_periods_open_idx ON hour_bank_periods (tenant_id, status, period_end);

            -- Un periodo cerrado no se reabre ni cambia sus horas.
            CREATE OR REPLACE FUNCTION check_hour_bank_period_update() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.status = 'CLOSED' AND (NEW.status <> 'CLOSED' OR NEW.hours_used IS DISTINCT FROM OLD.hours_used
                    OR NEW.overage_hours IS DISTINCT FROM OLD.overage_hours OR NEW.hours_included IS DISTINCT FROM OLD.hours_included
                    OR NEW.hours_rolled_in IS DISTINCT FROM OLD.hours_rolled_in OR NEW.hours_rolled_out IS DISTINCT FROM OLD.hours_rolled_out) THEN
                    RAISE EXCEPTION 'Un periodo de bolsa cerrado no se modifica.' USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END $$;
            DROP TRIGGER IF EXISTS trg_hour_bank_period_update ON hour_bank_periods;
            CREATE TRIGGER trg_hour_bank_period_update BEFORE UPDATE ON hour_bank_periods FOR EACH ROW EXECUTE FUNCTION check_hour_bank_period_update();

            -- Una bolsa cerrada no vuelve a abrirse.
            CREATE OR REPLACE FUNCTION check_hour_bank_update() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.status = 'CLOSED' AND NEW.status <> 'CLOSED' THEN
                    RAISE EXCEPTION 'Una bolsa de horas cerrada no se reabre.' USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END $$;
            DROP TRIGGER IF EXISTS trg_hour_bank_update ON hour_banks;
            CREATE TRIGGER trg_hour_bank_update BEFORE UPDATE ON hour_banks FOR EACH ROW EXECUTE FUNCTION check_hour_bank_update();

            ALTER TABLE time_entries ADD COLUMN IF NOT EXISTS hour_bank_period_id uuid REFERENCES hour_bank_periods(id) ON DELETE SET NULL;
            CREATE INDEX IF NOT EXISTS time_entries_hour_bank_period_idx ON time_entries (hour_bank_period_id) WHERE hour_bank_period_id IS NOT NULL;

            ALTER TABLE billable_events DROP CONSTRAINT IF EXISTS billable_events_source_check;
            ALTER TABLE billable_events ADD CONSTRAINT billable_events_source_check
                CHECK (source_type IN ('WORK_ORDER', 'RECURRING_CYCLE', 'TIME_ENTRY', 'CONTRACT_MILESTONE', 'MANUAL', 'HOUR_BANK_OVERAGE'));

            DO $$
            DECLARE t text;
            BEGIN
                FOREACH t IN ARRAY ARRAY['hour_banks', 'hour_bank_periods'] LOOP
                    EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', t);
                    EXECUTE format('DROP POLICY IF EXISTS tenant_isolation ON %I', t);
                    EXECUTE format('CREATE POLICY tenant_isolation ON %I USING (tenant_id = app_tenant_id()) WITH CHECK (tenant_id = app_tenant_id())', t);
                    EXECUTE format('REVOKE ALL ON %I FROM erp_app', t);
                    EXECUTE format('GRANT SELECT, INSERT, UPDATE ON %I TO erp_app', t);
                    EXECUTE format('DROP TRIGGER IF EXISTS trg_%s_updated_at ON %I', t, t);
                    EXECUTE format('CREATE TRIGGER trg_%s_updated_at BEFORE UPDATE ON %I FOR EACH ROW EXECUTE FUNCTION set_updated_at()', t, t);
                END LOOP;
            END $$;

            UPDATE module_catalog SET permission_prefixes = permission_prefixes || '["hour_banks"]'::jsonb
            WHERE code = 'CONTRATOS' AND NOT (permission_prefixes ? 'hour_banks');

            ALTER TABLE role_scopes DROP CONSTRAINT IF EXISTS role_scopes_resource_check;
            ALTER TABLE role_scopes ADD CONSTRAINT role_scopes_resource_check
                CHECK (resource IN ('quotations', 'contracts', 'orders', 'portal', 'leads', 'opportunities', 'activities',
                                    'contracted_services', 'work_orders', 'projects', 'time_entries', 'cost_entries', 'agenda',
                                    'billing', 'receivables', 'payments', 'recurring', 'purchases', 'payables', 'budgets',
                                    'tickets', 'warranty', 'documents', 'imports', 'employees', 'leaves', 'hour_banks'));

            INSERT INTO permissions (code, name, description) VALUES
                ('hour_banks.view', 'Ver bolsas de horas', 'Ver las bolsas de horas, sus periodos y el consumo.'),
                ('hour_banks.create', 'Crear bolsas de horas', 'Crear bolsas de horas para un contrato y servicio.'),
                ('hour_banks.manage', 'Gestionar bolsas de horas', 'Editar bolsas de horas, suspenderlas, reactivarlas o cerrarlas.'),
                ('hour_banks.approve', 'Cerrar periodos de bolsas', 'Cerrar un periodo: factura el exceso y arrastra el saldo.'),
                ('hour_banks.export', 'Exportar bolsas de horas', 'Exportar la lista de bolsas y sus periodos.')
            ON CONFLICT (code) DO NOTHING;

            INSERT INTO role_permissions (role_id, permission_id)
            SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code LIKE 'hour_banks.%'
            WHERE r.tenant_id IS NOT NULL AND (r.is_system OR upper(r.code) = 'ADMIN')
            ON CONFLICT DO NOTHING;
        SQL);

        // Los roles base que ya existen reciben lo suyo de la matriz del kit (si la empresa tiene Contratos).
        $permissionIds = DB::table('permissions')->pluck('id', 'code');
        $tenants = DB::table('tenant_modules')->whereRaw("upper(module_code) = 'CONTRATOS'")->where('enabled', true)->pluck('tenant_id');
        foreach ($tenants as $tenantId) {
            $modules = DB::table('tenant_modules')->where('tenant_id', $tenantId)->where('enabled', true)->pluck('module_code')->all();
            foreach (array_keys(\App\Modules\Subscription\Support\BaseRoles::ROLES) as $code) {
                $role = DB::table('roles')->where('tenant_id', $tenantId)->where('code', $code)->first();
                if (! $role) {
                    continue;
                }
                $definition = \App\Modules\Subscription\Support\BaseRoles::definition($code, $modules);
                foreach ($definition['permissions'] as $permission) {
                    if (str_starts_with($permission, 'hour_banks.')) {
                        DB::table('role_permissions')->insertOrIgnore(['role_id' => $role->id, 'permission_id' => $permissionIds[$permission]]);
                    }
                }
                if (isset($definition['scopes']['hour_banks']) && ! DB::table('role_scopes')->where('role_id', $role->id)->where('resource', 'hour_banks')->exists()) {
                    DB::table('role_scopes')->insert(['role_id' => $role->id, 'tenant_id' => $tenantId, 'resource' => 'hour_banks', 'scope' => $definition['scopes']['hour_banks'], 'updated_at' => now()]);
                }
            }
        }
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DELETE FROM role_scopes WHERE resource = 'hour_banks';
            ALTER TABLE role_scopes DROP CONSTRAINT IF EXISTS role_scopes_resource_check;
            ALTER TABLE role_scopes ADD CONSTRAINT role_scopes_resource_check
                CHECK (resource IN ('quotations', 'contracts', 'orders', 'portal', 'leads', 'opportunities', 'activities',
                                    'contracted_services', 'work_orders', 'projects', 'time_entries', 'cost_entries', 'agenda',
                                    'billing', 'receivables', 'payments', 'recurring', 'purchases', 'payables', 'budgets',
                                    'tickets', 'warranty', 'documents', 'imports', 'employees', 'leaves'));
            DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE code LIKE 'hour_banks.%');
            DELETE FROM permissions WHERE code LIKE 'hour_banks.%';
            UPDATE module_catalog SET permission_prefixes = permission_prefixes - 'hour_banks' WHERE code = 'CONTRATOS';
            ALTER TABLE billable_events DROP CONSTRAINT IF EXISTS billable_events_source_check;
            ALTER TABLE billable_events ADD CONSTRAINT billable_events_source_check
                CHECK (source_type IN ('WORK_ORDER', 'RECURRING_CYCLE', 'TIME_ENTRY', 'CONTRACT_MILESTONE', 'MANUAL'));
            DROP INDEX IF EXISTS time_entries_hour_bank_period_idx;
            ALTER TABLE time_entries DROP COLUMN IF EXISTS hour_bank_period_id;
            DROP TABLE IF EXISTS hour_bank_periods, hour_banks;
            DROP FUNCTION IF EXISTS check_hour_bank_period_update(), check_hour_bank_update();
        SQL);
    }
};
