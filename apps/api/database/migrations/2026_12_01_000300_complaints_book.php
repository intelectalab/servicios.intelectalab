<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Libro de Reclamaciones virtual de la plataforma (Ley 29571 y su reglamento): cada hoja con su
 * número correlativo, los datos del proveedor tal como estaban al registrarla, los del consumidor
 * y su reclamo o queja, y la respuesta. La hoja no se modifica ni se borra (se conserva al menos
 * 2 años): solo se agrega la respuesta, una vez. La maneja el usuario de la consola (erp_platform).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS complaint_sheets (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                number integer NOT NULL,
                code varchar(20) NOT NULL,
                provider_name varchar(200) NOT NULL,
                provider_ruc varchar(11) NOT NULL,
                provider_address varchar(300) NOT NULL,
                consumer_name varchar(200) NOT NULL,
                consumer_document varchar(40) NOT NULL,
                consumer_email varchar(255) NOT NULL,
                consumer_phone varchar(40) NOT NULL,
                consumer_address varchar(300),
                guardian varchar(200),
                item_type varchar(120) NOT NULL,
                amount numeric(14,2),
                item_description varchar(500),
                kind varchar(10) NOT NULL,
                detail text NOT NULL,
                request text NOT NULL,
                status varchar(10) NOT NULL DEFAULT 'PENDING',
                due_date date NOT NULL,
                response text,
                responded_at timestamptz,
                responded_by uuid,
                copy_sent_at timestamptz,
                response_sent_at timestamptz,
                ip_hash varchar(64),
                user_agent varchar(255),
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT complaint_sheets_number_unique UNIQUE (number),
                CONSTRAINT complaint_sheets_code_unique UNIQUE (code),
                CONSTRAINT complaint_sheets_kind_check CHECK (kind IN ('RECLAMO', 'QUEJA')),
                CONSTRAINT complaint_sheets_status_check CHECK (status IN ('PENDING', 'ANSWERED')),
                CONSTRAINT complaint_sheets_answer_check CHECK ((status = 'ANSWERED') = (response IS NOT NULL AND responded_at IS NOT NULL)),
                CONSTRAINT complaint_sheets_amount_check CHECK (amount IS NULL OR amount >= 0),
                CONSTRAINT complaint_sheets_text_check CHECK (btrim(detail) <> '' AND btrim(request) <> '' AND btrim(consumer_name) <> '')
            );
            CREATE INDEX IF NOT EXISTS ix_complaint_sheets_status ON complaint_sheets (status, due_date);

            -- La hoja registrada no cambia: solo se agrega la respuesta (una vez) y la fecha de los envíos.
            CREATE OR REPLACE FUNCTION protect_complaint_sheet() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Una hoja del Libro de Reclamaciones no se borra' USING ERRCODE = 'check_violation';
                END IF;
                IF (NEW.number, NEW.code, NEW.provider_name, NEW.provider_ruc, NEW.provider_address, NEW.consumer_name, NEW.consumer_document,
                    NEW.consumer_email, NEW.consumer_phone, NEW.consumer_address, NEW.guardian, NEW.item_type, NEW.amount, NEW.item_description,
                    NEW.kind, NEW.detail, NEW.request, NEW.due_date, NEW.created_at, NEW.ip_hash)
                   IS DISTINCT FROM
                   (OLD.number, OLD.code, OLD.provider_name, OLD.provider_ruc, OLD.provider_address, OLD.consumer_name, OLD.consumer_document,
                    OLD.consumer_email, OLD.consumer_phone, OLD.consumer_address, OLD.guardian, OLD.item_type, OLD.amount, OLD.item_description,
                    OLD.kind, OLD.detail, OLD.request, OLD.due_date, OLD.created_at, OLD.ip_hash) THEN
                    RAISE EXCEPTION 'La hoja registrada no se modifica' USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.status = 'ANSWERED' AND (NEW.response IS DISTINCT FROM OLD.response OR NEW.responded_at IS DISTINCT FROM OLD.responded_at OR NEW.status <> 'ANSWERED') THEN
                    RAISE EXCEPTION 'La respuesta enviada no se modifica' USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END $$;
            DROP TRIGGER IF EXISTS trg_complaint_sheets_protect ON complaint_sheets;
            CREATE TRIGGER trg_complaint_sheets_protect BEFORE UPDATE OR DELETE ON complaint_sheets
                FOR EACH ROW EXECUTE FUNCTION protect_complaint_sheet();

            REVOKE ALL ON complaint_sheets FROM erp_app;
            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'erp_platform') THEN
                    GRANT SELECT, INSERT, UPDATE ON complaint_sheets TO erp_platform;
                END IF;
            END $$;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS complaint_sheets; DROP FUNCTION IF EXISTS protect_complaint_sheet();');
    }
};
