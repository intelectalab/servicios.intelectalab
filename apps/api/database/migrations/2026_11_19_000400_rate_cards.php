<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tarifarios (kit v1.4, D-34, RN-COM-16, P-COM-09): precios por servicio, generales o de un cliente.
 *
 * - Borrador → Vigente → Vencido. Las líneas solo cambian en borrador; para cambiar precios vigentes
 *   se crea una versión nueva (copia en borrador) y se activa (la anterior vence ese día).
 * - Nunca dos tarifarios vigentes que se crucen en fechas para el mismo cliente (o generales) y moneda
 *   (lo garantiza la base).
 * - El contrato puede llevar su tarifario. Precio de una línea: tarifario del contrato vigente del
 *   cliente > tarifario del cliente > tarifario general > catálogo. La línea de la cotización
 *   guarda de dónde salió su precio.
 * - Permisos rate_cards.* (ver, crear, gestionar, exportar) en el módulo Servicios.
 *
 * Se ejecuta con el usuario dueño de las tablas (erp_user).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS rate_cards (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                code varchar(30) NOT NULL,
                name varchar(150) NOT NULL,
                customer_id uuid REFERENCES customers(id),
                currency char(3) NOT NULL DEFAULT 'PEN',
                valid_from date NOT NULL,
                valid_to date,
                status varchar(8) NOT NULL DEFAULT 'DRAFT',
                notes text,
                previous_id uuid REFERENCES rate_cards(id),
                activated_by uuid REFERENCES users(id) ON DELETE SET NULL,
                activated_at timestamptz,
                expired_reason varchar(500),
                lock_version integer NOT NULL DEFAULT 0,
                created_by uuid REFERENCES users(id) ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT rate_cards_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT rate_cards_code_key UNIQUE (tenant_id, code),
                CONSTRAINT rate_cards_status_check CHECK (status IN ('DRAFT', 'ACTIVE', 'EXPIRED')),
                CONSTRAINT rate_cards_currency_check CHECK (currency IN ('PEN', 'USD')),
                CONSTRAINT rate_cards_dates_check CHECK (valid_to IS NULL OR valid_to >= valid_from),
                CONSTRAINT rate_cards_name_check CHECK (btrim(name) <> ''),
                CONSTRAINT rate_cards_active_check CHECK (status = 'DRAFT' OR activated_at IS NOT NULL),
                -- Nunca dos vigentes que se crucen para el mismo cliente (o generales) y moneda.
                CONSTRAINT rate_cards_no_overlap EXCLUDE USING gist (
                    tenant_id WITH =,
                    (coalesce(customer_id, '00000000-0000-0000-0000-000000000000'::uuid)) WITH =,
                    currency WITH =,
                    daterange(valid_from, coalesce(valid_to, 'infinity'::date), '[]') WITH &&
                ) WHERE (status = 'ACTIVE')
            );
            CREATE INDEX IF NOT EXISTS rate_cards_customer_idx ON rate_cards (tenant_id, customer_id, status);

            CREATE TABLE IF NOT EXISTS rate_card_lines (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                rate_card_id uuid NOT NULL,
                service_id uuid NOT NULL REFERENCES services(id),
                unit_price numeric(14,2) NOT NULL,
                min_quantity numeric(14,3),
                notes varchar(500),
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT rate_card_lines_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT fk_rate_card_lines_card FOREIGN KEY (tenant_id, rate_card_id) REFERENCES rate_cards(tenant_id, id),
                CONSTRAINT rate_card_lines_service_key UNIQUE (rate_card_id, service_id),
                CONSTRAINT rate_card_lines_price_check CHECK (unit_price > 0 AND (min_quantity IS NULL OR min_quantity > 0))
            );

            -- Las líneas solo cambian mientras el tarifario está en borrador.
            CREATE OR REPLACE FUNCTION check_rate_card_line_change() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE card_status text;
            BEGIN
                SELECT status INTO card_status FROM rate_cards WHERE id = COALESCE(NEW.rate_card_id, OLD.rate_card_id);
                IF card_status IS DISTINCT FROM 'DRAFT' THEN
                    RAISE EXCEPTION 'Las líneas de un tarifario vigente o vencido no cambian: crea una versión nueva.' USING ERRCODE = 'check_violation';
                END IF;
                RETURN COALESCE(NEW, OLD);
            END $$;
            DROP TRIGGER IF EXISTS trg_rate_card_line_change ON rate_card_lines;
            CREATE TRIGGER trg_rate_card_line_change BEFORE INSERT OR UPDATE OR DELETE ON rate_card_lines FOR EACH ROW EXECUTE FUNCTION check_rate_card_line_change();

            -- Vigente no vuelve a borrador; vencido no vuelve.
            CREATE OR REPLACE FUNCTION check_rate_card_update() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF (OLD.status = 'ACTIVE' AND NEW.status = 'DRAFT') OR (OLD.status = 'EXPIRED' AND NEW.status <> 'EXPIRED') THEN
                    RAISE EXCEPTION 'Un tarifario vigente no vuelve a borrador y uno vencido no se reactiva.' USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.status <> 'DRAFT' AND (NEW.customer_id IS DISTINCT FROM OLD.customer_id OR NEW.currency IS DISTINCT FROM OLD.currency
                    OR NEW.valid_from IS DISTINCT FROM OLD.valid_from) THEN
                    RAISE EXCEPTION 'El cliente, la moneda y el inicio de un tarifario vigente no cambian.' USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END $$;
            DROP TRIGGER IF EXISTS trg_rate_card_update ON rate_cards;
            CREATE TRIGGER trg_rate_card_update BEFORE UPDATE ON rate_cards FOR EACH ROW EXECUTE FUNCTION check_rate_card_update();

            ALTER TABLE contracts ADD COLUMN IF NOT EXISTS rate_card_id uuid REFERENCES rate_cards(id);
            ALTER TABLE quotation_items ADD COLUMN IF NOT EXISTS price_source varchar(10);
            ALTER TABLE quotation_items ADD COLUMN IF NOT EXISTS rate_card_id uuid REFERENCES rate_cards(id) ON DELETE SET NULL;
            ALTER TABLE quotation_items DROP CONSTRAINT IF EXISTS quotation_items_price_source_check;
            ALTER TABLE quotation_items ADD CONSTRAINT quotation_items_price_source_check
                CHECK (price_source IS NULL OR price_source IN ('CONTRACT', 'CUSTOMER', 'GENERAL', 'CATALOG', 'MANUAL'));

            DO $$
            DECLARE t text;
            BEGIN
                FOREACH t IN ARRAY ARRAY['rate_cards', 'rate_card_lines'] LOOP
                    EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', t);
                    EXECUTE format('DROP POLICY IF EXISTS tenant_isolation ON %I', t);
                    EXECUTE format('CREATE POLICY tenant_isolation ON %I USING (tenant_id = app_tenant_id()) WITH CHECK (tenant_id = app_tenant_id())', t);
                    EXECUTE format('REVOKE ALL ON %I FROM erp_app', t);
                    EXECUTE format('GRANT SELECT, INSERT, UPDATE ON %I TO erp_app', t);
                    EXECUTE format('DROP TRIGGER IF EXISTS trg_%s_updated_at ON %I', t, t);
                    EXECUTE format('CREATE TRIGGER trg_%s_updated_at BEFORE UPDATE ON %I FOR EACH ROW EXECUTE FUNCTION set_updated_at()', t, t);
                END LOOP;
            END $$;
            -- Una línea de un borrador se puede quitar (el disparador lo impide fuera del borrador).
            GRANT DELETE ON rate_card_lines TO erp_app;

            UPDATE module_catalog SET permission_prefixes = permission_prefixes || '["rate_cards"]'::jsonb
            WHERE code = 'SERVICIOS' AND NOT (permission_prefixes ? 'rate_cards');

            INSERT INTO permissions (code, name, description) VALUES
                ('rate_cards.view', 'Ver tarifarios', 'Ver los tarifarios, sus precios y el simulador.'),
                ('rate_cards.create', 'Crear tarifarios', 'Crear tarifarios en borrador y editar sus líneas.'),
                ('rate_cards.manage', 'Gestionar tarifarios', 'Activar, versionar y dar de baja tarifarios.'),
                ('rate_cards.export', 'Exportar tarifarios', 'Exportar la lista de tarifarios y sus líneas.')
            ON CONFLICT (code) DO NOTHING;

            INSERT INTO role_permissions (role_id, permission_id)
            SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code LIKE 'rate_cards.%'
            WHERE r.tenant_id IS NOT NULL AND (r.is_system OR upper(r.code) = 'ADMIN')
            ON CONFLICT DO NOTHING;
        SQL);

        // Los roles base que ya existen reciben lo suyo de la matriz del kit (si la empresa tiene Servicios).
        $permissionIds = DB::table('permissions')->pluck('id', 'code');
        $tenants = DB::table('tenant_modules')->whereRaw("upper(module_code) = 'SERVICIOS'")->where('enabled', true)->pluck('tenant_id');
        foreach ($tenants as $tenantId) {
            $modules = DB::table('tenant_modules')->where('tenant_id', $tenantId)->where('enabled', true)->pluck('module_code')->all();
            foreach (array_keys(\App\Modules\Subscription\Support\BaseRoles::ROLES) as $code) {
                $role = DB::table('roles')->where('tenant_id', $tenantId)->where('code', $code)->first();
                if (! $role) {
                    continue;
                }
                foreach (\App\Modules\Subscription\Support\BaseRoles::definition($code, $modules)['permissions'] as $permission) {
                    if (str_starts_with($permission, 'rate_cards.')) {
                        DB::table('role_permissions')->insertOrIgnore(['role_id' => $role->id, 'permission_id' => $permissionIds[$permission]]);
                    }
                }
            }
        }
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE code LIKE 'rate_cards.%');
            DELETE FROM permissions WHERE code LIKE 'rate_cards.%';
            UPDATE module_catalog SET permission_prefixes = permission_prefixes - 'rate_cards' WHERE code = 'SERVICIOS';
            ALTER TABLE quotation_items DROP CONSTRAINT IF EXISTS quotation_items_price_source_check;
            ALTER TABLE quotation_items DROP COLUMN IF EXISTS rate_card_id, DROP COLUMN IF EXISTS price_source;
            ALTER TABLE contracts DROP COLUMN IF EXISTS rate_card_id;
            DROP TABLE IF EXISTS rate_card_lines, rate_cards;
            DROP FUNCTION IF EXISTS check_rate_card_line_change(), check_rate_card_update();
        SQL);
    }
};
