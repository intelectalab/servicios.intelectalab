<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Inventario y almacén (kit v1.5: D-42, RN-INV-01…08, P-INV-01…05; costeo D-47: promedio ponderado).
 *
 * - Módulo INVENTARIO en el catálogo (Operaciones), incluido en Profesional y Enterprise y encendido
 *   en las empresas con esos planes vigentes.
 * - inv_items: artículos (material, repuesto, consumible o herramienta) con mínimo, cantidad a
 *   reponer, costo de referencia y cuenta 25.
 * - inv_warehouses: almacén principal, de sede o móvil (el móvil exige custodio; el de sede, sede).
 * - inv_stock: saldo por artículo y almacén con costo promedio. La app solo lo lee: lo mueve el
 *   kárdex, en la misma transacción y con la fila bloqueada (RN-INV-01/02/03).
 * - inv_movements: kárdex solo alta. Cada movimiento guarda el saldo y el promedio resultantes; una
 *   salida mayor al disponible se rechaza (INSUFFICIENT_STOCK) y se valoriza al promedio vigente.
 * - inv_transfers / inv_transfer_lines: traslados (Borrador → En tránsito → Recibido; Anulado).
 * - inv_counts / inv_count_lines: tomas de inventario (Borrador → En conteo → Por aprobar →
 *   Aprobada; Anulada). Lo contado solo cambia en conteo y aprueba otra persona (RN-INV-07).
 * - inv_reorder_notices: un aviso de reposición por artículo, almacén y día (RN-INV-08).
 * - purchase_order_items: artículo, almacén y cantidad recibida (RN-INV-04).
 * - cost_entries.inventory_movement_id: el costo que deja el consumo en una OT o proyecto (RN-INV-05).
 * - Plan de cuentas: 25 (materiales, suministros y repuestos). Origen de asiento INVENTORY.
 * - Permisos inventory.* con alcance por rol (lo propio = los almacenes que la persona custodia).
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
            VALUES ('INVENTARIO', 'Inventario y almacén', 'Artículos, almacenes (también el móvil del técnico), stock con costo promedio, kárdex valorizado, ingreso desde la orden de compra, consumo en OT y proyectos, traslados y tomas de inventario.', 'OPERACIONES', false, true, 19, '["inventory"]')
            ON CONFLICT (code) DO NOTHING;

            UPDATE saas_plans SET modules = modules || '{"INVENTARIO": true}'::jsonb, updated_at = now()
            WHERE code IN ('PRO', 'ENTERPRISE') AND NOT (modules ? 'INVENTARIO');

            INSERT INTO tenant_modules (tenant_id, module_code, enabled, activated_at, configuration, created_at, updated_at)
            SELECT DISTINCT s.tenant_id, 'INVENTARIO', true, now(), '{}'::jsonb, now(), now()
            FROM tenant_subscriptions s JOIN saas_plans p ON p.id = s.plan_id
            WHERE s.status = 'ACTIVE' AND p.code IN ('PRO', 'ENTERPRISE')
              AND NOT EXISTS (SELECT 1 FROM tenant_modules m WHERE m.tenant_id = s.tenant_id AND upper(m.module_code) = 'INVENTARIO');

            -- 2. Artículos.
            CREATE TABLE IF NOT EXISTS inv_items (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                code varchar(40) NOT NULL,
                name varchar(200) NOT NULL,
                kind varchar(12) NOT NULL,
                unit varchar(10) NOT NULL DEFAULT 'NIU',
                track_stock boolean NOT NULL DEFAULT true,
                min_stock numeric(14,3) NOT NULL DEFAULT 0,
                reorder_qty numeric(14,3) NOT NULL DEFAULT 0,
                default_cost numeric(14,2) NOT NULL DEFAULT 0,
                currency char(3) NOT NULL DEFAULT 'PEN',
                account_code varchar(20) NOT NULL,
                barcode varchar(60),
                description text,
                active boolean NOT NULL DEFAULT true,
                lock_version integer NOT NULL DEFAULT 0,
                created_by uuid REFERENCES users(id) ON DELETE SET NULL,
                updated_by uuid REFERENCES users(id) ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT inv_items_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT inv_items_code_key UNIQUE (tenant_id, code),
                CONSTRAINT inv_items_name_check CHECK (btrim(name) <> '' AND btrim(code) <> ''),
                CONSTRAINT inv_items_kind_check CHECK (kind IN ('MATERIAL', 'REPUESTO', 'CONSUMIBLE', 'HERRAMIENTA')),
                CONSTRAINT inv_items_unit_check CHECK (unit ~ '^[A-Z0-9]{1,10}$'),
                CONSTRAINT inv_items_qty_check CHECK (min_stock >= 0 AND reorder_qty >= 0 AND default_cost >= 0),
                CONSTRAINT inv_items_currency_check CHECK (currency = 'PEN'),
                CONSTRAINT inv_items_account_check CHECK (account_code ~ '^25[0-9]{0,8}$')
            );
            CREATE UNIQUE INDEX IF NOT EXISTS inv_items_barcode_key ON inv_items (tenant_id, barcode) WHERE barcode IS NOT NULL;

            -- 3. Almacenes.
            CREATE TABLE IF NOT EXISTS inv_warehouses (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                code varchar(30) NOT NULL,
                name varchar(150) NOT NULL,
                kind varchar(10) NOT NULL,
                branch_id uuid REFERENCES branches(id),
                custodian_id uuid REFERENCES users(id),
                address varchar(300),
                active boolean NOT NULL DEFAULT true,
                notes text,
                lock_version integer NOT NULL DEFAULT 0,
                created_by uuid REFERENCES users(id) ON DELETE SET NULL,
                updated_by uuid REFERENCES users(id) ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT inv_warehouses_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT inv_warehouses_code_key UNIQUE (tenant_id, code),
                CONSTRAINT inv_warehouses_name_check CHECK (btrim(name) <> '' AND btrim(code) <> ''),
                CONSTRAINT inv_warehouses_kind_check CHECK (kind IN ('MAIN', 'BRANCH', 'MOBILE')),
                -- El móvil es la unidad de un técnico: siempre tiene custodio. El de sede, su sede.
                CONSTRAINT inv_warehouses_mobile_check CHECK (kind <> 'MOBILE' OR custodian_id IS NOT NULL),
                CONSTRAINT inv_warehouses_branch_check CHECK (kind <> 'BRANCH' OR branch_id IS NOT NULL)
            );

            -- 4. Saldo por artículo y almacén (RN-INV-01: nunca negativo).
            CREATE TABLE IF NOT EXISTS inv_stock (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                item_id uuid NOT NULL,
                warehouse_id uuid NOT NULL,
                quantity numeric(14,3) NOT NULL DEFAULT 0,
                reserved numeric(14,3) NOT NULL DEFAULT 0,
                avg_cost numeric(12,6) NOT NULL DEFAULT 0,
                last_movement_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT inv_stock_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT inv_stock_item_warehouse_key UNIQUE (tenant_id, item_id, warehouse_id),
                CONSTRAINT fk_inv_stock_item FOREIGN KEY (tenant_id, item_id) REFERENCES inv_items(tenant_id, id),
                CONSTRAINT fk_inv_stock_warehouse FOREIGN KEY (tenant_id, warehouse_id) REFERENCES inv_warehouses(tenant_id, id),
                CONSTRAINT inv_stock_quantity_check CHECK (quantity >= 0 AND reserved >= 0 AND reserved <= quantity AND avg_cost >= 0)
            );
            CREATE INDEX IF NOT EXISTS inv_stock_warehouse_idx ON inv_stock (tenant_id, warehouse_id);

            -- 5. Traslados.
            CREATE TABLE IF NOT EXISTS inv_transfers (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                number varchar(30) NOT NULL,
                from_warehouse_id uuid NOT NULL,
                to_warehouse_id uuid NOT NULL,
                status varchar(12) NOT NULL DEFAULT 'DRAFT',
                shipped_at timestamptz,
                shipped_by uuid REFERENCES users(id) ON DELETE SET NULL,
                received_at timestamptz,
                received_by uuid REFERENCES users(id) ON DELETE SET NULL,
                difference_reason varchar(500),
                cancel_reason varchar(500),
                note text,
                lock_version integer NOT NULL DEFAULT 0,
                created_by uuid REFERENCES users(id) ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT inv_transfers_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT inv_transfers_number_key UNIQUE (tenant_id, number),
                CONSTRAINT fk_inv_transfers_from FOREIGN KEY (tenant_id, from_warehouse_id) REFERENCES inv_warehouses(tenant_id, id),
                CONSTRAINT fk_inv_transfers_to FOREIGN KEY (tenant_id, to_warehouse_id) REFERENCES inv_warehouses(tenant_id, id),
                CONSTRAINT inv_transfers_warehouses_check CHECK (from_warehouse_id <> to_warehouse_id),
                CONSTRAINT inv_transfers_status_check CHECK (status IN ('DRAFT', 'IN_TRANSIT', 'RECEIVED', 'CANCELLED')),
                CONSTRAINT inv_transfers_shipped_check CHECK ((status IN ('IN_TRANSIT', 'RECEIVED')) = (shipped_at IS NOT NULL)),
                CONSTRAINT inv_transfers_received_check CHECK ((status = 'RECEIVED') = (received_at IS NOT NULL)),
                CONSTRAINT inv_transfers_cancel_check CHECK (status <> 'CANCELLED' OR btrim(coalesce(cancel_reason, '')) <> '')
            );
            CREATE INDEX IF NOT EXISTS inv_transfers_status_idx ON inv_transfers (tenant_id, status);

            CREATE TABLE IF NOT EXISTS inv_transfer_lines (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                transfer_id uuid NOT NULL,
                item_id uuid NOT NULL,
                quantity numeric(14,3) NOT NULL,
                received_quantity numeric(14,3),
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT inv_transfer_lines_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT inv_transfer_lines_item_key UNIQUE (tenant_id, transfer_id, item_id),
                CONSTRAINT fk_inv_transfer_lines_transfer FOREIGN KEY (tenant_id, transfer_id) REFERENCES inv_transfers(tenant_id, id),
                CONSTRAINT fk_inv_transfer_lines_item FOREIGN KEY (tenant_id, item_id) REFERENCES inv_items(tenant_id, id),
                CONSTRAINT inv_transfer_lines_quantity_check CHECK (quantity > 0 AND (received_quantity IS NULL OR (received_quantity >= 0 AND received_quantity <= quantity)))
            );

            -- 6. Tomas de inventario.
            CREATE TABLE IF NOT EXISTS inv_counts (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                number varchar(30) NOT NULL,
                warehouse_id uuid NOT NULL,
                status varchar(12) NOT NULL DEFAULT 'DRAFT',
                started_at timestamptz,
                submitted_at timestamptz,
                approved_by uuid REFERENCES users(id),
                approved_at timestamptz,
                cancel_reason varchar(500),
                note text,
                lock_version integer NOT NULL DEFAULT 0,
                created_by uuid NOT NULL REFERENCES users(id),
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT inv_counts_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT inv_counts_number_key UNIQUE (tenant_id, number),
                CONSTRAINT fk_inv_counts_warehouse FOREIGN KEY (tenant_id, warehouse_id) REFERENCES inv_warehouses(tenant_id, id),
                CONSTRAINT inv_counts_status_check CHECK (status IN ('DRAFT', 'COUNTING', 'SUBMITTED', 'APPROVED', 'CANCELLED')),
                CONSTRAINT inv_counts_started_check CHECK (status IN ('DRAFT', 'CANCELLED') OR started_at IS NOT NULL),
                -- RN-INV-07: aprueba una persona distinta de quien la creó.
                CONSTRAINT inv_counts_approval_check CHECK ((status = 'APPROVED') = (approved_by IS NOT NULL AND approved_at IS NOT NULL)
                    AND (approved_by IS NULL OR approved_by <> created_by)),
                CONSTRAINT inv_counts_cancel_check CHECK (status <> 'CANCELLED' OR btrim(coalesce(cancel_reason, '')) <> '')
            );
            -- Una sola toma abierta por almacén.
            CREATE UNIQUE INDEX IF NOT EXISTS inv_counts_open_key ON inv_counts (tenant_id, warehouse_id) WHERE status IN ('DRAFT', 'COUNTING', 'SUBMITTED');

            CREATE TABLE IF NOT EXISTS inv_count_lines (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                count_id uuid NOT NULL,
                item_id uuid NOT NULL,
                system_qty numeric(14,3) NOT NULL,
                counted_qty numeric(14,3),
                unit_cost numeric(12,6) NOT NULL DEFAULT 0,
                counted_by uuid REFERENCES users(id) ON DELETE SET NULL,
                counted_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT inv_count_lines_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT inv_count_lines_item_key UNIQUE (tenant_id, count_id, item_id),
                CONSTRAINT fk_inv_count_lines_count FOREIGN KEY (tenant_id, count_id) REFERENCES inv_counts(tenant_id, id),
                CONSTRAINT fk_inv_count_lines_item FOREIGN KEY (tenant_id, item_id) REFERENCES inv_items(tenant_id, id),
                CONSTRAINT inv_count_lines_qty_check CHECK (system_qty >= 0 AND (counted_qty IS NULL OR counted_qty >= 0) AND unit_cost >= 0)
            );

            -- La cantidad del sistema queda congelada; lo contado solo cambia mientras la toma está en conteo.
            CREATE OR REPLACE FUNCTION check_inv_count_line() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE st text;
            BEGIN
                SELECT status INTO st FROM inv_counts WHERE id = NEW.count_id AND tenant_id = NEW.tenant_id;
                IF TG_OP = 'INSERT' THEN
                    IF st NOT IN ('DRAFT', 'COUNTING') THEN
                        RAISE EXCEPTION 'La toma ya no admite artículos nuevos.' USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                IF NEW.system_qty <> OLD.system_qty OR NEW.unit_cost <> OLD.unit_cost OR NEW.item_id <> OLD.item_id OR NEW.count_id <> OLD.count_id THEN
                    RAISE EXCEPTION 'La cantidad del sistema de una toma queda congelada al iniciar el conteo.' USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.counted_qty IS DISTINCT FROM OLD.counted_qty AND st <> 'COUNTING' THEN
                    RAISE EXCEPTION 'Lo contado solo cambia mientras la toma está en conteo.' USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END $$;
            DROP TRIGGER IF EXISTS trg_inv_count_line ON inv_count_lines;
            CREATE TRIGGER trg_inv_count_line BEFORE INSERT OR UPDATE ON inv_count_lines FOR EACH ROW EXECUTE FUNCTION check_inv_count_line();

            -- Una toma aprobada o anulada ya no cambia.
            CREATE OR REPLACE FUNCTION check_inv_count_update() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.status IN ('APPROVED', 'CANCELLED') AND (to_jsonb(NEW) - 'lock_version' - 'updated_at') <> (to_jsonb(OLD) - 'lock_version' - 'updated_at') THEN
                    RAISE EXCEPTION 'Una toma aprobada o anulada ya no cambia.' USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.warehouse_id <> OLD.warehouse_id OR NEW.created_by <> OLD.created_by THEN
                    RAISE EXCEPTION 'El almacén y el autor de una toma no cambian.' USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END $$;
            DROP TRIGGER IF EXISTS trg_inv_count_update ON inv_counts;
            CREATE TRIGGER trg_inv_count_update BEFORE UPDATE ON inv_counts FOR EACH ROW EXECUTE FUNCTION check_inv_count_update();

            -- Un traslado recibido o anulado ya no cambia; despachado, sus líneas tampoco (salvo lo recibido).
            CREATE OR REPLACE FUNCTION check_inv_transfer_update() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.status IN ('RECEIVED', 'CANCELLED') AND (to_jsonb(NEW) - 'lock_version' - 'updated_at') <> (to_jsonb(OLD) - 'lock_version' - 'updated_at') THEN
                    RAISE EXCEPTION 'Un traslado recibido o anulado ya no cambia.' USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.status <> 'DRAFT' AND (NEW.from_warehouse_id <> OLD.from_warehouse_id OR NEW.to_warehouse_id <> OLD.to_warehouse_id) THEN
                    RAISE EXCEPTION 'Un traslado despachado no cambia de almacenes.' USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END $$;
            DROP TRIGGER IF EXISTS trg_inv_transfer_update ON inv_transfers;
            CREATE TRIGGER trg_inv_transfer_update BEFORE UPDATE ON inv_transfers FOR EACH ROW EXECUTE FUNCTION check_inv_transfer_update();

            CREATE OR REPLACE FUNCTION check_inv_transfer_line() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE st text;
            BEGIN
                SELECT status INTO st FROM inv_transfers WHERE id = coalesce(NEW.transfer_id, OLD.transfer_id) AND tenant_id = coalesce(NEW.tenant_id, OLD.tenant_id);
                IF TG_OP = 'DELETE' THEN
                    IF st <> 'DRAFT' THEN
                        RAISE EXCEPTION 'Solo se quitan artículos de un traslado en borrador.' USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN OLD;
                END IF;
                IF TG_OP = 'INSERT' AND st <> 'DRAFT' THEN
                    RAISE EXCEPTION 'Solo se agregan artículos a un traslado en borrador.' USING ERRCODE = 'check_violation';
                END IF;
                IF TG_OP = 'UPDATE' THEN
                    IF st <> 'DRAFT' AND (NEW.quantity <> OLD.quantity OR NEW.item_id <> OLD.item_id) THEN
                        RAISE EXCEPTION 'Un traslado despachado no cambia sus cantidades.' USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.received_quantity IS DISTINCT FROM OLD.received_quantity AND st <> 'IN_TRANSIT' THEN
                        RAISE EXCEPTION 'Lo recibido se registra solo al recibir el traslado.' USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END $$;
            DROP TRIGGER IF EXISTS trg_inv_transfer_line ON inv_transfer_lines;
            CREATE TRIGGER trg_inv_transfer_line BEFORE INSERT OR UPDATE OR DELETE ON inv_transfer_lines FOR EACH ROW EXECUTE FUNCTION check_inv_transfer_line();

            -- 7. Kárdex (solo alta).
            CREATE TABLE IF NOT EXISTS inv_movements (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                number varchar(30) NOT NULL,
                item_id uuid NOT NULL,
                warehouse_id uuid NOT NULL,
                type varchar(20) NOT NULL,
                direction varchar(3) NOT NULL,
                quantity numeric(14,3) NOT NULL,
                unit_cost numeric(12,6) NOT NULL DEFAULT 0,
                total_cost numeric(14,2) NOT NULL DEFAULT 0,
                balance_qty_after numeric(14,3) NOT NULL DEFAULT 0,
                avg_cost_after numeric(12,6) NOT NULL DEFAULT 0,
                work_order_id uuid REFERENCES work_orders(id),
                project_id uuid REFERENCES projects(id),
                purchase_order_item_id uuid REFERENCES purchase_order_items(id),
                transfer_id uuid,
                count_id uuid,
                reverses_id uuid,
                reason varchar(500),
                moved_at timestamptz NOT NULL DEFAULT now(),
                user_id uuid NOT NULL REFERENCES users(id),
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT inv_movements_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT inv_movements_number_key UNIQUE (tenant_id, number),
                CONSTRAINT fk_inv_movements_item FOREIGN KEY (tenant_id, item_id) REFERENCES inv_items(tenant_id, id),
                CONSTRAINT fk_inv_movements_warehouse FOREIGN KEY (tenant_id, warehouse_id) REFERENCES inv_warehouses(tenant_id, id),
                CONSTRAINT fk_inv_movements_transfer FOREIGN KEY (tenant_id, transfer_id) REFERENCES inv_transfers(tenant_id, id),
                CONSTRAINT fk_inv_movements_count FOREIGN KEY (tenant_id, count_id) REFERENCES inv_counts(tenant_id, id),
                CONSTRAINT fk_inv_movements_reverses FOREIGN KEY (tenant_id, reverses_id) REFERENCES inv_movements(tenant_id, id),
                CONSTRAINT inv_movements_type_check CHECK (
                    (type IN ('INITIAL', 'PURCHASE_RECEIPT', 'RETURN', 'TRANSFER_IN', 'ADJUSTMENT_IN') AND direction = 'IN')
                    OR (type IN ('CONSUMPTION', 'TRANSFER_OUT', 'ADJUSTMENT_OUT') AND direction = 'OUT')),
                CONSTRAINT inv_movements_quantity_check CHECK (quantity > 0 AND unit_cost >= 0 AND total_cost >= 0 AND balance_qty_after >= 0 AND avg_cost_after >= 0),
                -- Cada tipo con su documento de origen.
                CONSTRAINT inv_movements_source_check CHECK (
                    (type <> 'CONSUMPTION' OR (work_order_id IS NOT NULL OR project_id IS NOT NULL))
                    AND (type <> 'RETURN' OR reverses_id IS NOT NULL)
                    AND (type NOT IN ('TRANSFER_IN', 'TRANSFER_OUT') OR transfer_id IS NOT NULL)
                    AND (type <> 'PURCHASE_RECEIPT' OR purchase_order_item_id IS NOT NULL)
                    AND (type NOT IN ('ADJUSTMENT_IN', 'ADJUSTMENT_OUT') OR count_id IS NOT NULL OR btrim(coalesce(reason, '')) <> ''))
            );
            CREATE INDEX IF NOT EXISTS inv_movements_item_idx ON inv_movements (tenant_id, item_id, warehouse_id, moved_at);
            CREATE INDEX IF NOT EXISTS inv_movements_wo_idx ON inv_movements (tenant_id, work_order_id) WHERE work_order_id IS NOT NULL;
            CREATE INDEX IF NOT EXISTS inv_movements_project_idx ON inv_movements (tenant_id, project_id) WHERE project_id IS NOT NULL;
            CREATE INDEX IF NOT EXISTS inv_movements_reverses_idx ON inv_movements (tenant_id, reverses_id) WHERE reverses_id IS NOT NULL;

            -- RN-INV-01/02/03: cada movimiento bloquea la fila del saldo, valoriza la salida al promedio
            -- vigente, recalcula el promedio de la entrada y deja el saldo resultante. La app no escribe en
            -- inv_stock: solo esta función (del dueño de las tablas) lo hace.
            CREATE OR REPLACE FUNCTION apply_inv_movement() RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
            DECLARE s inv_stock%ROWTYPE; it inv_items%ROWTYPE; wh inv_warehouses%ROWTYPE; q numeric; avgc numeric;
            BEGIN
                SELECT * INTO it FROM inv_items WHERE id = NEW.item_id AND tenant_id = NEW.tenant_id;
                IF NOT it.track_stock THEN
                    RAISE EXCEPTION 'El artículo % no lleva stock.', it.code USING ERRCODE = 'check_violation';
                END IF;
                SELECT * INTO wh FROM inv_warehouses WHERE id = NEW.warehouse_id AND tenant_id = NEW.tenant_id;
                IF NOT wh.active AND NEW.direction = 'IN' AND NEW.type <> 'TRANSFER_IN' THEN
                    RAISE EXCEPTION 'El almacén % está inactivo.', wh.code USING ERRCODE = 'check_violation';
                END IF;
                INSERT INTO inv_stock (tenant_id, item_id, warehouse_id) VALUES (NEW.tenant_id, NEW.item_id, NEW.warehouse_id)
                    ON CONFLICT (tenant_id, item_id, warehouse_id) DO NOTHING;
                SELECT * INTO s FROM inv_stock WHERE tenant_id = NEW.tenant_id AND item_id = NEW.item_id AND warehouse_id = NEW.warehouse_id FOR UPDATE;
                IF NEW.direction = 'OUT' THEN
                    IF NEW.quantity > s.quantity - s.reserved THEN
                        RAISE EXCEPTION 'INSUFFICIENT_STOCK: % tiene % % disponibles en %.', it.code, trim_scale(s.quantity - s.reserved), it.unit, wh.code
                            USING ERRCODE = 'check_violation';
                    END IF;
                    -- La salida se valoriza al promedio vigente y no lo cambia.
                    NEW.unit_cost := s.avg_cost;
                    q := s.quantity - NEW.quantity;
                    avgc := s.avg_cost;
                ELSE
                    q := s.quantity + NEW.quantity;
                    avgc := round((s.quantity * s.avg_cost + NEW.quantity * NEW.unit_cost) / q, 6);
                END IF;
                NEW.total_cost := round(NEW.quantity * NEW.unit_cost, 2);
                NEW.balance_qty_after := q;
                NEW.avg_cost_after := avgc;
                UPDATE inv_stock SET quantity = q, avg_cost = avgc, last_movement_at = NEW.moved_at, updated_at = now() WHERE id = s.id;
                RETURN NEW;
            END $$;

            -- Una devolución no pasa lo consumido (menos lo ya devuelto) y vuelve al almacén de donde salió.
            -- Del dueño de las tablas: bloquea el consumo original (la app no tiene UPDATE sobre el kárdex).
            CREATE OR REPLACE FUNCTION check_inv_return() RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER SET search_path = public AS $$
            DECLARE orig inv_movements%ROWTYPE; returned numeric;
            BEGIN
                IF NEW.type <> 'RETURN' THEN
                    RETURN NEW;
                END IF;
                SELECT * INTO orig FROM inv_movements WHERE id = NEW.reverses_id AND tenant_id = NEW.tenant_id FOR UPDATE;
                IF orig.type <> 'CONSUMPTION' OR orig.item_id <> NEW.item_id OR orig.warehouse_id <> NEW.warehouse_id THEN
                    RAISE EXCEPTION 'Una devolución corresponde a un consumo del mismo artículo y almacén.' USING ERRCODE = 'check_violation';
                END IF;
                SELECT coalesce(sum(quantity), 0) INTO returned FROM inv_movements WHERE reverses_id = orig.id AND type = 'RETURN' AND tenant_id = NEW.tenant_id;
                IF returned + NEW.quantity > orig.quantity THEN
                    RAISE EXCEPTION 'Se devuelve más de lo consumido (% de %).', trim_scale(returned + NEW.quantity), trim_scale(orig.quantity) USING ERRCODE = 'check_violation';
                END IF;
                NEW.unit_cost := orig.unit_cost;
                NEW.work_order_id := orig.work_order_id;
                NEW.project_id := orig.project_id;
                RETURN NEW;
            END $$;
            -- Corre antes que el saldo (los disparadores BEFORE van por orden alfabético).
            DROP TRIGGER IF EXISTS trg_inv_movement_a_return ON inv_movements;
            CREATE TRIGGER trg_inv_movement_a_return BEFORE INSERT ON inv_movements FOR EACH ROW EXECUTE FUNCTION check_inv_return();
            DROP TRIGGER IF EXISTS trg_inv_movement ON inv_movements;
            CREATE TRIGGER trg_inv_movement_b_stock BEFORE INSERT ON inv_movements FOR EACH ROW EXECUTE FUNCTION apply_inv_movement();

            -- 8. Avisos de reposición: uno por artículo, almacén y día (RN-INV-08).
            CREATE TABLE IF NOT EXISTS inv_reorder_notices (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                item_id uuid NOT NULL,
                warehouse_id uuid NOT NULL,
                notified_on date NOT NULL,
                quantity numeric(14,3) NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT inv_reorder_notices_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT inv_reorder_notices_day_key UNIQUE (tenant_id, item_id, warehouse_id, notified_on),
                CONSTRAINT fk_inv_reorder_notices_item FOREIGN KEY (tenant_id, item_id) REFERENCES inv_items(tenant_id, id),
                CONSTRAINT fk_inv_reorder_notices_warehouse FOREIGN KEY (tenant_id, warehouse_id) REFERENCES inv_warehouses(tenant_id, id)
            );

            -- 9. Orden de compra con artículos (RN-INV-04).
            ALTER TABLE purchase_order_items ADD COLUMN IF NOT EXISTS item_id uuid;
            ALTER TABLE purchase_order_items ADD COLUMN IF NOT EXISTS warehouse_id uuid;
            ALTER TABLE purchase_order_items ADD COLUMN IF NOT EXISTS received_qty numeric(14,3) NOT NULL DEFAULT 0;
            ALTER TABLE purchase_order_items DROP CONSTRAINT IF EXISTS fk_purchase_order_items_inv_item;
            ALTER TABLE purchase_order_items ADD CONSTRAINT fk_purchase_order_items_inv_item FOREIGN KEY (tenant_id, item_id) REFERENCES inv_items(tenant_id, id);
            ALTER TABLE purchase_order_items DROP CONSTRAINT IF EXISTS fk_purchase_order_items_inv_warehouse;
            ALTER TABLE purchase_order_items ADD CONSTRAINT fk_purchase_order_items_inv_warehouse FOREIGN KEY (tenant_id, warehouse_id) REFERENCES inv_warehouses(tenant_id, id);
            ALTER TABLE purchase_order_items DROP CONSTRAINT IF EXISTS purchase_order_items_inventory_check;
            ALTER TABLE purchase_order_items ADD CONSTRAINT purchase_order_items_inventory_check CHECK (
                (item_id IS NULL) = (warehouse_id IS NULL) AND received_qty >= 0 AND received_qty <= quantity AND (item_id IS NOT NULL OR received_qty = 0));

            -- Las líneas siguen cambiando solo en borrador; al recibir, solo sube lo recibido.
            CREATE OR REPLACE FUNCTION protect_purchase_order_items() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                parent_id uuid;
                parent_status text;
            BEGIN
                parent_id := CASE WHEN TG_OP = 'DELETE' THEN OLD.purchase_order_id ELSE NEW.purchase_order_id END;
                SELECT status INTO parent_status FROM purchase_orders WHERE id = parent_id;
                -- Sin orden (se está borrando la empresa entera) no hay nada que proteger.
                IF FOUND AND parent_status <> 'DRAFT' THEN
                    IF TG_OP = 'UPDATE' AND parent_status IN ('APPROVED', 'PARTIALLY_RECEIVED')
                        AND (to_jsonb(NEW) - 'received_qty') = (to_jsonb(OLD) - 'received_qty') AND NEW.received_qty >= OLD.received_qty THEN
                        RETURN NEW;
                    END IF;
                    RAISE EXCEPTION 'Las líneas de una orden de compra solo se modifican en borrador' USING ERRCODE = 'check_violation';
                END IF;
                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END;
            $$;

            -- 10. El costo que deja un consumo (RN-INV-05).
            ALTER TABLE cost_entries ADD COLUMN IF NOT EXISTS inventory_movement_id uuid;
            ALTER TABLE cost_entries DROP CONSTRAINT IF EXISTS fk_cost_entries_inventory_movement;
            ALTER TABLE cost_entries ADD CONSTRAINT fk_cost_entries_inventory_movement FOREIGN KEY (tenant_id, inventory_movement_id) REFERENCES inv_movements(tenant_id, id);
            CREATE UNIQUE INDEX IF NOT EXISTS cost_entries_inventory_movement_key ON cost_entries (tenant_id, inventory_movement_id) WHERE inventory_movement_id IS NOT NULL;

            -- 11. Aislamiento por empresa y permisos de la app.
            DO $$
            DECLARE t text;
            BEGIN
                FOREACH t IN ARRAY ARRAY['inv_items', 'inv_warehouses', 'inv_stock', 'inv_movements', 'inv_transfers', 'inv_transfer_lines',
                                         'inv_counts', 'inv_count_lines', 'inv_reorder_notices'] LOOP
                    EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', t);
                    EXECUTE format('DROP POLICY IF EXISTS tenant_isolation ON %I', t);
                    EXECUTE format('CREATE POLICY tenant_isolation ON %I USING (tenant_id = app_tenant_id()) WITH CHECK (tenant_id = app_tenant_id())', t);
                    EXECUTE format('REVOKE ALL ON %I FROM erp_app', t);
                    EXECUTE format('GRANT SELECT, INSERT ON %I TO erp_app', t);
                END LOOP;
            END $$;
            -- El saldo solo lo mueve el kárdex; el kárdex no se edita ni se borra.
            REVOKE INSERT ON inv_stock FROM erp_app;
            GRANT UPDATE ON inv_items, inv_warehouses, inv_transfers, inv_transfer_lines, inv_counts, inv_count_lines TO erp_app;
            GRANT DELETE ON inv_transfer_lines TO erp_app;
            DO $$
            DECLARE t text;
            BEGIN
                FOREACH t IN ARRAY ARRAY['inv_items', 'inv_warehouses', 'inv_transfers', 'inv_counts', 'inv_stock'] LOOP
                    EXECUTE format('DROP TRIGGER IF EXISTS trg_%s_updated_at ON %I', t, t);
                    EXECUTE format('CREATE TRIGGER trg_%s_updated_at BEFORE UPDATE ON %I FOR EACH ROW EXECUTE FUNCTION set_updated_at()', t, t);
                END LOOP;
            END $$;

            -- 12. Plan de cuentas: materiales, suministros y repuestos en las empresas que ya tienen plan.
            INSERT INTO acc_accounts (tenant_id, code, name, account_type, nature, postable, parent_code, active, is_system)
            SELECT t.tenant_id, v.code, v.name, 'ASSET', 'D', v.postable, v.parent_code, true, true
            FROM (SELECT DISTINCT tenant_id FROM acc_accounts) t
            CROSS JOIN (VALUES
                ('25', 'Materiales auxiliares, suministros y repuestos', false, NULL),
                ('2511', 'Materiales auxiliares', true, '25'),
                ('2521', 'Suministros', true, '25'),
                ('2531', 'Repuestos', true, '25')
            ) AS v(code, name, postable, parent_code)
            ON CONFLICT DO NOTHING;

            -- 13. Origen de asiento nuevo: inventario (consumo, devolución y ajustes).
            ALTER TABLE acc_journal_entries DROP CONSTRAINT IF EXISTS acc_journal_entries_source_check;
            ALTER TABLE acc_journal_entries ADD CONSTRAINT acc_journal_entries_source_check CHECK (source_type IN (
                'MANUAL', 'REVERSAL', 'OPENING', 'INVOICE', 'PAYMENT', 'REFUND', 'WITHHOLDING', 'FX', 'SUPPLIER_INVOICE', 'SUPPLIER_PAYMENT',
                'CASH_EXPENSE', 'BANK_FEE', 'UNIDENTIFIED', 'TRANSFER', 'YEAR_CLOSE', 'IMPORT', 'ASSET', 'DEPRECIATION', 'ASSET_DISPOSAL', 'INVENTORY'));

            -- 14. Alcance por rol y permisos.
            ALTER TABLE role_scopes DROP CONSTRAINT IF EXISTS role_scopes_resource_check;
            ALTER TABLE role_scopes ADD CONSTRAINT role_scopes_resource_check
                CHECK (resource IN ('quotations', 'contracts', 'orders', 'portal', 'leads', 'opportunities', 'activities',
                                    'contracted_services', 'work_orders', 'projects', 'time_entries', 'cost_entries', 'agenda',
                                    'billing', 'receivables', 'payments', 'recurring', 'purchases', 'payables', 'budgets',
                                    'tickets', 'warranty', 'documents', 'imports', 'employees', 'leaves', 'hour_banks', 'assets', 'inventory'));

            INSERT INTO permissions (code, name, description) VALUES
                ('inventory.view', 'Ver inventario', 'Ver artículos, almacenes, stock, kárdex, traslados y tomas de inventario.'),
                ('inventory.create', 'Registrar movimientos de inventario', 'Registrar saldos iniciales, consumos en OT y proyectos, devoluciones y ajustes; crear traslados y tomas de inventario.'),
                ('inventory.manage', 'Gestionar inventario', 'Crear, editar e importar artículos y almacenes; despachar, recibir y anular traslados; registrar conteos.'),
                ('inventory.approve', 'Aprobar tomas de inventario', 'Aprobar una toma de inventario y sus ajustes (no la propia).'),
                ('inventory.export', 'Exportar inventario', 'Exportar artículos, stock, kárdex, valorización, traslados y tomas.')
            ON CONFLICT (code) DO NOTHING;

            INSERT INTO role_permissions (role_id, permission_id)
            SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code LIKE 'inventory.%'
            WHERE r.tenant_id IS NOT NULL AND (r.is_system OR upper(r.code) = 'ADMIN')
            ON CONFLICT DO NOTHING;
        SQL);

        // Los roles base que ya existen reciben lo suyo de la matriz del kit (solo si la empresa tiene Inventario).
        $permissionIds = DB::table('permissions')->pluck('id', 'code');
        $tenants = DB::table('tenant_modules')->whereRaw("upper(module_code) = 'INVENTARIO'")->where('enabled', true)->pluck('tenant_id');
        foreach ($tenants as $tenantId) {
            $modules = DB::table('tenant_modules')->where('tenant_id', $tenantId)->where('enabled', true)->pluck('module_code')->all();
            foreach (array_keys(\App\Modules\Subscription\Support\BaseRoles::ROLES) as $code) {
                $role = DB::table('roles')->where('tenant_id', $tenantId)->where('code', $code)->first();
                if (! $role) {
                    continue;
                }
                $definition = \App\Modules\Subscription\Support\BaseRoles::definition($code, $modules);
                foreach ($definition['permissions'] as $permission) {
                    if (str_starts_with($permission, 'inventory.')) {
                        DB::table('role_permissions')->insertOrIgnore(['role_id' => $role->id, 'permission_id' => $permissionIds[$permission]]);
                    }
                }
                if (isset($definition['scopes']['inventory']) && ! DB::table('role_scopes')->where('role_id', $role->id)->where('resource', 'inventory')->exists()) {
                    DB::table('role_scopes')->insert(['role_id' => $role->id, 'tenant_id' => $tenantId, 'resource' => 'inventory', 'scope' => $definition['scopes']['inventory'], 'updated_at' => now()]);
                }
            }
        }
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DELETE FROM role_scopes WHERE resource = 'inventory';
            DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE code LIKE 'inventory.%');
            DELETE FROM permissions WHERE code LIKE 'inventory.%';
            ALTER TABLE role_scopes DROP CONSTRAINT IF EXISTS role_scopes_resource_check;
            ALTER TABLE role_scopes ADD CONSTRAINT role_scopes_resource_check
                CHECK (resource IN ('quotations', 'contracts', 'orders', 'portal', 'leads', 'opportunities', 'activities',
                                    'contracted_services', 'work_orders', 'projects', 'time_entries', 'cost_entries', 'agenda',
                                    'billing', 'receivables', 'payments', 'recurring', 'purchases', 'payables', 'budgets',
                                    'tickets', 'warranty', 'documents', 'imports', 'employees', 'leaves', 'hour_banks', 'assets'));
            DROP INDEX IF EXISTS cost_entries_inventory_movement_key;
            ALTER TABLE cost_entries DROP CONSTRAINT IF EXISTS fk_cost_entries_inventory_movement;
            ALTER TABLE cost_entries DROP COLUMN IF EXISTS inventory_movement_id;
            ALTER TABLE purchase_order_items DROP CONSTRAINT IF EXISTS purchase_order_items_inventory_check;
            ALTER TABLE purchase_order_items DROP CONSTRAINT IF EXISTS fk_purchase_order_items_inv_item;
            ALTER TABLE purchase_order_items DROP CONSTRAINT IF EXISTS fk_purchase_order_items_inv_warehouse;
            ALTER TABLE purchase_order_items DROP COLUMN IF EXISTS item_id, DROP COLUMN IF EXISTS warehouse_id, DROP COLUMN IF EXISTS received_qty;
            DROP TABLE IF EXISTS inv_reorder_notices, inv_movements, inv_count_lines, inv_counts, inv_transfer_lines, inv_transfers, inv_stock, inv_warehouses, inv_items;
            DROP FUNCTION IF EXISTS apply_inv_movement(), check_inv_return(), check_inv_count_line(), check_inv_count_update(), check_inv_transfer_update(), check_inv_transfer_line();
            DELETE FROM tenant_modules WHERE upper(module_code) = 'INVENTARIO';
            UPDATE saas_plans SET modules = modules - 'INVENTARIO' WHERE code IN ('PRO', 'ENTERPRISE');
            DELETE FROM module_catalog WHERE code = 'INVENTARIO';
        SQL);
    }
};
