<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Documentos legales de IntelectaERP (de la plataforma, no de una empresa): términos del servicio,
 * política de privacidad, política de cookies y nivel de servicio. La consola los redacta y publica;
 * la página los muestra en /terminos, /privacidad, /cookies y /nivel-de-servicio.
 *
 *  - legal_documents: cada cambio es una versión nueva (borrador → publicada → reemplazada). Una
 *    publicada no se modifica nunca, solo se reemplaza, para poder demostrar qué texto aceptó cada
 *    empresa. Una sola publicada y un solo borrador por tipo. Mientras no la revise un abogado, la
 *    página la muestra con el aviso «pendiente de revisión legal».
 *  - legal_acceptances: qué versión aceptó cada empresa al registrarse, cuándo, desde qué IP y
 *    navegador. Solo inserción. Es un dato de la plataforma (su contrato con la empresa), por eso la
 *    empresa va en `registered_tenant_id` y no en `tenant_id`: no es información que la empresa vea.
 *
 * Permisos: todo pasa por el usuario de la consola (erp_platform), como el blog: la página lee lo
 * publicado y el registro guarda la aceptación por esa conexión. La app de las empresas (erp_app)
 * no tiene acceso. La empresa aceptante va sin llave foránea: se guarda en la transacción de la
 * consola, antes de que la del registro confirme la empresa.
 *
 * Las primeras versiones salen de los resúmenes que ya tenía la landing, ampliados; quedan
 * publicadas pero sin revisión legal, con los datos que falten entre [CORCHETES].
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS legal_documents (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                kind varchar(12) NOT NULL,
                version integer NOT NULL,
                title varchar(160) NOT NULL,
                body_html text NOT NULL DEFAULT '',
                change_summary varchar(300),
                status varchar(12) NOT NULL DEFAULT 'DRAFT',
                legal_reviewed boolean NOT NULL DEFAULT false,
                reviewed_at timestamptz,
                reviewed_by uuid,
                reviewed_by_name varchar(255),
                published_at timestamptz,
                published_by uuid,
                published_by_name varchar(255),
                replaced_at timestamptz,
                lock_version integer NOT NULL DEFAULT 0,
                created_by uuid,
                updated_by uuid,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT legal_documents_kind_check CHECK (kind IN ('TERMS', 'PRIVACY', 'COOKIES', 'SLA')),
                CONSTRAINT legal_documents_version_check CHECK (version >= 1),
                CONSTRAINT legal_documents_title_check CHECK (btrim(title) <> ''),
                CONSTRAINT legal_documents_status_check CHECK (status IN ('DRAFT', 'PUBLISHED', 'REPLACED')),
                CONSTRAINT legal_documents_published_check CHECK (status = 'DRAFT' OR published_at IS NOT NULL),
                CONSTRAINT legal_documents_replaced_check CHECK (status <> 'REPLACED' OR replaced_at IS NOT NULL),
                CONSTRAINT legal_documents_reviewed_check CHECK (NOT legal_reviewed OR reviewed_at IS NOT NULL),
                CONSTRAINT legal_documents_version_unique UNIQUE (kind, version)
            );

            -- Una sola versión publicada y un solo borrador por tipo.
            CREATE UNIQUE INDEX IF NOT EXISTS legal_documents_one_published ON legal_documents (kind) WHERE status = 'PUBLISHED';
            CREATE UNIQUE INDEX IF NOT EXISTS legal_documents_one_draft ON legal_documents (kind) WHERE status = 'DRAFT';

            -- Lo publicado no cambia (ni texto, ni título, ni número), no vuelve a borrador y no se borra.
            CREATE OR REPLACE FUNCTION legal_documents_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.status <> 'DRAFT' THEN
                        RAISE EXCEPTION 'Un documento legal publicado no se borra: se reemplaza por una versión nueva.' USING ERRCODE = 'P0001';
                    END IF;
                    RETURN OLD;
                END IF;
                IF OLD.status <> 'DRAFT' AND (NEW.title IS DISTINCT FROM OLD.title OR NEW.body_html IS DISTINCT FROM OLD.body_html
                        OR NEW.kind IS DISTINCT FROM OLD.kind OR NEW.version IS DISTINCT FROM OLD.version) THEN
                    RAISE EXCEPTION 'Un documento legal publicado no se modifica: crea una versión nueva.' USING ERRCODE = 'P0001';
                END IF;
                IF (OLD.status = 'REPLACED' AND NEW.status <> 'REPLACED') OR (OLD.status = 'PUBLISHED' AND NEW.status = 'DRAFT') THEN
                    RAISE EXCEPTION 'Una versión publicada o reemplazada no vuelve atrás.' USING ERRCODE = 'P0001';
                END IF;
                RETURN NEW;
            END $$;
            DROP TRIGGER IF EXISTS legal_documents_immutable ON legal_documents;
            CREATE TRIGGER legal_documents_immutable BEFORE UPDATE OR DELETE ON legal_documents FOR EACH ROW EXECUTE FUNCTION legal_documents_immutable();

            CREATE TABLE IF NOT EXISTS legal_acceptances (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                document_id uuid NOT NULL REFERENCES legal_documents (id) ON DELETE RESTRICT,
                kind varchar(12) NOT NULL,
                version integer NOT NULL,
                registered_tenant_id uuid,
                company_name varchar(255),
                ruc varchar(50),
                email varchar(255) NOT NULL,
                ip varchar(45),
                user_agent varchar(200),
                context varchar(20) NOT NULL DEFAULT 'SIGNUP',
                accepted_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT legal_acceptances_context_check CHECK (context IN ('SIGNUP'))
            );
            CREATE INDEX IF NOT EXISTS legal_acceptances_tenant ON legal_acceptances (registered_tenant_id);
            CREATE INDEX IF NOT EXISTS legal_acceptances_document ON legal_acceptances (document_id, accepted_at DESC);

            REVOKE ALL ON legal_documents, legal_acceptances FROM erp_app;
            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'erp_platform') THEN
                    GRANT SELECT, INSERT, UPDATE, DELETE ON legal_documents TO erp_platform;
                    -- Las aceptaciones solo se agregan: nadie las cambia ni las borra.
                    GRANT SELECT, INSERT ON legal_acceptances TO erp_platform;
                END IF;
            END $$;
            SQL);

        $now = now();
        $seed = [
            ['TERMS', 'Términos y condiciones del servicio', self::TERMS],
            ['PRIVACY', 'Política de privacidad', self::PRIVACY],
            ['COOKIES', 'Política de cookies', self::COOKIES],
            ['SLA', 'Nivel de servicio', self::SLA],
        ];
        foreach ($seed as [$kind, $title, $html]) {
            if (! DB::table('legal_documents')->where('kind', $kind)->exists()) {
                DB::table('legal_documents')->insert([
                    'kind' => $kind, 'version' => 1, 'title' => $title, 'body_html' => trim($html), 'status' => 'PUBLISHED',
                    'legal_reviewed' => false, 'published_by_name' => 'Sistema',
                    'change_summary' => 'Primera versión, ampliada del resumen que tenía la landing. Pendiente de revisión legal.',
                    'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE IF EXISTS legal_acceptances; DROP TABLE IF EXISTS legal_documents; DROP FUNCTION IF EXISTS legal_documents_immutable();');
    }

    private const TERMS = <<<'HTML'
        <p>GRUPO DE SOLUCIONES CREATIVAS S.A.C., RUC 20607431117, con domicilio en [DIRECCIÓN], Perú («IntelectaERP», «nosotros»).</p>
        <h2>1. El servicio</h2>
        <p>IntelectaERP es un software de gestión en línea para empresas de servicios (CRM, cotizaciones, contratos, proyectos, órdenes de trabajo, soporte, finanzas, compras, inventario, contabilidad, personal y portal de clientes), que se usa por internet mediante una suscripción. Estos términos se aplican a la empresa que crea la cuenta («el Cliente») y a las personas a quienes el Cliente da acceso («Usuarios»).</p>
        <h2>2. Cuenta y acceso</h2>
        <ul>
        <li>Quien crea la cuenta declara tener facultades para obligar a la empresa titular del RUC registrado.</li>
        <li>El Cliente es responsable de quiénes tienen acceso, de los roles y permisos que asigna y de que cada Usuario cuide su contraseña. Recomendamos el segundo factor de autenticación para los roles de administración y finanzas.</li>
        <li>Podemos suspender un acceso si detectamos uso indebido, intentos de vulnerar la seguridad o riesgo para otros clientes.</li>
        </ul>
        <h2>3. Prueba gratuita</h2>
        <p>Los planes que la ofrecen incluyen un periodo de prueba, cuya duración se indica al elegir el plan. Al terminar, la cuenta necesita un plan pagado para seguir registrando operaciones.</p>
        <h2>4. Planes, precios y pago</h2>
        <ul>
        <li>Los planes, sus límites y precios se muestran en la página y en «Módulos y plan». Los precios se expresan en dólares más IGV, salvo que se indique otra cosa.</li>
        <li>La suscripción es mensual o anual y se renueva automáticamente al final de cada periodo, salvo aviso de baja. Emitimos el comprobante electrónico de cada pago.</li>
        <li>Podemos cambiar los precios avisando con al menos [30] días de anticipación. El cambio se aplica desde el siguiente periodo.</li>
        </ul>
        <h2>5. Cancelación</h2>
        <p>El Cliente puede pedir la baja en cualquier momento. El plan sigue activo hasta el final del periodo pagado; no hay reembolsos por periodos parciales, salvo lo que disponga la ley. Tras la baja conservamos los datos [90] días para que el Cliente pueda exportarlos o reactivar la cuenta; luego se eliminan, salvo lo que debamos guardar por obligación legal.</p>
        <h2>6. Datos del Cliente</h2>
        <ul>
        <li>Los datos que el Cliente registra (clientes, cotizaciones, contratos, personal, comprobantes, etc.) son del Cliente. Los tratamos solo para prestar el servicio, según la <a href="/privacidad">Política de privacidad</a> y, para los datos personales de terceros, como encargado del tratamiento por cuenta del Cliente.</li>
        <li>Cada empresa ve solo su información. Hacemos copias de seguridad periódicas.</li>
        <li>El Cliente puede exportar sus datos en cualquier momento.</li>
        </ul>
        <h2>7. Comprobantes electrónicos y obligaciones tributarias</h2>
        <p>El Cliente es el emisor de sus comprobantes ante SUNAT y responsable de la veracidad de su información y de sus obligaciones tributarias, incluidos los registros que presente en el SIRE. IntelectaERP envía los comprobantes al proveedor de facturación electrónica que configure el Cliente y muestra su respuesta. Sin un proveedor configurado, los envíos son simulados y no tienen validez tributaria.</p>
        <h2>8. Disponibilidad y soporte</h2>
        <p>El nivel de servicio se describe en <a href="/nivel-de-servicio">Nivel de servicio</a>.</p>
        <h2>9. Uso aceptable</h2>
        <p>No está permitido usar el servicio para actividades ilícitas, cargar software malicioso, intentar acceder a datos de otras empresas, hacer pruebas de carga o de seguridad sin autorización escrita, ni revender el servicio sin acuerdo previo.</p>
        <h2>10. Propiedad intelectual</h2>
        <p>El software, su diseño y su documentación son de IntelectaERP. La suscripción da al Cliente un derecho de uso no exclusivo e intransferible mientras esté vigente.</p>
        <h2>11. Responsabilidad</h2>
        <p>El servicio se presta con diligencia razonable. En la medida permitida por la ley, nuestra responsabilidad total frente al Cliente se limita al monto pagado por el Cliente en los [12] meses anteriores al hecho. No respondemos por lucro cesante ni por daños causados por información incorrecta registrada por el Cliente, por fallas de terceros (proveedor de facturación electrónica, SUNAT, pasarelas de pago, proveedores de internet) o por accesos con credenciales del Cliente.</p>
        <h2>12. Cambios a estos términos</h2>
        <p>Podemos actualizar estos términos. Avisaremos con al menos [15] días de anticipación cuando el cambio sea relevante. Cada versión queda numerada y con su fecha de publicación.</p>
        <h2>13. Ley y jurisdicción</h2>
        <p>Estos términos se rigen por las leyes de la República del Perú. Las controversias se someterán a [los jueces y tribunales de Lima / arbitraje].</p>
        <h2>14. Contacto</h2>
        <p>ventas@intelectaerp.com · [TELÉFONO] · [DIRECCIÓN]. Libro de Reclamaciones virtual en la página principal.</p>
        HTML;

    private const PRIVACY = <<<'HTML'
        <p>Conforme a la Ley N.º 29733, Ley de Protección de Datos Personales, y su Reglamento.</p>
        <h2>1. Quién es responsable</h2>
        <p>GRUPO DE SOLUCIONES CREATIVAS S.A.C., RUC 20607431117, domicilio en [DIRECCIÓN] («IntelectaERP»). Contacto para datos personales: privacidad@intelectaerp.com.</p>
        <h2>2. Dos tipos de datos</h2>
        <ul>
        <li><strong>Datos de la cuenta</strong> (responsable: IntelectaERP): nombre, correo, cargo y empresa de quienes crean la cuenta o reciben acceso; datos de facturación de la suscripción; registros de acceso y seguridad.</li>
        <li><strong>Datos que registra el Cliente</strong> (responsable: la empresa Cliente; IntelectaERP actúa como <em>encargado del tratamiento</em>): datos de sus clientes, contactos, proveedores, personal y usuarios del portal. Los tratamos solo para prestar el servicio y según las instrucciones del Cliente.</li>
        </ul>
        <h2>3. Para qué usamos los datos de la cuenta</h2>
        <ul>
        <li>Crear y administrar la cuenta, autenticar a los Usuarios y proteger el acceso.</li>
        <li>Cobrar la suscripción y emitir los comprobantes del servicio.</li>
        <li>Dar soporte y enviar avisos del servicio (seguridad, cambios, vencimientos).</li>
        <li>Con consentimiento separado y revocable: enviar novedades comerciales de IntelectaERP.</li>
        </ul>
        <h2>4. Bancos de datos</h2>
        <p>Los bancos de datos personales de IntelectaERP se inscriben en el Registro Nacional de Protección de Datos Personales: [NOMBRE Y CÓDIGO DE INSCRIPCIÓN].</p>
        <h2>5. Con quién compartimos datos</h2>
        <p>Solo con proveedores necesarios para prestar el servicio, bajo contrato y con obligación de confidencialidad:</p>
        <ul>
        <li>Alojamiento y copias de seguridad: [PROVEEDOR, PAÍS].</li>
        <li>Envío de correos: [PROVEEDOR, PAÍS].</li>
        <li>Cobros en línea: la pasarela que use cada Cliente (por ejemplo Izipay, Mercado Pago o PayPal).</li>
        <li>Comprobantes electrónicos: el proveedor que configure el Cliente (por ejemplo Nubefact) y SUNAT.</li>
        </ul>
        <p>Si un proveedor está fuera del Perú, se trata de un flujo transfronterizo de datos que se realiza con las garantías que exige la ley. No vendemos datos personales.</p>
        <h2>6. Cuánto tiempo los guardamos</h2>
        <p>Mientras la cuenta esté vigente y hasta [90] días después de la baja, salvo la información que debamos conservar por obligaciones tributarias o legales.</p>
        <h2>7. Seguridad</h2>
        <p>Contraseñas cifradas, segundo factor de autenticación, conexión cifrada (HTTPS), separación de datos por empresa en la base de datos, permisos por rol, auditoría de las acciones y copias de seguridad.</p>
        <h2>8. Tus derechos</h2>
        <p>Puedes ejercer tus derechos de acceso, rectificación, cancelación y oposición (ARCO) escribiendo a privacidad@intelectaerp.com con tu nombre, copia de tu documento de identidad y el pedido. Responderemos en los plazos de ley. Si no estás conforme, puedes acudir a la Autoridad Nacional de Protección de Datos Personales.</p>
        <h2>9. Cookies</h2>
        <p>Ver la <a href="/cookies">Política de cookies</a>.</p>
        <h2>10. Cambios</h2>
        <p>Publicaremos aquí cualquier cambio, con su número de versión y su fecha, y avisaremos cuando sea relevante.</p>
        HTML;

    private const COOKIES = <<<'HTML'
        <p>Una cookie es un pequeño archivo que el navegador guarda para recordar datos entre una visita y otra.</p>
        <h2>1. Cookies necesarias</h2>
        <p>Mantienen la sesión iniciada, protegen los formularios y recuerdan la preferencia de idioma y de tema. Sin ellas el sistema no funciona, por eso no requieren consentimiento.</p>
        <h2>2. Cookies de analítica</h2>
        <p>Miden de forma anónima las visitas a la página pública. Solo se activan si las aceptas en el aviso de cookies.</p>
        <h2>3. Publicidad</h2>
        <p>No usamos cookies de publicidad.</p>
        <h2>4. Cómo cambiar tu elección</h2>
        <p>Puedes cambiar tu elección en cualquier momento desde el pie de la página, o borrar las cookies desde la configuración de tu navegador.</p>
        HTML;

    private const SLA = <<<'HTML'
        <h2>1. Disponibilidad</h2>
        <p>Buscamos que el servicio esté disponible el [99,5 %] del tiempo de cada mes, sin contar los mantenimientos programados.</p>
        <h2>2. Mantenimientos</h2>
        <p>Los mantenimientos programados se avisan con anticipación y, en lo posible, se hacen fuera del horario laboral.</p>
        <h2>3. Soporte</h2>
        <p>El soporte se atiende por los canales y en los tiempos de respuesta del plan contratado: [CORREO DE SOPORTE], [HORARIO].</p>
        <h2>4. Copias de seguridad</h2>
        <p>Hacemos copias de seguridad periódicas de la información de cada empresa, que se pueden restaurar a pedido del Cliente.</p>
        HTML;
};
