<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Blog de la landing y boletín (de la plataforma, no de una empresa). Los escriben los
 * superadmins desde la consola; la landing y las páginas /blog los leen publicados. Los maneja
 * el usuario de la consola (erp_platform): la app de las empresas (erp_app) no tiene acceso.
 * Los 3 artículos de ejemplo de la landing quedan como borradores.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS blog_posts (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                slug varchar(120) NOT NULL,
                title varchar(160) NOT NULL,
                excerpt varchar(300) NOT NULL DEFAULT '',
                tag varchar(40),
                cover_image varchar(120),
                body_html text NOT NULL DEFAULT '',
                author_name varchar(120),
                reading_minutes smallint NOT NULL DEFAULT 1,
                status varchar(12) NOT NULL DEFAULT 'DRAFT',
                published_at timestamptz,
                lock_version integer NOT NULL DEFAULT 0,
                -- Quién lo creó o editó (superadmin); sin llave a users, como la auditoría de la plataforma.
                created_by uuid,
                updated_by uuid,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT blog_posts_slug_unique UNIQUE (slug),
                CONSTRAINT blog_posts_slug_check CHECK (slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$'),
                CONSTRAINT blog_posts_title_check CHECK (btrim(title) <> ''),
                CONSTRAINT blog_posts_status_check CHECK (status IN ('DRAFT', 'PUBLISHED')),
                -- Publicado = con fecha (si es futura, queda programado hasta esa fecha).
                CONSTRAINT blog_posts_published_check CHECK (status <> 'PUBLISHED' OR published_at IS NOT NULL),
                CONSTRAINT blog_posts_cover_check CHECK (cover_image IS NULL OR cover_image ~ '^[0-9a-f-]{36}\.(webp|jpg|png)$'),
                CONSTRAINT blog_posts_reading_check CHECK (reading_minutes BETWEEN 1 AND 240)
            );
            CREATE INDEX IF NOT EXISTS ix_blog_posts_published ON blog_posts (status, published_at DESC);

            CREATE TABLE IF NOT EXISTS newsletter_subscribers (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                email varchar(255) NOT NULL,
                consent_text text NOT NULL,
                consent_at timestamptz NOT NULL DEFAULT now(),
                unsubscribe_token varchar(64) NOT NULL,
                unsubscribed_at timestamptz,
                source varchar(40) NOT NULL DEFAULT 'landing',
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT newsletter_email_lower CHECK (email = lower(email) AND email ~ '^[^@\s]+@[^@\s]+\.[^@\s]+$'),
                CONSTRAINT newsletter_email_unique UNIQUE (email),
                CONSTRAINT newsletter_token_unique UNIQUE (unsubscribe_token)
            );

            REVOKE ALL ON blog_posts, newsletter_subscribers FROM erp_app;
            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'erp_platform') THEN
                    GRANT SELECT, INSERT, UPDATE, DELETE ON blog_posts, newsletter_subscribers TO erp_platform;
                END IF;
            END $$;

            INSERT INTO blog_posts (slug, title, excerpt, tag, body_html, reading_minutes, status) VALUES
              ('repuestos-por-tecnico-como-cargar-cada-material-a-su-orden',
               'Repuestos por técnico: cómo cargar cada material a su orden',
               'Almacenes móviles, kárdex valorizado y consumo por orden para que ningún repuesto quede sin facturar.',
               'Inventario', '<p>Borrador de ejemplo: escribe aquí el artículo.</p>', 8, 'DRAFT'),
              ('como-definir-tiempos-de-respuesta-que-si-puede-cumplir',
               'Cómo definir tiempos de respuesta que sí puede cumplir',
               'Criterios para pactar SLA por tipo de cliente y medirlos sin hojas de cálculo.',
               'Operaciones', '<p>Borrador de ejemplo: escribe aquí el artículo.</p>', 6, 'DRAFT'),
              ('conciliacion-bancaria-de-dos-dias-a-diez-minutos-al-mes',
               'Conciliación bancaria: de dos días a diez minutos al mes',
               'Cómo cruzar extractos con cobros y pagos sin trabajo manual.',
               'Tesorería', '<p>Borrador de ejemplo: escribe aquí el artículo.</p>', 5, 'DRAFT')
            ON CONFLICT (slug) DO NOTHING;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS newsletter_subscribers; DROP TABLE IF EXISTS blog_posts;');
    }
};
