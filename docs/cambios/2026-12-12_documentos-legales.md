# Documentos legales editables desde la consola (como en GestionCarnica)

Fecha: 2026-12-12 · Sin commit ni despliegue todavía

## Por qué

La landing solo tenía resúmenes de un párrafo en el modal «Políticas y condiciones», y decía que el
texto completo estaba en «intelectaerp.com/legal», una página que no existía. Ningún documento del
proyecto (paquete maestro, kit, documentación técnica) traía los textos. Además, al registrarse, la
empresa no aceptaba nada y no quedaba registro de qué texto se le mostró.

## Qué hay ahora

**Cuatro documentos con versiones:** términos y condiciones, política de privacidad, política de cookies
y nivel de servicio. Son los mismos cuatro del modal de la landing.

- Cada cambio es una **versión nueva**: borrador → publicada → reemplazada. **Una versión publicada no se
  modifica ni se borra.** Lo impide la base de datos con un disparador, no solo la pantalla. Así se puede
  demostrar qué texto aceptó cada empresa.
- Hay una sola versión publicada y un solo borrador por documento.
- **Revisión legal:** mientras el abogado no la revise, la página muestra el aviso «Borrador pendiente de
  revisión legal». Se marca al publicar o después, con «Marcar revisada», y no se deshace.
- **Primeras versiones:** salen de los resúmenes de la landing, ampliados (14 secciones los términos, 10
  la privacidad). Quedan publicadas **sin revisión legal**. Los datos que faltan van entre [corchetes]:
  dirección, teléfono, plazos de aviso, proveedores de alojamiento y correo, inscripción del banco de
  datos personales y jurisdicción.

**Páginas públicas:** `/terminos`, `/privacidad`, `/cookies` y `/nivel-de-servicio`.

- Muestran la versión vigente con su número y fecha, más un menú para pasar de un documento a otro.
- Cada pestaña del modal legal de la landing tiene ahora el enlace «Leer el texto completo».
- Se quitó la frase que remitía a una página inexistente.

**Aceptación al registrarse:**

- El formulario de registro pide marcar «He leído y acepto los términos y condiciones y la política de
  privacidad» (con enlaces a las dos páginas). Sin esa casilla, el botón «Crear cuenta» no se activa y la
  API lo rechaza.
- Se guarda qué versión de cada documento se aceptó, con la empresa, el RUC, el correo, la fecha, la IP y
  el navegador.
- Si alguno de los dos documentos no tiene una versión publicada, el registro no se hace. No queda una
  empresa a medias: la aceptación y la creación de la empresa van en la misma transacción.

**Consola → Landing → Documentos legales:**

- **Listado:** una pestaña por documento, con indicadores (versión vigente, revisión legal, aceptaciones
  de la vigente y en total) y el historial de versiones. Se exporta.
- **Botones del listado:** «Nueva versión» (un borrador con el texto vigente) o «Seguir con el borrador»,
  «Marcar revisada», «Ver aceptaciones» y «Ver en la página».
- **Ventana de aceptaciones:** buscador por correo, empresa o RUC y filtro por versión. Se exporta la
  tabla completa.
- **Editor:** el mismo del blog, sin imágenes. Incluye el resumen obligatorio de «qué cambió», vista
  previa, guardado con control de versión (si otra persona guardó antes, avisa en vez de pisar), publicar
  con la casilla «El abogado ya revisó este texto», y borrar el borrador.
- **Versiones publicadas o reemplazadas:** se abren solo para leer.
- Todo queda en la auditoría de plataforma (`platform.legal.*`).
- Hay ayuda en el manual de la consola para las dos pantallas.

## Seguridad y datos

- Las tablas son de la plataforma (`legal_documents`, `legal_acceptances`). Las maneja solo el usuario
  de la consola, `erp_platform`, igual que el blog. La app de las empresas, `erp_app`, no puede leerlas
  ni escribirlas.
- Las aceptaciones solo se agregan: nadie tiene permiso para cambiarlas ni borrarlas.
- El texto se limpia al guardar con el mismo filtro del blog: sin scripts, estilos ni atributos.
- La empresa que aceptó se guarda en `registered_tenant_id`, sin llave foránea, y no en `tenant_id`. Es
  un dato del contrato de la plataforma, no algo que la empresa vea, y el control de Seguridad no lo
  confunde con una tabla de empresa sin RLS.

## Archivos

| Parte | Archivo |
| --- | --- |
| Migración | `apps/api/database/migrations/2026_12_12_000200_legal_documents.php` |
| Lógica | `apps/api/app/Modules/Subscription/Support/LegalDocuments.php` |
| Consola (API) | `apps/api/app/Modules/Subscription/Http/Controllers/SuperAdmin/LegalDocumentsController.php` |
| Rutas | `apps/api/routes/api.php`: `/public/legal/{página}`, `/public/legal-signup`, `/superadmin/legal/...` |
| Registro | `TenantRegisterController.php`, `StoreTenantRequest.php` (`accept_terms`), `TenantRegisterModal.tsx` |
| Páginas públicas | `apps/web/src/components/legal/LegalPage.tsx`, `apps/web/src/app/(marketing)/{terminos,privacidad,cookies,nivel-de-servicio}` |
| Consola (web) | `apps/web/src/components/superadmin/legal/*`, `apps/web/src/app/superadmin/legal/*`, menú en `superadmin/layout.tsx` |
| Pruebas | `apps/api/tests/Feature/LegalDocumentsTest.php` (7). Se agregó `accept_terms` a las pruebas de registro existentes. |
| CI | `schema_reference.sql` regenerado con las dos tablas y las cuatro primeras versiones. |

## También en esta tanda

El CI de la empresa (commit 08c7261) falló en el análisis de dependencias: `laravel/pint` 1.31.0 tiene
un aviso de seguridad, «escritura de archivos fuera del proyecto». Se actualizó a 1.32.3 en
`composer.lock`, y `composer audit` ya no encuentra nada. Las pruebas de ese CI no llegaron a correr
porque el paso anterior falló.

Con Pint ya corregido, las pruebas corrieron por primera vez en el CI de la empresa (commit beed3d4). Fallaron dos, las mismas que en Windows: `ClamAvScannerTest`, limpio e infectado. La causa estaba en la prueba, no en el escáner. El mensaje de error de una comprobación se armaba siempre, aunque la comprobación pasara, y armarlo leía la salida de errores del clamd de prueba. Esa lectura bloqueaba hasta que el proceso terminaba, a los 10 segundos sin conexiones, y la prueba encontraba el puerto ya cerrado. Ahora esa salida se lee solo si el clamd no avisa «listo». Resultado: 548 de 548 en una base armada como la del CI.

## Pendiente

- **Revisión de un abogado:** completar los [corchetes], publicar una versión nueva y marcarla revisada.
- **Revisión en pantalla de la consola:** no se pudo hacer porque no tengo una sesión de superadmin. La
  API está cubierta por las pruebas, y la web compila y pasa el lint.
- **Formulario de registro sin probar en la landing local:** las tarjetas de planes se quedan en
  «Cargando planes…», así que no se pudo abrir el formulario desde ahí.
- **Producción:** al desplegar, la migración crea las tablas y publica las cuatro primeras versiones.
