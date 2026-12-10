<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Respaldo y mantenimiento (Administración → Configuración): copias completas de los datos de una
 * empresa, que su administrador descarga a su equipo.
 *
 * - tenant_backups guarda cada pedido (quién, cuándo, estado, tamaño, vencimiento, descargas).
 *   Con aislamiento por empresa (RLS) y sin DELETE para la app: el historial no se borra.
 * - tenant.backup: permiso propio, solo para el administrador de cada empresa.
 * - platform_tenant_backups(): la consola ve qué empresa pidió copias, cuándo y de qué tamaño,
 *   nunca su contenido.
 *
 * Solo añade. Se ejecuta con el usuario dueño de las tablas (erp_user).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS tenant_backups (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                requested_by uuid REFERENCES users(id) ON DELETE SET NULL,
                status varchar(10) NOT NULL DEFAULT 'QUEUED',
                file_path varchar(300),
                size_bytes bigint,
                tables_count integer,
                rows_count bigint,
                files_count integer,
                files_missing integer NOT NULL DEFAULT 0,
                error varchar(500),
                started_at timestamptz,
                finished_at timestamptz,
                expires_at timestamptz,
                download_count integer NOT NULL DEFAULT 0,
                last_downloaded_at timestamptz,
                last_downloaded_by uuid REFERENCES users(id) ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT tenant_backups_status_check CHECK (status IN ('QUEUED', 'RUNNING', 'READY', 'FAILED', 'EXPIRED')),
                CONSTRAINT tenant_backups_ready_check CHECK (status <> 'READY' OR (file_path IS NOT NULL AND expires_at IS NOT NULL))
            );
            CREATE INDEX IF NOT EXISTS tenant_backups_tenant_idx ON tenant_backups (tenant_id, created_at DESC);
            CREATE INDEX IF NOT EXISTS tenant_backups_pending_idx ON tenant_backups (status) WHERE status IN ('QUEUED', 'RUNNING', 'READY');

            ALTER TABLE tenant_backups ENABLE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS tenant_isolation ON tenant_backups;
            CREATE POLICY tenant_isolation ON tenant_backups USING (tenant_id = app_tenant_id()) WITH CHECK (tenant_id = app_tenant_id());
            REVOKE ALL ON tenant_backups FROM erp_app;
            GRANT SELECT, INSERT, UPDATE ON tenant_backups TO erp_app;
            DROP TRIGGER IF EXISTS trg_tenant_backups_updated_at ON tenant_backups;
            CREATE TRIGGER trg_tenant_backups_updated_at BEFORE UPDATE ON tenant_backups FOR EACH ROW EXECUTE FUNCTION set_updated_at();

            -- Una copia no cambia de empresa ni de autor, y una copia vencida no vuelve a estar lista.
            CREATE OR REPLACE FUNCTION check_tenant_backup_update() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.tenant_id <> OLD.tenant_id OR NEW.requested_by IS DISTINCT FROM OLD.requested_by OR NEW.created_at <> OLD.created_at THEN
                    RAISE EXCEPTION 'No se puede cambiar la empresa, el autor ni la fecha de una copia.';
                END IF;
                IF OLD.status IN ('EXPIRED', 'FAILED') AND NEW.status <> OLD.status THEN
                    RAISE EXCEPTION 'Una copia vencida o fallida no cambia de estado.';
                END IF;
                RETURN NEW;
            END $$;
            DROP TRIGGER IF EXISTS trg_tenant_backup_update ON tenant_backups;
            CREATE TRIGGER trg_tenant_backup_update BEFORE UPDATE ON tenant_backups FOR EACH ROW EXECUTE FUNCTION check_tenant_backup_update();

            INSERT INTO permissions (code, name, description) VALUES
                ('tenant.backup', 'Copia completa de los datos', 'Generar y descargar la copia completa de los datos y archivos de la empresa. Queda en auditoría y se avisa a los demás administradores.')
            ON CONFLICT (code) DO NOTHING;

            INSERT INTO role_permissions (role_id, permission_id)
            SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code = 'tenant.backup'
            WHERE r.tenant_id IS NOT NULL AND (r.is_system OR upper(r.code) = 'ADMIN')
            ON CONFLICT DO NOTHING;

            -- Consola: solo datos de control (empresa, fechas, tamaño, estado), nunca el archivo.
            CREATE OR REPLACE FUNCTION platform_tenant_backups(p_limit integer DEFAULT 200)
            RETURNS TABLE (
                id uuid, tenant_id uuid, tenant_code varchar, tenant_name varchar, status varchar,
                requested_by_name varchar, size_bytes bigint, rows_count bigint, files_count integer,
                created_at timestamptz, finished_at timestamptz, expires_at timestamptz,
                download_count integer, last_downloaded_at timestamptz
            )
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
                SELECT b.id, b.tenant_id, t.code, t.name, b.status, u.name, b.size_bytes, b.rows_count, b.files_count,
                       b.created_at, b.finished_at, b.expires_at, b.download_count, b.last_downloaded_at
                FROM tenant_backups b
                JOIN tenants t ON t.id = b.tenant_id
                LEFT JOIN users u ON u.id = b.requested_by
                ORDER BY b.created_at DESC
                LIMIT least(greatest(coalesce(p_limit, 200), 1), 1000)
            $$;
            REVOKE ALL ON FUNCTION platform_tenant_backups(integer) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION platform_tenant_backups(integer) TO erp_platform;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS platform_tenant_backups(integer);
            DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE code = 'tenant.backup');
            DROP TABLE IF EXISTS tenant_backups;
            DROP FUNCTION IF EXISTS check_tenant_backup_update();
        SQL);
    }
};
