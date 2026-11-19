<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Activos fijos (kit v1.4/v1.5: D-22, D-36, RN-AST-01/02, P-AST-01, HU-JOB-DEPRECIATION).
 *
 * - Módulo ACTIVOS en el catálogo (Finanzas), incluido en Profesional y Enterprise y encendido en
 *   las empresas con esos planes vigentes.
 * - ast_assets: el activo con su custodio, sede, centro de costo, comprobante de origen y cuenta 33.
 *   Valores en soles (la moneda de la contabilidad). Estados: En uso ⇄ En reparación → Depreciado
 *   (automático al llegar al residual) → Dado de baja (con tipo, motivo y monto). Un activo dado de
 *   baja no cambia más.
 * - ast_depreciation_lines: una línea por activo y mes, solo alta (RN-AST-01). La base comprueba que
 *   los meses vayan en orden, que el acumulado cuadre y que nunca baje del residual; y lleva el
 *   acumulado del activo.
 * - ast_depreciation_runs: cada corrida de un mes, con su asiento en el libro diario.
 * - ast_custody_moves: historial de custodia y traslados (solo alta).
 * - ast_maintenances: mantenimientos preventivos y correctivos, con la próxima fecha.
 * - Plan de cuentas: 33, 39, 68, 655 y 756 (y 1653 para la venta de un activo) en las empresas que
 *   ya tienen plan; las nuevas nacen con ellas (Chart::PCGE). Orígenes nuevos de asiento: ASSET,
 *   DEPRECIATION y ASSET_DISPOSAL.
 * - Permisos assets.* (ver, registrar, gestionar, dar de baja, exportar) con alcance por rol.
 *
 * Se ejecuta con el usuario dueño de las tablas (erp_user).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- 1. Módulo y planes.
            INSERT INTO module_catalog (code, name, description, category, is_core, active, display_order, permission_prefixes)
            VALUES ('ACTIVOS', 'Activos fijos', 'Equipos, vehículos y mobiliario con su custodio y mantenimientos; depreciación mensual con su asiento contable y baja de activos.', 'FINANZAS', false, true, 18, '["assets"]')
            ON CONFLICT (code) DO NOTHING;

            UPDATE saas_plans SET modules = modules || '{"ACTIVOS": true}'::jsonb, updated_at = now()
            WHERE code IN ('PRO', 'ENTERPRISE') AND NOT (modules ? 'ACTIVOS');

            INSERT INTO tenant_modules (tenant_id, module_code, enabled, activated_at, configuration, created_at, updated_at)
            SELECT DISTINCT s.tenant_id, 'ACTIVOS', true, now(), '{}'::jsonb, now(), now()
            FROM tenant_subscriptions s JOIN saas_plans p ON p.id = s.plan_id
            WHERE s.status = 'ACTIVE' AND p.code IN ('PRO', 'ENTERPRISE')
              AND NOT EXISTS (SELECT 1 FROM tenant_modules m WHERE m.tenant_id = s.tenant_id AND upper(m.module_code) = 'ACTIVOS');

            -- 2. Activos.
            CREATE TABLE IF NOT EXISTS ast_assets (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                code varchar(30) NOT NULL,
                name varchar(200) NOT NULL,
                category varchar(12) NOT NULL,
                description text,
                serial_number varchar(100),
                brand varchar(100),
                model varchar(100),
                acquisition_date date NOT NULL,
                in_service_date date NOT NULL,
                acquisition_cost numeric(14,2) NOT NULL,
                salvage_value numeric(14,2) NOT NULL DEFAULT 0,
                useful_life_months integer NOT NULL,
                method varchar(20) NOT NULL DEFAULT 'STRAIGHT_LINE',
                tax_rate_pct numeric(6,2),
                currency char(3) NOT NULL DEFAULT 'PEN',
                account_code varchar(20) NOT NULL,
                -- Lo depreciado antes de registrarlo aquí (activos importados) y desde qué mes deprecia el sistema.
                opening_accumulated numeric(14,2) NOT NULL DEFAULT 0,
                depreciation_from char(7) NOT NULL,
                accumulated_depreciation numeric(14,2) NOT NULL DEFAULT 0,
                last_depreciated_period char(7),
                location varchar(200),
                branch_id uuid REFERENCES branches(id) ON DELETE SET NULL,
                custodian_user_id uuid REFERENCES users(id) ON DELETE SET NULL,
                cost_center_id uuid REFERENCES cost_centers(id),
                supplier_id uuid REFERENCES suppliers(id),
                supplier_invoice_id uuid REFERENCES supplier_invoices(id),
                status varchar(20) NOT NULL DEFAULT 'ACTIVE',
                status_reason varchar(500),
                next_maintenance_on date,
                disposed_on date,
                disposal_type varchar(12),
                disposal_amount numeric(14,2),
                disposal_reason varchar(1000),
                disposed_by uuid REFERENCES users(id) ON DELETE SET NULL,
                notes text,
                lock_version integer NOT NULL DEFAULT 0,
                created_by uuid REFERENCES users(id) ON DELETE SET NULL,
                updated_by uuid REFERENCES users(id) ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT ast_assets_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT ast_assets_code_key UNIQUE (tenant_id, code),
                CONSTRAINT ast_assets_name_check CHECK (btrim(name) <> ''),
                CONSTRAINT ast_assets_category_check CHECK (category IN ('COMPUTO', 'VEHICULO', 'MOBILIARIO', 'MAQUINARIA', 'HERRAMIENTA', 'OTRO')),
                CONSTRAINT ast_assets_method_check CHECK (method IN ('STRAIGHT_LINE', 'DECLINING_BALANCE')),
                CONSTRAINT ast_assets_currency_check CHECK (currency = 'PEN'),
                CONSTRAINT ast_assets_status_check CHECK (status IN ('ACTIVE', 'IN_REPAIR', 'FULLY_DEPRECIATED', 'DISPOSED')),
                CONSTRAINT ast_assets_cost_check CHECK (acquisition_cost > 0),
                CONSTRAINT ast_assets_salvage_check CHECK (salvage_value >= 0 AND salvage_value < acquisition_cost),
                CONSTRAINT ast_assets_life_check CHECK (useful_life_months BETWEEN 1 AND 1200),
                CONSTRAINT ast_assets_dates_check CHECK (in_service_date >= acquisition_date),
                CONSTRAINT ast_assets_account_check CHECK (account_code ~ '^33[0-9]{0,8}$'),
                CONSTRAINT ast_assets_period_check CHECK (depreciation_from ~ '^[0-9]{4}-(0[1-9]|1[0-2])$'
                    AND (last_depreciated_period IS NULL OR last_depreciated_period ~ '^[0-9]{4}-(0[1-9]|1[0-2])$')),
                CONSTRAINT ast_assets_from_check CHECK (depreciation_from >= to_char(in_service_date, 'YYYY-MM')),
                -- RN-AST-01: nunca baja del valor residual.
                CONSTRAINT ast_assets_accumulated_check CHECK (opening_accumulated >= 0 AND accumulated_depreciation >= opening_accumulated
                    AND accumulated_depreciation <= acquisition_cost - salvage_value),
                CONSTRAINT ast_assets_disposal_check CHECK (
                    (status = 'DISPOSED') = (disposed_on IS NOT NULL)
                    AND (status <> 'DISPOSED' OR (disposal_type IN ('SALE', 'CASUALTY', 'OBSOLESCENCE', 'DONATION', 'THEFT')
                        AND btrim(coalesce(disposal_reason, '')) <> '' AND disposal_amount >= 0 AND (disposal_type = 'SALE' OR disposal_amount = 0)))),
                CONSTRAINT ast_assets_fully_check CHECK (status <> 'FULLY_DEPRECIATED' OR accumulated_depreciation = acquisition_cost - salvage_value)
            );
            CREATE INDEX IF NOT EXISTS ast_assets_status_idx ON ast_assets (tenant_id, status);
            CREATE INDEX IF NOT EXISTS ast_assets_custodian_idx ON ast_assets (tenant_id, custodian_user_id);
            CREATE INDEX IF NOT EXISTS ast_assets_invoice_idx ON ast_assets (tenant_id, supplier_invoice_id);

            -- 3. Corridas de depreciación (una por mes y vez que se corre) con su asiento.
            CREATE TABLE IF NOT EXISTS ast_depreciation_runs (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                period char(7) NOT NULL,
                origin varchar(10) NOT NULL DEFAULT 'MANUAL',
                assets_count integer NOT NULL DEFAULT 0,
                total_amount numeric(14,2) NOT NULL DEFAULT 0,
                journal_entry_id uuid,
                created_by uuid REFERENCES users(id) ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT ast_depreciation_runs_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT ast_depreciation_runs_period_check CHECK (period ~ '^[0-9]{4}-(0[1-9]|1[0-2])$'),
                CONSTRAINT ast_depreciation_runs_origin_check CHECK (origin IN ('MANUAL', 'SCHEDULE', 'DISPOSAL')),
                CONSTRAINT ast_depreciation_runs_totals_check CHECK (assets_count >= 0 AND total_amount >= 0)
            );
            CREATE INDEX IF NOT EXISTS ast_depreciation_runs_period_idx ON ast_depreciation_runs (tenant_id, period);

            -- 4. Líneas de depreciación: una por activo y mes (RN-AST-01), solo alta.
            CREATE TABLE IF NOT EXISTS ast_depreciation_lines (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                asset_id uuid NOT NULL,
                run_id uuid NOT NULL,
                period char(7) NOT NULL,
                amount numeric(14,2) NOT NULL,
                accumulated_after numeric(14,2) NOT NULL,
                book_value_after numeric(14,2) NOT NULL,
                cost_center_id uuid REFERENCES cost_centers(id),
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT ast_depreciation_lines_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT fk_ast_depreciation_lines_asset FOREIGN KEY (tenant_id, asset_id) REFERENCES ast_assets(tenant_id, id),
                CONSTRAINT fk_ast_depreciation_lines_run FOREIGN KEY (tenant_id, run_id) REFERENCES ast_depreciation_runs(tenant_id, id),
                CONSTRAINT ast_depreciation_lines_period_key UNIQUE (tenant_id, asset_id, period),
                CONSTRAINT ast_depreciation_lines_period_check CHECK (period ~ '^[0-9]{4}-(0[1-9]|1[0-2])$'),
                CONSTRAINT ast_depreciation_lines_amount_check CHECK (amount > 0 AND book_value_after >= 0)
            );
            CREATE INDEX IF NOT EXISTS ast_depreciation_lines_run_idx ON ast_depreciation_lines (tenant_id, run_id);

            -- Cada línea cae en el mes siguiente al último, cuadra con el acumulado y nunca baja del
            -- residual; la base lleva el acumulado del activo y lo deja Depreciado al llegar al residual.
            CREATE OR REPLACE FUNCTION apply_ast_depreciation_line() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE a ast_assets%ROWTYPE;
            BEGIN
                SELECT * INTO a FROM ast_assets WHERE id = NEW.asset_id AND tenant_id = NEW.tenant_id FOR UPDATE;
                IF a.status = 'DISPOSED' THEN
                    RAISE EXCEPTION 'Un activo dado de baja no se deprecia.' USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.period < a.depreciation_from OR (a.last_depreciated_period IS NOT NULL AND NEW.period <= a.last_depreciated_period) THEN
                    RAISE EXCEPTION 'La depreciación de % ya está registrada o es anterior al inicio del activo.', NEW.period USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.accumulated_after <> a.accumulated_depreciation + NEW.amount
                    OR NEW.book_value_after <> a.acquisition_cost - NEW.accumulated_after
                    OR NEW.book_value_after < a.salvage_value THEN
                    RAISE EXCEPTION 'La depreciación no cuadra con el acumulado o baja del valor residual.' USING ERRCODE = 'check_violation';
                END IF;
                UPDATE ast_assets SET accumulated_depreciation = NEW.accumulated_after, last_depreciated_period = NEW.period,
                    status = CASE WHEN NEW.book_value_after = a.salvage_value AND a.status = 'ACTIVE' THEN 'FULLY_DEPRECIATED' ELSE a.status END,
                    updated_at = now()
                WHERE id = a.id;
                RETURN NEW;
            END $$;
            DROP TRIGGER IF EXISTS trg_ast_depreciation_line ON ast_depreciation_lines;
            CREATE TRIGGER trg_ast_depreciation_line BEFORE INSERT ON ast_depreciation_lines FOR EACH ROW EXECUTE FUNCTION apply_ast_depreciation_line();

            -- Un activo dado de baja no cambia; con depreciación registrada, su base (costo, fecha de uso,
            -- acumulado inicial e inicio) no cambia; el acumulado solo lo mueven las líneas.
            CREATE OR REPLACE FUNCTION check_ast_asset_update() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                -- La versión del registro (ediciones simultáneas) sube con cada petición: eso no es un cambio.
                IF OLD.status = 'DISPOSED' AND (to_jsonb(NEW) - 'lock_version' - 'updated_at') <> (to_jsonb(OLD) - 'lock_version' - 'updated_at') THEN
                    RAISE EXCEPTION 'Un activo dado de baja no cambia.' USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.last_depreciated_period IS NOT NULL AND (NEW.acquisition_cost IS DISTINCT FROM OLD.acquisition_cost
                    OR NEW.in_service_date IS DISTINCT FROM OLD.in_service_date OR NEW.opening_accumulated IS DISTINCT FROM OLD.opening_accumulated
                    OR NEW.depreciation_from IS DISTINCT FROM OLD.depreciation_from) THEN
                    RAISE EXCEPTION 'Con depreciación registrada, el costo, la fecha de uso y el acumulado inicial no cambian.' USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.last_depreciated_period IS DISTINCT FROM OLD.last_depreciated_period AND pg_trigger_depth() < 2 THEN
                    RAISE EXCEPTION 'El acumulado de depreciación solo cambia con la depreciación mensual.' USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.accumulated_depreciation IS DISTINCT FROM OLD.accumulated_depreciation AND pg_trigger_depth() < 2
                    AND NOT (OLD.last_depreciated_period IS NULL AND NEW.accumulated_depreciation = NEW.opening_accumulated) THEN
                    RAISE EXCEPTION 'El acumulado de depreciación solo cambia con la depreciación mensual.' USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END $$;
            DROP TRIGGER IF EXISTS trg_ast_asset_update ON ast_assets;
            CREATE TRIGGER trg_ast_asset_update BEFORE UPDATE ON ast_assets FOR EACH ROW EXECUTE FUNCTION check_ast_asset_update();

            -- 5. Custodia y traslados (historial, solo alta).
            CREATE TABLE IF NOT EXISTS ast_custody_moves (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                asset_id uuid NOT NULL,
                moved_on date NOT NULL,
                from_user_id uuid REFERENCES users(id) ON DELETE SET NULL,
                to_user_id uuid REFERENCES users(id) ON DELETE SET NULL,
                from_location varchar(200),
                to_location varchar(200),
                from_branch_id uuid REFERENCES branches(id) ON DELETE SET NULL,
                to_branch_id uuid REFERENCES branches(id) ON DELETE SET NULL,
                reason varchar(500),
                created_by uuid REFERENCES users(id) ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT ast_custody_moves_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT fk_ast_custody_moves_asset FOREIGN KEY (tenant_id, asset_id) REFERENCES ast_assets(tenant_id, id)
            );
            CREATE INDEX IF NOT EXISTS ast_custody_moves_asset_idx ON ast_custody_moves (tenant_id, asset_id, moved_on);

            -- 6. Mantenimientos.
            CREATE TABLE IF NOT EXISTS ast_maintenances (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                asset_id uuid NOT NULL,
                performed_on date NOT NULL,
                kind varchar(12) NOT NULL,
                description varchar(1000) NOT NULL,
                supplier_id uuid REFERENCES suppliers(id),
                cost numeric(14,2) NOT NULL DEFAULT 0,
                next_due_on date,
                created_by uuid REFERENCES users(id) ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT ast_maintenances_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT fk_ast_maintenances_asset FOREIGN KEY (tenant_id, asset_id) REFERENCES ast_assets(tenant_id, id),
                CONSTRAINT ast_maintenances_kind_check CHECK (kind IN ('PREVENTIVE', 'CORRECTIVE')),
                CONSTRAINT ast_maintenances_description_check CHECK (btrim(description) <> ''),
                CONSTRAINT ast_maintenances_cost_check CHECK (cost >= 0),
                CONSTRAINT ast_maintenances_next_check CHECK (next_due_on IS NULL OR next_due_on > performed_on)
            );
            CREATE INDEX IF NOT EXISTS ast_maintenances_asset_idx ON ast_maintenances (tenant_id, asset_id, performed_on);

            -- 7. Aislamiento por empresa y permisos de la app.
            DO $$
            DECLARE t text;
            BEGIN
                FOREACH t IN ARRAY ARRAY['ast_assets', 'ast_depreciation_runs', 'ast_depreciation_lines', 'ast_custody_moves', 'ast_maintenances'] LOOP
                    EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', t);
                    EXECUTE format('DROP POLICY IF EXISTS tenant_isolation ON %I', t);
                    EXECUTE format('CREATE POLICY tenant_isolation ON %I USING (tenant_id = app_tenant_id()) WITH CHECK (tenant_id = app_tenant_id())', t);
                    EXECUTE format('REVOKE ALL ON %I FROM erp_app', t);
                    EXECUTE format('GRANT SELECT, INSERT ON %I TO erp_app', t);
                END LOOP;
            END $$;
            -- El activo, el asiento de la corrida y un mantenimiento se actualizan; la depreciación y la custodia no.
            GRANT UPDATE ON ast_assets, ast_depreciation_runs, ast_maintenances TO erp_app;
            DROP TRIGGER IF EXISTS trg_ast_assets_updated_at ON ast_assets;
            DROP TRIGGER IF EXISTS trg_ast_depreciation_runs_updated_at ON ast_depreciation_runs;
            DROP TRIGGER IF EXISTS trg_ast_maintenances_updated_at ON ast_maintenances;
            CREATE TRIGGER trg_ast_assets_updated_at BEFORE UPDATE ON ast_assets FOR EACH ROW EXECUTE FUNCTION set_updated_at();
            CREATE TRIGGER trg_ast_depreciation_runs_updated_at BEFORE UPDATE ON ast_depreciation_runs FOR EACH ROW EXECUTE FUNCTION set_updated_at();
            CREATE TRIGGER trg_ast_maintenances_updated_at BEFORE UPDATE ON ast_maintenances FOR EACH ROW EXECUTE FUNCTION set_updated_at();

            -- 8. Plan de cuentas: las cuentas de activos en las empresas que ya tienen plan.
            INSERT INTO acc_accounts (tenant_id, code, name, account_type, nature, postable, parent_code, active, is_system)
            SELECT t.tenant_id, v.code, v.name, v.account_type, v.nature, v.postable, v.parent_code, true, true
            FROM (SELECT DISTINCT tenant_id FROM acc_accounts) t
            CROSS JOIN (VALUES
                ('1653', 'Venta de activo inmovilizado – por cobrar', 'ASSET', 'D', true, '16'),
                ('33', 'Propiedad, planta y equipo', 'ASSET', 'D', false, NULL),
                ('3331', 'Maquinarias y equipos de explotación', 'ASSET', 'D', true, '33'),
                ('3341', 'Vehículos motorizados', 'ASSET', 'D', true, '33'),
                ('3351', 'Muebles y enseres', 'ASSET', 'D', true, '33'),
                ('3361', 'Equipo para procesamiento de información (cómputo)', 'ASSET', 'D', true, '33'),
                ('3369', 'Otros equipos', 'ASSET', 'D', true, '33'),
                ('3371', 'Herramientas', 'ASSET', 'D', true, '33'),
                ('39', 'Depreciación, amortización y agotamiento acumulados', 'ASSET', 'C', false, NULL),
                ('3913', 'Depreciación acumulada – Propiedad, planta y equipo (costo)', 'ASSET', 'C', true, '39'),
                ('6551', 'Costo neto de enajenación de activos inmovilizados', 'EXPENSE', 'D', true, '65'),
                ('68', 'Valuación y deterioro de activos y provisiones', 'EXPENSE', 'D', false, NULL),
                ('6814', 'Depreciación de propiedad, planta y equipo – costo', 'EXPENSE', 'D', true, '68'),
                ('75', 'Otros ingresos de gestión', 'INCOME', 'C', false, NULL),
                ('7561', 'Enajenación de activos inmovilizados', 'INCOME', 'C', true, '75')
            ) AS v(code, name, account_type, nature, postable, parent_code)
            ON CONFLICT DO NOTHING;

            -- 9. Orígenes de asiento nuevos: reclasificación al activo, depreciación y baja.
            ALTER TABLE acc_journal_entries DROP CONSTRAINT IF EXISTS acc_journal_entries_source_check;
            ALTER TABLE acc_journal_entries ADD CONSTRAINT acc_journal_entries_source_check CHECK (source_type IN (
                'MANUAL', 'REVERSAL', 'OPENING', 'INVOICE', 'PAYMENT', 'REFUND', 'WITHHOLDING', 'FX', 'SUPPLIER_INVOICE', 'SUPPLIER_PAYMENT',
                'CASH_EXPENSE', 'BANK_FEE', 'UNIDENTIFIED', 'TRANSFER', 'YEAR_CLOSE', 'IMPORT', 'ASSET', 'DEPRECIATION', 'ASSET_DISPOSAL'));

            -- 10. Alcance por rol y permisos.
            ALTER TABLE role_scopes DROP CONSTRAINT IF EXISTS role_scopes_resource_check;
            ALTER TABLE role_scopes ADD CONSTRAINT role_scopes_resource_check
                CHECK (resource IN ('quotations', 'contracts', 'orders', 'portal', 'leads', 'opportunities', 'activities',
                                    'contracted_services', 'work_orders', 'projects', 'time_entries', 'cost_entries', 'agenda',
                                    'billing', 'receivables', 'payments', 'recurring', 'purchases', 'payables', 'budgets',
                                    'tickets', 'warranty', 'documents', 'imports', 'employees', 'leaves', 'hour_banks', 'assets'));

            INSERT INTO permissions (code, name, description) VALUES
                ('assets.view', 'Ver activos fijos', 'Ver los activos fijos, su depreciación, custodia y mantenimientos.'),
                ('assets.create', 'Registrar activos fijos', 'Registrar activos fijos (también desde un comprobante de proveedor) e importarlos.'),
                ('assets.manage', 'Gestionar activos fijos', 'Editar activos, trasladarlos, registrar mantenimientos, enviarlos a reparación y correr la depreciación.'),
                ('assets.approve', 'Dar de baja activos fijos', 'Dar de baja un activo por venta, siniestro, obsolescencia, donación o robo.'),
                ('assets.export', 'Exportar activos fijos', 'Exportar la lista de activos, su cuadro de depreciación y sus mantenimientos.')
            ON CONFLICT (code) DO NOTHING;

            INSERT INTO role_permissions (role_id, permission_id)
            SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code LIKE 'assets.%'
            WHERE r.tenant_id IS NOT NULL AND (r.is_system OR upper(r.code) = 'ADMIN')
            ON CONFLICT DO NOTHING;
        SQL);

        // Los roles base que ya existen reciben lo suyo de la matriz del kit (solo si la empresa tiene Activos).
        $permissionIds = DB::table('permissions')->pluck('id', 'code');
        $tenants = DB::table('tenant_modules')->whereRaw("upper(module_code) = 'ACTIVOS'")->where('enabled', true)->pluck('tenant_id');
        foreach ($tenants as $tenantId) {
            $modules = DB::table('tenant_modules')->where('tenant_id', $tenantId)->where('enabled', true)->pluck('module_code')->all();
            foreach (array_keys(\App\Modules\Subscription\Support\BaseRoles::ROLES) as $code) {
                $role = DB::table('roles')->where('tenant_id', $tenantId)->where('code', $code)->first();
                if (! $role) {
                    continue;
                }
                $definition = \App\Modules\Subscription\Support\BaseRoles::definition($code, $modules);
                foreach ($definition['permissions'] as $permission) {
                    if (str_starts_with($permission, 'assets.')) {
                        DB::table('role_permissions')->insertOrIgnore(['role_id' => $role->id, 'permission_id' => $permissionIds[$permission]]);
                    }
                }
                if (isset($definition['scopes']['assets']) && ! DB::table('role_scopes')->where('role_id', $role->id)->where('resource', 'assets')->exists()) {
                    DB::table('role_scopes')->insert(['role_id' => $role->id, 'tenant_id' => $tenantId, 'resource' => 'assets', 'scope' => $definition['scopes']['assets'], 'updated_at' => now()]);
                }
            }
        }
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DELETE FROM role_scopes WHERE resource = 'assets';
            DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE code LIKE 'assets.%');
            DELETE FROM permissions WHERE code LIKE 'assets.%';
            ALTER TABLE role_scopes DROP CONSTRAINT IF EXISTS role_scopes_resource_check;
            ALTER TABLE role_scopes ADD CONSTRAINT role_scopes_resource_check
                CHECK (resource IN ('quotations', 'contracts', 'orders', 'portal', 'leads', 'opportunities', 'activities',
                                    'contracted_services', 'work_orders', 'projects', 'time_entries', 'cost_entries', 'agenda',
                                    'billing', 'receivables', 'payments', 'recurring', 'purchases', 'payables', 'budgets',
                                    'tickets', 'warranty', 'documents', 'imports', 'employees', 'leaves', 'hour_banks'));
            DROP TABLE IF EXISTS ast_maintenances, ast_custody_moves, ast_depreciation_lines, ast_depreciation_runs, ast_assets;
            DROP FUNCTION IF EXISTS apply_ast_depreciation_line(), check_ast_asset_update();
            DELETE FROM tenant_modules WHERE upper(module_code) = 'ACTIVOS';
            UPDATE saas_plans SET modules = modules - 'ACTIVOS' WHERE code IN ('PRO', 'ENTERPRISE');
            DELETE FROM module_catalog WHERE code = 'ACTIVOS';
        SQL);
    }
};
