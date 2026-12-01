<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Avisos al celular del portal (Web Push, HU-POR-PWA): cada celular o navegador donde un usuario
 * del portal activó los avisos. Se borra al desactivarlos, al salir de esa cuenta o cuando el
 * navegador informa que la suscripción ya no existe.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS portal_push_subscriptions (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                portal_user_id uuid NOT NULL REFERENCES portal_users(id) ON DELETE CASCADE,
                endpoint text NOT NULL,
                p256dh text NOT NULL,
                auth text NOT NULL,
                user_agent varchar(255),
                created_at timestamptz NOT NULL DEFAULT now(),
                last_sent_at timestamptz,
                CONSTRAINT portal_push_endpoint_https CHECK (endpoint ~ '^https://' AND length(endpoint) <= 2000),
                CONSTRAINT portal_push_keys_check CHECK (length(p256dh) BETWEEN 40 AND 200 AND length(auth) BETWEEN 10 AND 100)
            );
            CREATE UNIQUE INDEX IF NOT EXISTS ux_portal_push_endpoint ON portal_push_subscriptions (tenant_id, endpoint);
            CREATE INDEX IF NOT EXISTS ix_portal_push_user ON portal_push_subscriptions (tenant_id, portal_user_id);

            ALTER TABLE portal_push_subscriptions ENABLE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS tenant_isolation ON portal_push_subscriptions;
            CREATE POLICY tenant_isolation ON portal_push_subscriptions
                USING (tenant_id = app_tenant_id()) WITH CHECK (tenant_id = app_tenant_id());

            REVOKE ALL ON portal_push_subscriptions FROM erp_app;
            GRANT SELECT, INSERT, UPDATE, DELETE ON portal_push_subscriptions TO erp_app;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS portal_push_subscriptions');
    }
};
