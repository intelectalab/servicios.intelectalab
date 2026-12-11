<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Envío de hechos contables al SaaS contable (kit v1.5, D-43), **sin quitar la contabilidad
 * interna**: las dos conviven y la empresa elige.
 *
 * El kit da D-43 por tomada y manda eliminar la contabilidad del ERP. Aquí se hizo la mitad que no
 * destruye nada: el ERP sigue llevando su libro diario, y además publica cada hecho contable para
 * quien use un SaaS contable. La empresa que lo use apaga el módulo CONTABILIDAD; la que no, sigue
 * igual. Cuando se cierre D-43 de verdad, lo único que cambia es apagar el módulo por defecto.
 *
 * - `accounting_connections`: una por empresa, con su URL, su token y su clave de firma en el
 *   Credential Vault (igual que la conexión con el SaaS de RRHH).
 * - `accounting_facts`: la bandeja de salida. Un hecho por asiento, con sus líneas y el documento
 *   que lo originó, único por asiento, con reintentos y cola de fallidos.
 * - Permisos `accounting_sync.*`, repartidos como los de la contabilidad.
 *
 * Se ejecuta con el usuario dueño de las tablas (erp_user).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- 1. Conexión con el SaaS contable (una por empresa).
            CREATE TABLE IF NOT EXISTS accounting_connections (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                base_url varchar(300) NOT NULL,
                status varchar(10) NOT NULL DEFAULT 'INACTIVE',
                token_credential_id uuid REFERENCES credential_records(id) ON DELETE SET NULL,
                secret_credential_id uuid REFERENCES credential_records(id) ON DELETE SET NULL,
                -- Mapeo de cuentas: lo que el SaaS contable espera recibir en lugar del código del
                -- plan del ERP, cuando no coinciden. Vacío = se envía el código tal cual.
                account_mapping jsonb NOT NULL DEFAULT '{}'::jsonb,
                activated_at timestamptz,
                deactivated_at timestamptz,
                last_event_at timestamptz,
                lock_version integer NOT NULL DEFAULT 0,
                created_by uuid REFERENCES users(id) ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT accounting_connections_tenant_key UNIQUE (tenant_id),
                CONSTRAINT accounting_connections_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT accounting_connections_status_check CHECK (status IN ('ACTIVE', 'INACTIVE')),
                CONSTRAINT accounting_connections_url_check CHECK (base_url LIKE 'https://%')
            );

            -- 2. Bandeja de salida de hechos contables. Un hecho por asiento: el mismo asiento no
            --    se publica dos veces, aunque se reintente.
            CREATE TABLE IF NOT EXISTS accounting_facts (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                connection_id uuid NOT NULL,
                event_id uuid NOT NULL,
                entry_id uuid NOT NULL,
                -- De qué documento salió: el mismo par que guarda el asiento.
                source_type varchar(40) NOT NULL,
                source_id uuid,
                source_number varchar(100),
                payload jsonb NOT NULL,
                status varchar(10) NOT NULL DEFAULT 'PENDING',
                attempts integer NOT NULL DEFAULT 0,
                next_attempt_at timestamptz DEFAULT now(),
                response_code integer,
                last_error varchar(500),
                sent_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT accounting_facts_event_key UNIQUE (tenant_id, event_id),
                CONSTRAINT accounting_facts_entry_key UNIQUE (tenant_id, entry_id),
                CONSTRAINT fk_accounting_facts_connection FOREIGN KEY (tenant_id, connection_id) REFERENCES accounting_connections(tenant_id, id),
                CONSTRAINT accounting_facts_status_check CHECK (status IN ('PENDING', 'RETRY', 'SENT', 'DEAD')),
                CONSTRAINT accounting_facts_attempts_check CHECK (attempts >= 0)
            );
            CREATE INDEX IF NOT EXISTS accounting_facts_due_idx ON accounting_facts (next_attempt_at) WHERE status IN ('PENDING', 'RETRY');
            CREATE INDEX IF NOT EXISTS accounting_facts_entry_idx ON accounting_facts (tenant_id, entry_id);

            -- 3. Aislamiento por empresa, permisos de la app y nada se borra.
            DO $$
            DECLARE t text;
            BEGIN
                FOREACH t IN ARRAY ARRAY['accounting_connections', 'accounting_facts'] LOOP
                    EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', t);
                    EXECUTE format('DROP POLICY IF EXISTS tenant_isolation ON %I', t);
                    EXECUTE format('CREATE POLICY tenant_isolation ON %I USING (tenant_id = app_tenant_id()) WITH CHECK (tenant_id = app_tenant_id())', t);
                    EXECUTE format('REVOKE ALL ON %I FROM erp_app', t);
                    EXECUTE format('GRANT SELECT, INSERT, UPDATE ON %I TO erp_app', t);
                    EXECUTE format('DROP TRIGGER IF EXISTS trg_%s_updated_at ON %I', t, t);
                    EXECUTE format('CREATE TRIGGER trg_%s_updated_at BEFORE UPDATE ON %I FOR EACH ROW EXECUTE FUNCTION set_updated_at()', t, t);
                END LOOP;
            END $$;

            -- 4. Permisos. Los reparte igual que la contabilidad: quien ve la contabilidad ve los
            --    envíos, y quien la gestiona configura la conexión.
            INSERT INTO permissions (code, name, description) VALUES
                ('accounting_sync.view', 'Ver el envío contable', 'Ver los hechos contables enviados al SaaS contable y los que fallaron.'),
                ('accounting_sync.manage', 'Gestionar el envío contable', 'Configurar la conexión con el SaaS contable, el mapeo de cuentas y reenviar hechos.'),
                ('accounting_sync.export', 'Exportar el envío contable', 'Exportar la lista de hechos contables enviados.')
            ON CONFLICT (code) DO NOTHING;

            INSERT INTO role_permissions (role_id, permission_id)
            SELECT r.id, p.id
            FROM roles r
            JOIN permissions p ON p.code LIKE 'accounting_sync.%'
            WHERE r.tenant_id IS NOT NULL AND (r.is_system OR upper(r.code) = 'ADMIN')
            ON CONFLICT DO NOTHING;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE code LIKE 'accounting_sync.%');
            DELETE FROM permissions WHERE code LIKE 'accounting_sync.%';
            DROP TABLE IF EXISTS accounting_facts;
            DROP TABLE IF EXISTS accounting_connections;
        SQL);
    }
};
