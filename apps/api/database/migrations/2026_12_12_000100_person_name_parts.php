<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nombres, apellido paterno y apellido materno en cajas separadas (personas y leads del CRM).
 *
 * Aditiva: no borra ni renombra nada.
 *  - persons: paternal_surname, maternal_surname, names_need_review y display_name
 *    («Paterno Materno, Nombres», columna generada). family_name sigue existiendo y la mantiene
 *    un disparador («Paterno Materno»): todo lo que hoy lee o busca family_name sigue igual, y
 *    quien todavía escriba solo family_name (la sincronización de RRHH) también.
 *  - crm_leads: given_names, paternal_surname, maternal_surname y names_need_review. person_name
 *    pasa a llenarse solo con «Paterno Materno, Nombres» cuando se escriben las partes.
 *
 * Reparto de lo que ya existe (split_surnames): un apellido → paterno; dos palabras sin partículas
 * («Gamboa Quispe») → paterno y materno; lo demás («de la Cruz», tres palabras, vacío) → todo en el
 * paterno y la persona queda «por revisar». En los leads no se sabe qué parte es nombre: el nombre
 * completo va al apellido paterno y el lead queda «por revisar». Nada se adivina ni se pierde.
 *
 * Se ejecuta con el usuario dueño (erp_user), que no está sujeto a RLS.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.split_surnames(value text,
                OUT paternal text, OUT maternal text, OUT needs_review boolean)
            LANGUAGE plpgsql IMMUTABLE AS $$
            DECLARE
                clean text := btrim(regexp_replace(coalesce(value, ''), '\s+', ' ', 'g'));
                words text[];
                particles text[] := ARRAY['de','del','la','las','los','y','e','da','das','do','dos','di','van','von','der','mc','mac','san','santa'];
            BEGIN
                IF clean IN ('', '-', '—') THEN
                    paternal := ''; maternal := NULL; needs_review := true; RETURN;
                END IF;
                words := string_to_array(clean, ' ');
                IF array_length(words, 1) = 1 THEN
                    paternal := clean; maternal := NULL; needs_review := false;
                ELSIF array_length(words, 1) = 2 AND NOT (lower(words[1]) = ANY (particles)) AND NOT (lower(words[2]) = ANY (particles)) THEN
                    paternal := words[1]; maternal := words[2]; needs_review := false;
                ELSE
                    paternal := clean; maternal := NULL; needs_review := true;
                END IF;
            END $$;

            -- Personas
            ALTER TABLE persons ADD COLUMN IF NOT EXISTS paternal_surname varchar(255);
            ALTER TABLE persons ADD COLUMN IF NOT EXISTS maternal_surname varchar(255);
            ALTER TABLE persons ADD COLUMN IF NOT EXISTS names_need_review boolean NOT NULL DEFAULT false;

            UPDATE persons p
               SET paternal_surname = s.paternal, maternal_surname = s.maternal, names_need_review = s.needs_review
              FROM (SELECT party_id, (split_surnames(family_name)).* FROM persons) s
             WHERE s.party_id = p.party_id AND p.paternal_surname IS NULL;

            -- family_name = «Paterno Materno», siempre al día. Quien escribe solo family_name (código
            -- anterior) recibe el mismo reparto que la migración, con su «por revisar».
            CREATE OR REPLACE FUNCTION public.persons_name_parts() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                parts record;
                from_family boolean;
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    from_family := NEW.paternal_surname IS NULL;
                ELSE
                    from_family := NEW.paternal_surname IS NOT DISTINCT FROM OLD.paternal_surname
                        AND NEW.maternal_surname IS NOT DISTINCT FROM OLD.maternal_surname
                        AND NEW.family_name IS DISTINCT FROM OLD.family_name;
                END IF;
                IF from_family THEN
                    parts := split_surnames(NEW.family_name);
                    NEW.paternal_surname := parts.paternal;
                    NEW.maternal_surname := parts.maternal;
                    NEW.names_need_review := NEW.names_need_review OR parts.needs_review;
                END IF;
                NEW.given_names := btrim(coalesce(NEW.given_names, ''));
                NEW.paternal_surname := btrim(coalesce(NEW.paternal_surname, ''));
                NEW.maternal_surname := nullif(btrim(coalesce(NEW.maternal_surname, '')), '');
                NEW.family_name := btrim(NEW.paternal_surname || ' ' || coalesce(NEW.maternal_surname, ''));
                RETURN NEW;
            END $$;

            DROP TRIGGER IF EXISTS trg_persons_name_parts ON persons;
            CREATE TRIGGER trg_persons_name_parts BEFORE INSERT OR UPDATE ON persons
                FOR EACH ROW EXECUTE FUNCTION public.persons_name_parts();

            ALTER TABLE persons ALTER COLUMN paternal_surname SET NOT NULL;

            ALTER TABLE persons ADD COLUMN IF NOT EXISTS display_name text GENERATED ALWAYS AS (
                CASE
                    WHEN btrim(family_name) = '' THEN btrim(given_names)
                    WHEN btrim(given_names) = '' THEN btrim(family_name)
                    ELSE btrim(family_name) || ', ' || btrim(given_names)
                END) STORED;

            -- Leads del CRM
            ALTER TABLE crm_leads ADD COLUMN IF NOT EXISTS given_names varchar(255);
            ALTER TABLE crm_leads ADD COLUMN IF NOT EXISTS paternal_surname varchar(255);
            ALTER TABLE crm_leads ADD COLUMN IF NOT EXISTS maternal_surname varchar(255);
            ALTER TABLE crm_leads ADD COLUMN IF NOT EXISTS names_need_review boolean NOT NULL DEFAULT false;

            -- Sin el disparador de updated_at: repartir no es una edición del lead.
            ALTER TABLE crm_leads DISABLE TRIGGER trg_crm_leads_updated_at;
            UPDATE crm_leads
               SET paternal_surname = btrim(regexp_replace(person_name, '\s+', ' ', 'g')), names_need_review = true
             WHERE nullif(btrim(person_name), '') IS NOT NULL AND paternal_surname IS NULL AND given_names IS NULL;
            ALTER TABLE crm_leads ENABLE TRIGGER trg_crm_leads_updated_at;

            -- person_name = «Paterno Materno, Nombres» cuando se escriben las partes. Quien escribe solo
            -- person_name (formularios públicos, código anterior) deja el texto entero en el paterno, por revisar.
            CREATE OR REPLACE FUNCTION public.crm_leads_name_parts() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                parts_changed boolean;
                surnames text;
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    parts_changed := coalesce(NEW.given_names, NEW.paternal_surname, NEW.maternal_surname) IS NOT NULL;
                ELSE
                    parts_changed := NEW.given_names IS DISTINCT FROM OLD.given_names
                        OR NEW.paternal_surname IS DISTINCT FROM OLD.paternal_surname
                        OR NEW.maternal_surname IS DISTINCT FROM OLD.maternal_surname;
                END IF;

                IF parts_changed THEN
                    NEW.given_names := nullif(btrim(coalesce(NEW.given_names, '')), '');
                    NEW.paternal_surname := nullif(btrim(coalesce(NEW.paternal_surname, '')), '');
                    NEW.maternal_surname := nullif(btrim(coalesce(NEW.maternal_surname, '')), '');
                    surnames := nullif(btrim(coalesce(NEW.paternal_surname, '') || ' ' || coalesce(NEW.maternal_surname, '')), '');
                    NEW.person_name := CASE
                        WHEN surnames IS NULL THEN NEW.given_names
                        WHEN NEW.given_names IS NULL THEN surnames
                        ELSE surnames || ', ' || NEW.given_names
                    END;
                ELSIF (TG_OP = 'INSERT' OR NEW.person_name IS DISTINCT FROM OLD.person_name) THEN
                    NEW.person_name := nullif(btrim(regexp_replace(coalesce(NEW.person_name, ''), '\s+', ' ', 'g')), '');
                    NEW.given_names := NULL;
                    NEW.paternal_surname := NEW.person_name;
                    NEW.maternal_surname := NULL;
                    NEW.names_need_review := NEW.person_name IS NOT NULL;
                END IF;
                RETURN NEW;
            END $$;

            DROP TRIGGER IF EXISTS trg_crm_leads_name_parts ON crm_leads;
            CREATE TRIGGER trg_crm_leads_name_parts BEFORE INSERT OR UPDATE ON crm_leads
                FOR EACH ROW EXECUTE FUNCTION public.crm_leads_name_parts();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_crm_leads_name_parts ON crm_leads;
            DROP FUNCTION IF EXISTS public.crm_leads_name_parts();
            ALTER TABLE crm_leads DROP COLUMN IF EXISTS names_need_review;
            ALTER TABLE crm_leads DROP COLUMN IF EXISTS maternal_surname;
            ALTER TABLE crm_leads DROP COLUMN IF EXISTS paternal_surname;
            ALTER TABLE crm_leads DROP COLUMN IF EXISTS given_names;

            DROP TRIGGER IF EXISTS trg_persons_name_parts ON persons;
            DROP FUNCTION IF EXISTS public.persons_name_parts();
            ALTER TABLE persons DROP COLUMN IF EXISTS display_name;
            ALTER TABLE persons DROP COLUMN IF EXISTS names_need_review;
            ALTER TABLE persons DROP COLUMN IF EXISTS maternal_surname;
            ALTER TABLE persons DROP COLUMN IF EXISTS paternal_surname;
            DROP FUNCTION IF EXISTS public.split_surnames(text);
        SQL);
    }
};
