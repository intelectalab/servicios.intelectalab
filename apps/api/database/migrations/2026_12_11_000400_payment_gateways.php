<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pasarelas de pago para el botón «Pagar en línea» del portal: Izipay, Mercado Pago y PayPal.
 *
 * - `payment_gateway_connections`: una por empresa y proveedor, con sus credenciales en el
 *   Credential Vault y su entorno (prueba o producción). La empresa puede tener varias activas y
 *   el cliente elige en el portal.
 * - `payment_intents`: el intento de pago de un comprobante. Nace CREATED, pasa a PENDING cuando
 *   el cliente va a la pasarela y a PAID solo cuando el proveedor lo confirma de verdad. Un
 *   comprobante no se paga dos veces: al confirmarse queda atado al cobro que generó.
 * - `payment_webhook_events`: lo que ya llegó del proveedor. Las pasarelas reintentan sus avisos,
 *   así que el mismo aviso puede llegar varias veces; esta tabla hace que solo cuente una.
 *
 * El dinero no se mueve aquí: al confirmarse, el intento crea un cobro (`payments`, método
 * PASARELA, origen PORTAL) y se aplica a cuentas por cobrar con `PaymentApplication`, la misma
 * ruta que usa la pantalla de Cobros.
 *
 * Se ejecuta con el usuario dueño de las tablas (erp_user).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- 1. Conexión por empresa y proveedor.
            CREATE TABLE IF NOT EXISTS payment_gateway_connections (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                provider varchar(20) NOT NULL,
                status varchar(10) NOT NULL DEFAULT 'INACTIVE',
                environment varchar(12) NOT NULL DEFAULT 'TEST',
                -- Identificador público del comercio (usuario de la tienda, client id…): no es secreto.
                merchant_id varchar(200),
                -- Clave pública que el navegador necesita para dibujar el formulario (Izipay).
                public_key varchar(300),
                -- Secretos, siempre en el Credential Vault: aquí solo su id.
                secret_credential_id uuid REFERENCES credential_records(id) ON DELETE SET NULL,
                webhook_credential_id uuid REFERENCES credential_records(id) ON DELETE SET NULL,
                configuration jsonb NOT NULL DEFAULT '{}'::jsonb,
                activated_at timestamptz,
                deactivated_at timestamptz,
                last_event_at timestamptz,
                created_by uuid REFERENCES users(id) ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT payment_gateway_connections_key UNIQUE (tenant_id, provider),
                CONSTRAINT payment_gateway_connections_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT payment_gateway_connections_provider_check CHECK (provider IN ('izipay', 'mercadopago', 'paypal')),
                CONSTRAINT payment_gateway_connections_status_check CHECK (status IN ('ACTIVE', 'INACTIVE')),
                CONSTRAINT payment_gateway_connections_env_check CHECK (environment IN ('TEST', 'PRODUCTION'))
            );

            -- 2. Intento de pago de un comprobante.
            CREATE TABLE IF NOT EXISTS payment_intents (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                connection_id uuid NOT NULL,
                provider varchar(20) NOT NULL,
                invoice_id uuid NOT NULL,
                customer_id uuid NOT NULL,
                -- Referencia propia que viaja a la pasarela y vuelve en su aviso.
                reference varchar(60) NOT NULL,
                amount numeric(18,2) NOT NULL,
                currency varchar(10) NOT NULL DEFAULT 'PEN',
                status varchar(12) NOT NULL DEFAULT 'CREATED',
                -- Identificador del lado del proveedor (orden, preferencia, transacción).
                provider_reference varchar(200),
                -- El cobro que se creó al confirmarse. Mientras sea null, el dinero no entró.
                payment_id uuid,
                portal_user_id uuid,
                failure_reason varchar(500),
                raw jsonb NOT NULL DEFAULT '{}'::jsonb,
                expires_at timestamptz,
                paid_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT payment_intents_reference_key UNIQUE (tenant_id, reference),
                CONSTRAINT fk_payment_intents_connection FOREIGN KEY (tenant_id, connection_id) REFERENCES payment_gateway_connections(tenant_id, id),
                CONSTRAINT payment_intents_status_check CHECK (status IN ('CREATED', 'PENDING', 'PAID', 'FAILED', 'CANCELLED', 'EXPIRED')),
                CONSTRAINT payment_intents_amount_check CHECK (amount > 0),
                CONSTRAINT payment_intents_currency_check CHECK (currency IN ('PEN', 'USD')),
                -- Pagado exige su cobro y su hora: no hay "pagado" sin dinero detrás.
                CONSTRAINT payment_intents_paid_check CHECK ((status = 'PAID') = (payment_id IS NOT NULL AND paid_at IS NOT NULL))
            );
            CREATE INDEX IF NOT EXISTS payment_intents_invoice_idx ON payment_intents (tenant_id, invoice_id);
            CREATE INDEX IF NOT EXISTS payment_intents_provider_ref_idx ON payment_intents (tenant_id, provider, provider_reference);
            -- Un comprobante no tiene dos intentos pagados.
            CREATE UNIQUE INDEX IF NOT EXISTS payment_intents_one_paid_idx ON payment_intents (tenant_id, invoice_id) WHERE status = 'PAID';

            -- 3. Avisos ya recibidos, para que un reintento del proveedor no cobre dos veces.
            CREATE TABLE IF NOT EXISTS payment_webhook_events (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                provider varchar(20) NOT NULL,
                external_id varchar(200) NOT NULL,
                intent_id uuid,
                outcome varchar(12),
                received_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT payment_webhook_events_key UNIQUE (provider, external_id),
                CONSTRAINT payment_webhook_events_provider_check CHECK (provider IN ('izipay', 'mercadopago', 'paypal'))
            );

            -- 4. Aislamiento por empresa y permisos de la app. Las tres tablas van con RLS: el aviso
            --    de la pasarela llega sin sesión, pero la empresa se conoce por la conexión de la URL
            --    (payment_connection_tenant) antes de guardar nada. La clave única de
            --    `payment_webhook_events` sigue frenando el duplicado aunque RLS oculte la fila.
            DO $$
            DECLARE t text;
            BEGIN
                FOREACH t IN ARRAY ARRAY['payment_gateway_connections', 'payment_intents', 'payment_webhook_events'] LOOP
                    EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', t);
                    EXECUTE format('DROP POLICY IF EXISTS tenant_isolation ON %I', t);
                    EXECUTE format('CREATE POLICY tenant_isolation ON %I USING (tenant_id = app_tenant_id()) WITH CHECK (tenant_id = app_tenant_id())', t);
                    EXECUTE format('REVOKE ALL ON %I FROM erp_app', t);
                    EXECUTE format('GRANT SELECT, INSERT, UPDATE ON %I TO erp_app', t);
                    -- payment_webhook_events no tiene updated_at.
                    IF t <> 'payment_webhook_events' THEN
                        EXECUTE format('DROP TRIGGER IF EXISTS trg_%s_updated_at ON %I', t, t);
                        EXECUTE format('CREATE TRIGGER trg_%s_updated_at BEFORE UPDATE ON %I FOR EACH ROW EXECUTE FUNCTION set_updated_at()', t, t);
                    END IF;
                END LOOP;
            END $$;

            -- 5. El aviso llega sin sesión: solo así se sabe de qué empresa es (y nada más).
            CREATE OR REPLACE FUNCTION payment_connection_tenant(p_provider varchar, p_connection uuid) RETURNS uuid
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public AS $$
                SELECT tenant_id FROM payment_gateway_connections
                WHERE id = p_connection AND provider = p_provider AND status = 'ACTIVE';
            $$;
            REVOKE ALL ON FUNCTION payment_connection_tenant(varchar, uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION payment_connection_tenant(varchar, uuid) TO erp_app;

            -- 6. Permisos de configuración. Cobrar en línea lo configura quien responde por Finanzas.
            INSERT INTO permissions (code, name, description) VALUES
                ('payment_gateways.view', 'Ver las pasarelas de pago', 'Ver qué pasarelas están conectadas y los intentos de pago del portal.'),
                ('payment_gateways.manage', 'Gestionar las pasarelas de pago', 'Conectar, activar y desactivar Izipay, Mercado Pago o PayPal y sus credenciales.')
            ON CONFLICT (code) DO NOTHING;

            INSERT INTO role_permissions (role_id, permission_id)
            SELECT r.id, p.id
            FROM roles r
            JOIN permissions p ON p.code LIKE 'payment_gateways.%'
            WHERE r.tenant_id IS NOT NULL AND (r.is_system OR upper(r.code) = 'ADMIN')
            ON CONFLICT DO NOTHING;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE code LIKE 'payment_gateways.%');
            DELETE FROM permissions WHERE code LIKE 'payment_gateways.%';
            DROP FUNCTION IF EXISTS payment_connection_tenant(varchar, uuid);
            DROP TABLE IF EXISTS payment_webhook_events;
            DROP TABLE IF EXISTS payment_intents;
            DROP TABLE IF EXISTS payment_gateway_connections;
        SQL);
    }
};
