<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Consola → Plataforma → Errores del sistema: fallas de la API, de las pantallas y de las tareas
 * automáticas. Una fila por falla (huella): las repetidas suman. La maneja solo el usuario de la
 * consola (erp_platform); las empresas no la ven ni la escriben. Solo añade; corre con erp_user.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS platform_errors (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                fingerprint varchar(64) NOT NULL,
                source varchar(10) NOT NULL,
                status varchar(10) NOT NULL DEFAULT 'OPEN',
                message varchar(500) NOT NULL,
                exception_class varchar(160),
                route varchar(300) NOT NULL,
                host varchar(160),
                target_tenant_id uuid,
                tenant_name varchar(200),
                http_status smallint,
                user_agent varchar(300),
                stack text,
                version varchar(20),
                occurrences integer NOT NULL DEFAULT 1,
                first_seen_at timestamptz NOT NULL DEFAULT now(),
                last_seen_at timestamptz NOT NULL DEFAULT now(),
                last_notified_at timestamptz,
                resolved_at timestamptz,
                resolved_by_name varchar(150),
                note varchar(500),
                CONSTRAINT platform_errors_fingerprint_unique UNIQUE (fingerprint),
                CONSTRAINT platform_errors_source_check CHECK (source IN ('WEB', 'API', 'TASK')),
                CONSTRAINT platform_errors_status_check CHECK (status IN ('OPEN', 'RESOLVED', 'IGNORED')),
                CONSTRAINT platform_errors_occurrences_check CHECK (occurrences >= 1)
            );
            CREATE INDEX IF NOT EXISTS ix_platform_errors_status ON platform_errors (status, last_seen_at DESC);

            -- La consola no lee la tabla de empresas: esta función le da solo el nombre de una.
            CREATE OR REPLACE FUNCTION platform_error_tenant(p_id uuid, p_slug text)
            RETURNS TABLE (id uuid, name text)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp AS $$
                SELECT t.id, t.name::text FROM tenants t
                WHERE (p_id IS NOT NULL AND t.id = p_id)
                   OR (p_id IS NULL AND p_slug IS NOT NULL AND (lower(t.login_slug::text) = lower(p_slug) OR lower(t.subdomain_ready::text) = lower(p_slug)))
                LIMIT 1
            $$;

            REVOKE ALL ON platform_errors FROM PUBLIC, erp_app;
            REVOKE ALL ON FUNCTION platform_error_tenant(uuid, text) FROM PUBLIC;
            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'erp_platform') THEN
                    GRANT SELECT, INSERT, UPDATE, DELETE ON platform_errors TO erp_platform;
                    GRANT EXECUTE ON FUNCTION platform_error_tenant(uuid, text) TO erp_platform;
                END IF;
            END $$;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS platform_errors; DROP FUNCTION IF EXISTS platform_error_tenant(uuid, text);');
    }
};
