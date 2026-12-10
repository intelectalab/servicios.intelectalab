<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Respaldo y mantenimiento, segunda parte:
 *
 * - tenant_restore_requests: «Pedir una restauración». La empresa no restaura por su cuenta: deja
 *   un pedido (a qué fecha y hora volver, qué recuperar y qué pasó) que soporte atiende desde la
 *   consola. La empresa ve solo los suyos (RLS); la consola (erp_platform) los ve todos y solo
 *   puede cambiar el estado y su respuesta, nunca lo que escribió la empresa.
 * - tenant_backups.sha256: huella del ZIP de cada copia, para comprobar que no se alteró. Cada
 *   archivo de adentro tiene la suya en manifiesto.json.
 *
 * Solo añade. Se ejecuta con el usuario dueño de las tablas (erp_user).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE tenant_backups ADD COLUMN IF NOT EXISTS sha256 char(64);

            CREATE TABLE IF NOT EXISTS tenant_restore_requests (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                requested_by uuid REFERENCES users(id) ON DELETE SET NULL,
                requested_by_name varchar(150) NOT NULL,
                requested_by_email varchar(255) NOT NULL,
                target_at timestamptz NOT NULL,
                scope varchar(300) NOT NULL,
                reason varchar(1000) NOT NULL,
                status varchar(12) NOT NULL DEFAULT 'OPEN',
                platform_note varchar(1000),
                handled_by varchar(150),
                handled_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT tenant_restore_requests_status_check CHECK (status IN ('OPEN', 'IN_PROGRESS', 'DONE', 'REJECTED')),
                CONSTRAINT tenant_restore_requests_target_check CHECK (target_at <= created_at)
            );
            CREATE INDEX IF NOT EXISTS tenant_restore_requests_tenant_idx ON tenant_restore_requests (tenant_id, created_at DESC);
            CREATE INDEX IF NOT EXISTS tenant_restore_requests_open_idx ON tenant_restore_requests (created_at DESC) WHERE status IN ('OPEN', 'IN_PROGRESS');

            ALTER TABLE tenant_restore_requests ENABLE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS tenant_isolation ON tenant_restore_requests;
            CREATE POLICY tenant_isolation ON tenant_restore_requests USING (tenant_id = app_tenant_id()) WITH CHECK (tenant_id = app_tenant_id());
            REVOKE ALL ON tenant_restore_requests FROM erp_app;
            GRANT SELECT, INSERT ON tenant_restore_requests TO erp_app;
            DROP TRIGGER IF EXISTS trg_tenant_restore_requests_updated_at ON tenant_restore_requests;
            CREATE TRIGGER trg_tenant_restore_requests_updated_at BEFORE UPDATE ON tenant_restore_requests FOR EACH ROW EXECUTE FUNCTION set_updated_at();

            -- Lo que escribió la empresa no se cambia; un pedido cerrado no se reabre.
            CREATE OR REPLACE FUNCTION check_tenant_restore_request_update() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.tenant_id <> OLD.tenant_id OR NEW.requested_by IS DISTINCT FROM OLD.requested_by
                   OR NEW.requested_by_name <> OLD.requested_by_name OR NEW.requested_by_email <> OLD.requested_by_email
                   OR NEW.target_at <> OLD.target_at OR NEW.scope <> OLD.scope OR NEW.reason <> OLD.reason OR NEW.created_at <> OLD.created_at THEN
                    RAISE EXCEPTION 'No se puede cambiar lo que pidió la empresa.';
                END IF;
                IF OLD.status IN ('DONE', 'REJECTED') AND NEW.status <> OLD.status THEN
                    RAISE EXCEPTION 'Un pedido cerrado no cambia de estado.';
                END IF;
                RETURN NEW;
            END $$;
            DROP TRIGGER IF EXISTS trg_tenant_restore_request_update ON tenant_restore_requests;
            CREATE TRIGGER trg_tenant_restore_request_update BEFORE UPDATE ON tenant_restore_requests FOR EACH ROW EXECUTE FUNCTION check_tenant_restore_request_update();

            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'erp_platform') THEN
                    DROP POLICY IF EXISTS platform_support ON tenant_restore_requests;
                    CREATE POLICY platform_support ON tenant_restore_requests TO erp_platform USING (true) WITH CHECK (true);
                    GRANT SELECT ON tenant_restore_requests TO erp_platform;
                    GRANT UPDATE (status, platform_note, handled_by, handled_at, updated_at) ON tenant_restore_requests TO erp_platform;
                END IF;
            END $$;

            -- Consola: los pedidos con el nombre de la empresa (la consola no lee la tabla de empresas).
            CREATE OR REPLACE FUNCTION platform_restore_requests(p_limit integer DEFAULT 200)
            RETURNS TABLE (
                id uuid, tenant_id uuid, tenant_code varchar, tenant_name varchar, requested_by_name varchar,
                requested_by_email varchar, target_at timestamptz, scope varchar, reason varchar, status varchar,
                platform_note varchar, handled_by varchar, handled_at timestamptz, created_at timestamptz
            )
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
                SELECT r.id, r.tenant_id, t.code, t.name, r.requested_by_name, r.requested_by_email, r.target_at, r.scope,
                       r.reason, r.status, r.platform_note, r.handled_by, r.handled_at, r.created_at
                FROM tenant_restore_requests r
                JOIN tenants t ON t.id = r.tenant_id
                ORDER BY (r.status IN ('OPEN', 'IN_PROGRESS')) DESC, r.created_at DESC
                LIMIT least(greatest(coalesce(p_limit, 200), 1), 1000)
            $$;
            REVOKE ALL ON FUNCTION platform_restore_requests(integer) FROM PUBLIC;
            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'erp_platform') THEN
                    GRANT EXECUTE ON FUNCTION platform_restore_requests(integer) TO erp_platform;
                END IF;
            END $$;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS platform_restore_requests(integer);
            DROP TABLE IF EXISTS tenant_restore_requests;
            DROP FUNCTION IF EXISTS check_tenant_restore_request_update();
            ALTER TABLE tenant_backups DROP COLUMN IF EXISTS sha256;
        SQL);
    }
};
