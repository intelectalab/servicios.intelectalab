<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Superadmin que ingresa a la consola sin código de verificación (lo pidió gerencia).
 *
 * De fábrica el código sigue siendo obligatorio. Otro superadmin (o la misma persona) puede
 * quitárselo a una cuenta concreta desde «Usuarios SuperAdmin».
 * - platform_session_user: también vale la sesión sin código de una cuenta eximida.
 * - guard_super_admin_mfa_exempt: la exención solo la pone una sesión de superadmin que sí pasó
 *   el código, y solo sobre un superadmin. Una sesión sin código no puede eximir a nadie.
 * Nada cambia para nadie al correrla. Se ejecuta con erp_user.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('ALTER TABLE users ADD COLUMN IF NOT EXISTS mfa_exempt boolean NOT NULL DEFAULT false;');
        $this->sessionUser('(t.mfa OR u.mfa_exempt)');
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.guard_super_admin_mfa_exempt()
            RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path TO 'public'
            AS $fn$
            BEGIN
                IF NOT NEW.is_super_admin THEN
                    RAISE EXCEPTION 'Solo una cuenta de superadmin puede ingresar a la consola sin código.' USING ERRCODE = '42501';
                END IF;
                IF platform_session_user() IS NULL OR NOT EXISTS (
                    SELECT 1 FROM personal_access_tokens
                    WHERE id = current_setting('app.platform_token', true)::bigint AND mfa
                ) THEN
                    RAISE EXCEPTION 'Quitar el código exige una sesión de superadmin verificada en dos pasos.' USING ERRCODE = '42501';
                END IF;
                RETURN NEW;
            END
            $fn$;
            REVOKE ALL ON FUNCTION public.guard_super_admin_mfa_exempt() FROM PUBLIC;

            DROP TRIGGER IF EXISTS trg_users_mfa_exempt_insert ON users;
            CREATE TRIGGER trg_users_mfa_exempt_insert BEFORE INSERT ON users
                FOR EACH ROW WHEN (NEW.mfa_exempt) EXECUTE FUNCTION guard_super_admin_mfa_exempt();
            DROP TRIGGER IF EXISTS trg_users_mfa_exempt_update ON users;
            CREATE TRIGGER trg_users_mfa_exempt_update BEFORE UPDATE ON users
                FOR EACH ROW WHEN (NEW.mfa_exempt AND NOT OLD.mfa_exempt) EXECUTE FUNCTION guard_super_admin_mfa_exempt();
        SQL);
    }

    public function down(): void
    {
        $this->sessionUser('t.mfa');
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_users_mfa_exempt_insert ON users;
            DROP TRIGGER IF EXISTS trg_users_mfa_exempt_update ON users;
            DROP FUNCTION IF EXISTS public.guard_super_admin_mfa_exempt();
            ALTER TABLE users DROP COLUMN IF EXISTS mfa_exempt;
        SQL);
    }

    /** Superadmin activo de la sesión indicada en app.platform_token (conserva dueño y permisos). */
    private function sessionUser(string $verified): void
    {
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION public.platform_session_user()
            RETURNS uuid
            LANGUAGE plpgsql STABLE SECURITY DEFINER
            SET search_path TO 'public'
            AS \$fn\$
            DECLARE
                v_token text := current_setting('app.platform_token', true);
                v_user uuid;
            BEGIN
                IF v_token IS NULL OR v_token !~ '^[0-9]{1,18}\$' THEN
                    RETURN NULL;
                END IF;
                SELECT u.id INTO v_user
                FROM personal_access_tokens t
                JOIN users u ON u.id = t.tokenable_id
                WHERE t.id = v_token::bigint
                  AND {$verified}
                  AND (t.expires_at IS NULL OR t.expires_at > (now() AT TIME ZONE 'UTC'))
                  AND u.is_super_admin AND u.status = 'ACTIVE';
                RETURN v_user;
            END
            \$fn\$;
        SQL);
    }
};
