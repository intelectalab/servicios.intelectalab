<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Solicitudes de demo que llegan desde la landing («Solicitar demo»): los datos del interesado,
 * cómo y cuándo prefiere la reunión, y el seguimiento de la plataforma (estado, fecha acordada,
 * enlace y notas internas). Es de la plataforma: la maneja el usuario de la consola (erp_platform);
 * las empresas (erp_app) no la ven. No se borran: se descartan.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS demo_requests (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                contact_name varchar(200) NOT NULL,
                company varchar(250) NOT NULL,
                email varchar(255) NOT NULL,
                phone varchar(40),
                team_size varchar(40),
                interest varchar(120),
                modality varchar(10) NOT NULL DEFAULT 'VIDEO',
                preferred_date date,
                preferred_slot varchar(10),
                message varchar(2000),
                status varchar(12) NOT NULL DEFAULT 'NEW',
                scheduled_at timestamptz,
                meeting_link varchar(500),
                notes text,
                notice_sent_at timestamptz,
                confirmation_sent_at timestamptz,
                updated_by uuid,
                ip_hash varchar(64),
                user_agent varchar(255),
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT demo_requests_modality_check CHECK (modality IN ('VIDEO', 'PHONE', 'ONSITE')),
                CONSTRAINT demo_requests_slot_check CHECK (preferred_slot IS NULL OR preferred_slot IN ('MORNING', 'AFTERNOON', 'ANY')),
                CONSTRAINT demo_requests_status_check CHECK (status IN ('NEW', 'CONTACTED', 'SCHEDULED', 'DONE', 'DISCARDED')),
                CONSTRAINT demo_requests_scheduled_check CHECK (status <> 'SCHEDULED' OR scheduled_at IS NOT NULL),
                CONSTRAINT demo_requests_text_check CHECK (btrim(contact_name) <> '' AND btrim(company) <> '' AND btrim(email) <> '')
            );
            CREATE INDEX IF NOT EXISTS ix_demo_requests_status ON demo_requests (status, created_at DESC);

            CREATE OR REPLACE FUNCTION protect_demo_request() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Una solicitud de demo no se borra: se descarta' USING ERRCODE = 'check_violation';
                END IF;
                -- Lo que escribió el interesado no se cambia desde la consola.
                IF (NEW.contact_name, NEW.company, NEW.email, NEW.phone, NEW.team_size, NEW.interest, NEW.modality,
                    NEW.preferred_date, NEW.preferred_slot, NEW.message, NEW.created_at, NEW.ip_hash)
                   IS DISTINCT FROM
                   (OLD.contact_name, OLD.company, OLD.email, OLD.phone, OLD.team_size, OLD.interest, OLD.modality,
                    OLD.preferred_date, OLD.preferred_slot, OLD.message, OLD.created_at, OLD.ip_hash) THEN
                    RAISE EXCEPTION 'Los datos de la solicitud no se modifican' USING ERRCODE = 'check_violation';
                END IF;
                NEW.updated_at := clock_timestamp();
                RETURN NEW;
            END $$;
            DROP TRIGGER IF EXISTS trg_demo_requests_protect ON demo_requests;
            CREATE TRIGGER trg_demo_requests_protect BEFORE UPDATE OR DELETE ON demo_requests
                FOR EACH ROW EXECUTE FUNCTION protect_demo_request();

            REVOKE ALL ON demo_requests FROM erp_app;
            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'erp_platform') THEN
                    GRANT SELECT, INSERT, UPDATE ON demo_requests TO erp_platform;
                END IF;
            END $$;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS demo_requests; DROP FUNCTION IF EXISTS protect_demo_request();');
    }
};
