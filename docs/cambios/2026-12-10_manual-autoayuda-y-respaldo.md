# Manual y autoayuda, y Respaldo y mantenimiento (empresa y consola)

Fecha: 2026-12-10.

## 1. Qué se pidió

Llevar al sistema dos módulos que tiene `gestor.eggp.edu.pe/panel`, adaptados a un SaaS con muchas empresas:

1. **Manual y autoayuda:** centro de ayuda con buscador, perfiles, áreas destacadas, módulos con sus pantallas, preguntas frecuentes, manual en PDF y ayuda contextual en cada pantalla.
2. **Respaldo y mantenimiento:** copia de los datos, aviso de la última copia descargada, exportaciones rápidas, historial y limpieza de caché.

El sistema de referencia solo se miró. No se guardó, generó ni subió nada en él. El inventario completo de lo que muestra quedó en las notas de la sesión.

**Decisiones de la usuaria** (aceptó las recomendaciones 1 a 4):

1. La ayuda contextual se abre con un botón «?» en la barra superior.
2. En la empresa, «Restaurar» está a la vista pero deshabilitado: la restauración la hace soporte.
3. «Limpiar caché» solo en la consola. Limpiar la caché afecta a todas las empresas.
4. La copia completa está en todos los planes, con un permiso nuevo, `tenant.backup`, que solo tiene el Administrador.
5. **No autorizado:** programar en el VPS un respaldo diario del servidor. No se tocó el VPS.

### En qué se diferencia del sistema de referencia

- **La copia es de una sola empresa:** sus tablas en Excel y sus archivos, en un ZIP. Nunca la base completa, que trae a todas las empresas.
- **La empresa no restaura ni limpia la caché.** El respaldo del servidor (`backup.sh`) solo se ve en la consola, y desde la web no se descarga ni se restaura.
- **No se copió el asistente flotante (Alt+K)** del sistema de referencia.

## 2. Qué se cambió

### 2.1. Copia completa de los datos de una empresa (API)

- **Tabla `tenant_backups`** (migración `2026_12_10_000100_tenant_backups.php`):
  - Guarda una fila por copia, con su estado: en cola, preparando, lista, fallida o vencida.
  - Guarda también quién la pidió, el tamaño, las filas y los archivos, cuándo vence y las descargas.
  - Tiene RLS por empresa.
  - `erp_app` puede leer, crear y actualizar, pero no borrar.
  - Un disparador impide cambiar la empresa, el autor o la fecha de una copia, y reabrir una copia vencida o fallida.
- **Permiso `tenant.backup`** («Copia completa de los datos»):
  - Lo recibe el rol Administrador de cada empresa.
  - Está en los permisos base del plan, es decir, en todos los planes.
- **`App\Services\TenantBackup`** arma la copia así:
  - Recorre las tablas con RLS, con el `app.tenant_id` de la empresa: la base solo le da sus filas. Escribe un Excel por tabla, con el encabezado de color.
  - Si la tabla es muy grande (más de 200.000 celdas) o tiene textos de más de 32.000 caracteres, escribe un CSV en UTF-8 para no recortar nada.
  - Agrega:
    - la hoja de la empresa;
    - la de usuarios con sus roles, sin contraseñas;
    - el logo;
    - los archivos subidos (adjuntos), con el número de los que no se pudieron leer;
    - `indice.xlsx`;
    - `LEEME.txt`.
  - **No copia:** contraseñas, códigos de invitación del portal, secretos del Credential Vault ni enlaces de seguimiento de correos. Tampoco las tablas internas (claves de reintento, cola de eventos, el propio historial de copias).
  - Al terminar, avisa al que la pidió y escribe en la auditoría. Si falla, avisa con el motivo.
  - Cada copia queda disponible 48 horas por defecto (se ajusta en la consola) y después se borra del disco.
- **Rutas:**
  - `GET /v1/tenant/maintenance`, con el permiso `tenant.manage`: estadísticas, última descarga e historial.
  - `POST /v1/tenant/backups`, con el permiso `tenant.backup`:
    - pide la contraseña;
    - permite una copia por día por empresa, sin contar las fallidas;
    - no deja pedir otra si hay una en preparación;
    - avisa a los que tienen el permiso y escribe en la auditoría;
    - también funciona con la suscripción en solo lectura, para que la empresa pueda llevarse sus datos.
  - `GET /v1/tenant/backups/{id}/download`: la copia se sirve solo si está lista y vigente. Cuenta la descarga y la anota en la auditoría.
- **Generación:**
  - Empieza al terminar la respuesta, con `defer()`.
  - Además, la tarea `tenant-backups:maintain` corre cada minuto en el programador. Recoge las copias que quedaron en cola, cierra las interrumpidas (más de 1 hora preparándose) y borra las vencidas.
- **Respaldo del servidor (`infrastructure/deploy/backup.sh`):**
  - El tar de archivos subidos ya no incluye las copias de las empresas (`tenant-backups`).
  - Al final, el script escribe `storage/app/backup-status.json` con la lista de respaldos. La consola lo lee, sin abrir los respaldos.

### 2.2. Configuración → «Respaldo y mantenimiento» (empresa)

Es una pestaña nueva junto a General y Marca de la empresa. El aviso «copia lista» la abre directo, con `/settings?tab=backup`.

- **Cabecera:**
  - fecha de la última copia descargada (cuándo y quién);
  - registros, tablas y archivos de la empresa.
- **Botones:**
  - **«Copia completa a este equipo»:** pide la contraseña. Sin el permiso sale con candado. Se deshabilita mientras se prepara una copia o si ya se hizo la del día, con el motivo al pasar el cursor.
  - **«Descargar la última copia».**
  - **«Restaurar»:** deshabilitado, con «la hace el equipo de soporte».
- **Aviso:**
  - Sin copias: «Todavía no se ha descargado ninguna copia completa…».
  - Si pasaron 7 días (ajustable en la consola): «conviene descargar una nueva».
  - Sin el permiso: el motivo.
- **«Exportar datos rápidos»:**
  - Cuatro tarjetas, Cotizaciones, Cuentas por cobrar, Órdenes de trabajo y Proyectos, que bajan el reporte completo en Excel. Tienen el mismo formato y la misma auditoría que la pantalla Reportes (`quickExportReport` en `ReportsView.tsx`).
  - Cada tarjeta pide el permiso de su módulo y el de exportar reportes. Sin ellos, sale con candado.
  - Al lado, el enlace a «Módulo de reportes».
- **«Historial de copias»:**
  - Columnas: fecha, quién, estado, contenido, tamaño, vencimiento, descargas y «Descargar».
  - Con «Actualizar lista» y la exportación al pie.
  - Mientras se prepara una copia, la pantalla se actualiza sola cada 5 segundos.

### 2.3. Consola → Plataforma → «Respaldo y mantenimiento»

Es un menú nuevo (`/superadmin/maintenance`). Sus rutas en la API son `GET /v1/superadmin/maintenance`, `PUT …/settings` y `POST …/clear-cache`.

- **Indicadores:**
  - base de datos (tamaño y tablas);
  - disco libre;
  - último respaldo del servidor, con aviso si tiene más de un día o si no hay;
  - tareas programadas, con aviso si no corren hace más de 15 minutos.
- **Estado del servidor:** versiones de PostgreSQL, PHP y Laravel, versión publicada, tareas en cola y fallidas, y disco usado.
- **Respaldos del servidor:**
  - Lista de solo lectura, tomada del archivo que deja `backup.sh`.
  - «Restaurar» está deshabilitado: se hace por ssh, siguiendo el LEEME de los respaldos.
- **Copias de las empresas:**
  - Quién pidió cada copia, cuándo, estado, tamaño y descargas. Se exporta al pie.
  - La consola nunca recibe el contenido ni la ruta del archivo: lo lee con la función `platform_tenant_backups()`, que no devuelve la ruta.
- **Ajustes:**
  - cada cuántos días se recuerda descargar una copia (de 1 a 90);
  - cuántas horas dura cada copia (de 1 a 168).
  - Quedan en la auditoría de plataforma.
- **«Limpiar caché»:**
  - Pide confirmación.
  - Borra la caché de configuración, rutas, vistas y eventos, y vuelve a leer los ajustes de la plataforma.
  - No vacía la caché entera: no borra los códigos de verificación pendientes ni los contadores de intentos de ingreso.
  - Queda en la auditoría de plataforma.

### 2.4. Manual y autoayuda (empresa y consola)

- **Textos (`apps/web/src/lib/help/`):**
  - Se escribieron a partir de las pantallas reales de IntelectaERP. Del sistema de referencia solo se tomó la estructura.
  - Cada pantalla tiene cuatro bloques: qué haces, acciones y botones, pasos y dudas frecuentes.
  - El manual de la empresa tiene 13 módulos y 80 pantallas, más 14 preguntas generales. El de la consola tiene 4 módulos y 18 pantallas, más 10 preguntas.
  - Cada pantalla lleva el módulo del plan y el permiso del menú. Se comprobó que las 77 que están en el menú coinciden.
- **Página «Manual y autoayuda» (`/help`; en la consola, `/superadmin/help`):**
  - Se abre desde el pie del menú, junto a Mi perfil.
  - Buscador por acción, pantalla o concepto (sin importar las tildes).
  - Chips de perfil: «Lo que puedo usar» (lo que la cuenta abre, elegido al entrar), Todos y los 7 roles base.
  - Áreas destacadas.
  - La lista de módulos a la izquierda y, a la derecha, la ficha con las pantallas como pestañas, «Aplica a» y «Ir a este módulo». Ese botón sale con candado y su motivo si la pantalla está fuera del plan, apagada o sin permiso.
  - Preguntas frecuentes del sistema.
- **«Descargar manual PDF completo»:**
  - Se arma en el navegador con jsPDF: portada con el logo, el color y el nombre de la empresa; índice; un capítulo por módulo; y pie con número de página.
  - Trae solo los módulos del plan de la empresa. Los apagados van con una nota.
  - La consola lo baja con la marca del sistema.
- **Botón «?» en la barra superior:**
  - Abre el panel «Autoayuda contextual» con la ayuda de la pantalla abierta.
  - Elige el tema por la ruta, con la más larga que coincide. En las pestañas, como Configuración → Respaldo, la pantalla anuncia su tema.
  - Tiene la pestaña «Explorar todos los módulos», las otras pantallas del módulo, «Ver manual completo» (abre el tema en `/help#tema`) y «Descargar manual PDF».
  - En el teléfono el botón se oculta, para no tapar el título, y la ayuda queda en el menú.

## 3. Cómo se probó

- **API:**
  - `TenantBackupTest` tiene 4 pruebas:
    - La copia trae solo la empresa propia. Se revisó también dentro del texto de los Excel: sin datos de la otra empresa y sin `password_hash`.
    - Avisos, auditoría, descarga, límite diario, vencimiento y limpieza.
    - Permisos: con `tenant.manage` pero sin `tenant.backup`, el botón sale bloqueado y la API responde 403. Ventas recibe 403. Con una copia pendiente, la API responde 409.
    - El historial no se borra ni cambia de empresa. Una copia interrumpida se cierra y una en cola se retoma.
  - `PlatformMaintenanceTest` tiene 2 pruebas:
    - El estado del servidor y de los respaldos. La función de la consola no devuelve la ruta, y `erp_app` no puede ejecutarla.
    - La validación y auditoría de los ajustes, «Limpiar caché», y 403 para un administrador de empresa.
  - **La suite completa pasa:** 421 pruebas, 9023 comprobaciones.
  - `backup.sh` pasa `bash -n`, y en una corrida simulada con carpetas de prueba escribió un JSON válido.
- **Web:** `tsc` sin errores y `eslint` limpio en los archivos tocados.
- **Navegador, como Administrador de Tenant AB (`revision@`):**
  - Con una contraseña incorrecta: «La contraseña no es correcta.» Con la correcta: la copia quedó lista en 11 s (2,2 MB, 191 entradas en el ZIP).
  - Se capturó la descarga sin guardarla: `copia-tenant-a-2026-12-10_1200.zip`, que empieza con `PK`. La cabecera pasó a «Última copia descargada: hoy, por Revisión».
  - Después, el botón quedó con «Tu empresa ya generó su copia de hoy…».
  - La tarjeta Cotizaciones bajó `reporte-ventas_2026-12-10.xlsx`.
  - El «?» abrió la ayuda de «Respaldo y mantenimiento». «Ver manual completo» llevó a `/help#respaldo-y-mantenimiento` con ese tema abierto.
  - Filtros: Todos 13/80, Técnico 9/26. La búsqueda «anular comprobante» deja 3 módulos, y una búsqueda sin resultados muestra su aviso.
  - El PDF del manual tiene 60 páginas. Se revisaron la portada y una página de CRM.
  - Pantallas revisadas a 1366 × 768 y a 375 px, sin desborde horizontal, y en modo oscuro.
- **Navegador, en la consola (`sa-revision@`):**
  - La pantalla de mantenimiento muestra datos reales, incluida la copia de Tenant AB.
  - Se guardaron los ajustes y se volvieron a dejar en 7 días y 48 horas.
  - «Limpiar caché» respondió en menos de 1 s.
  - El «?» en «Aprovisionar tenant» abre su propia ayuda, no la de la ficha de la empresa.
  - La pantalla se revisó en modo claro y oscuro.
  - **Error encontrado y arreglado:** sin el archivo de estado del servidor, la pantalla se caía. Ahora muestra el aviso «No hay respaldos del servidor registrados».
  - Para leer el código de ingreso, `MAIL_MAILER` pasó a `log` unos minutos. Se dejó otra vez en `smtp`, y el `.env` es idéntico al respaldo tomado antes del cambio.
  - Las dos sesiones se cerraron.

## 4. Al desplegar

- **Migración** `2026_12_10_000100_tenant_backups.php`, como `erp_user` con `DB_MIGRATE_PASSWORD`. Es aditiva: crea una tabla, una función y el permiso, y se lo da a los roles Administrador.
- **Comprobar antes del despliegue que el PHP 8.4 del VPS tiene la extensión `zip`** (`php8.4 -m | grep zip`). Sin ella la copia falla con su aviso. No se revisó, porque no se entró al VPS.
- **El programador de tareas** (`schedule:run` cada minuto) debe estar activo. La consola muestra si no corre. Con php-fpm la copia se genera después de responder; en local, `php artisan serve` atiende una petición a la vez y la respuesta espera a la copia.
- **`schema_reference.sql`:** regenerado después (ver 7).

## 5. Pendientes y decisiones

- **El respaldo del servidor solo corre antes de cada despliegue** (`backup.sh` lo llama `deploy.sh`). No hay respaldo diario. Programarlo en el VPS no está autorizado: queda para cuando ella lo consulte con su equipo. Mientras tanto, la consola avisa cuando el último tiene más de un día.
- La restauración de una empresa la hace soporte, a mano, desde el respaldo del servidor. No hay un botón: restaurar toca a todas las empresas a la vez.
- El manual es texto fijo en la web. Si cambia una pantalla, hay que actualizar su tema en `lib/help/content/`.

## 6. Despliegue (2026-12-10)

- **Desplegado `53fc352` en producción**, con permiso de la usuaria. El log está en `/root/backups/deploy_20261210_manual_respaldo.log` y el respaldo previo en `/root/backups/erp/20261210_183241_antes_deploy_63e8006`.
- **Antes del despliegue:**
  - PHP 8.4 tiene `zip` en la línea de órdenes y en php-fpm (`20-zip.ini`).
  - El programador de tareas (`/etc/cron.d/servicios-erp`) corre cada minuto.
  - El sitio respondía: web 200 y API 401.
- **Migración `2026_12_10_000100_tenant_backups`:** corrida en el lote 21.
- **Después del despliegue:**
  - `tenant-backups:maintain` aparece en `schedule:list`.
  - `/help`, `/settings`, `/superadmin/maintenance` y `/superadmin/help` responden; sin sesión llevan al login.
  - Las rutas nuevas de la API piden sesión (401).
  - Los procesos pm2 de los otros proyectos, sin reinicios nuevos.
- **Archivo de estado para la consola (respaldo extra):** el despliegue respalda antes de bajar el código nuevo, así que ese respaldo lo hizo el `backup.sh` anterior, que no deja el archivo de estado. Por eso se corrió una vez el nuevo con `BACKUP_KEEP=20`, para no borrar ningún respaldo viejo: `/root/backups/erp/20261210_183547_estado_consola` (4,3 MB). En el archivo de estado se dejó `keep` en 14, el valor normal. Desde el próximo despliegue el archivo se actualiza solo.

## 7. CI de la repo de la empresa: las pruebas de la API fallaban desde el 01/12

- **Causa:** el CI no corre las migraciones. Arma la base solo con `apps/api/database/schema_reference.sql`, que es la estructura más los catálogos (migraciones, módulos, permisos y planes). Ese archivo no se regeneraba desde el 24/11. Así, faltaban las tablas de las migraciones del 26/11 al 10/12: lotes de pago, avisos del portal, blog y boletín, Libro de Reclamaciones, demos, casos y copias. Sus pruebas fallaban. La web y las pruebas de punta a punta (E2E) sí pasaban.
- **Arreglo:** se regeneró `schema_reference.sql` desde la base local, con el mismo formato de antes:
  - `pg_dump --schema-only` con dueños, seguido de `pg_dump --data-only` de `migrations`, `module_catalog`, `permissions` y `saas_plans`.
  - Se quitaron las líneas `\restrict` que agrega el `pg_dump` nuevo.
  - Comparado con el anterior, solo suma objetos: nada desaparece.
- **Cómo se probó:**
  - Se armó una base temporal igual que el CI: el archivo nuevo, cargado sin disparadores, más `.github/ci-fixture.sql`. Ahí pasan las 421 pruebas.
  - Con el archivo anterior fallan las pruebas de Blog, Libro de Reclamaciones, Demos y Lotes de pago.
- **Para que no vuelva a pasar:** regenerar `schema_reference.sql` en el mismo commit de cada migración nueva.
- **La causa que detenía el CI era otra:** con la referencia ya al día, el CI siguió fallando. Los pasos del trabajo (visibles sin permisos de administrador) mostraron que fallaba el paso «Análisis de dependencias» (`composer audit`), antes de llegar a las pruebas.
  - Entre el 20/11 y el 07/12 se publicaron 53 avisos de seguridad sobre 9 dependencias de la API. Uno es crítico (`predis`) y varios de `laravel/framework` son altos. Producción tenía las mismas versiones.
  - Se actualizaron dentro de sus versiones actuales, sin cambio mayor. Solo cambió `composer.lock`:
    - Laravel 12.72 → 12.77;
    - predis 3.6 → 3.8;
    - guzzle 7.15 → 7.18;
    - carbon 3.13 → 3.15;
    - Symfony 7.4.26;
    - `spomky-labs/pki-framework` y `web-token/jwt-library`, que usan los avisos al celular.
  - Ahora `composer audit` no encuentra avisos, y pasan las 421 pruebas.

## 8. Despliegue de la actualización de dependencias (2026-12-10)

- **Desplegado `4f216d8`**, con permiso de la usuaria. Respaldo previo en `/root/backups/erp/20261210_192714_antes_deploy_0bb19c3` y log en `/root/backups/deploy_20261210_dependencias.log`.
- **Comprobado en el servidor:**
  - `artisan --version` muestra Laravel 12.77.0.
  - `composer audit` no encuentra avisos.
  - Web 200 y API 401.
  - Las 14 tareas programadas siguen en la lista.
  - Sin errores nuevos en el log.
  - Los procesos pm2 de los otros proyectos, sin reinicios.

## 9. El manual según el rol (pedido de la usuaria)

- **Antes:** cualquier persona de la empresa podía cambiar el filtro de perfil y leer los temas de los otros roles, con el botón «Ir al módulo» bloqueado.
- **Ahora:**
  - **Quien no tiene `users.manage`** (técnico, ventas, finanzas…) recibe un manual recortado a las pantallas que puede abrir, según sus permisos y el plan:
    - no tiene filtros de perfil;
    - los resúmenes de cada módulo se rehacen con sus pantallas;
    - las tarjetas destacadas y el panel contextual («Explorar todos los módulos») también se recortan;
    - el PDF también; un tema ajeno pedido por la dirección (`/help#roles-y-permisos`) no se abre.
  - **El administrador** (con `users.manage`) conserva el manual entero con los filtros por perfil, y sigue viendo lo que no está en su plan.
  - **La consola** no cambia.
- **Dónde:** `manualFor()` y `seesWholeManual()` en `lib/help/index.ts`, aplicados en `HelpCenter`, `HelpDrawer` y `downloadManual`. Mientras cargan los permisos, la lista está vacía, así que nadie ve el manual entero por adelantado.
- **Probado:**
  - Con los permisos reales de `tenant-a`:
    - el Administrador ve 80 de 80 temas;
    - Técnico, 24;
    - Ventas, 20.
  - En el navegador, como `tecnico@erp-saas.test`:
    - 9 módulos y 24 pantallas, sin filtros de perfil;
    - el panel contextual muestra solo las suyas;
    - el PDF baja de 60 a 21 páginas;
    - `#roles-y-permisos` abre el primer tema propio.
  - Sesión cerrada al terminar.

## 10. Corrección del 10/12 (noche): la lista de módulos chocaba con las preguntas frecuentes

Con muchos módulos (administrador) y un tema corto, la lista de la izquierda quedaba pegada a «Preguntas frecuentes del sistema», porque solo la tarjeta del tema dejaba margen abajo. La columna de la lista lleva ahora su propio margen en pantallas anchas (`lg:mb-[18px]`): siempre quedan 18 px. Comprobado en el navegador acortando el tema: 0 px antes, 18 px después.

## 11. Pedir una restauración y huellas de las copias (idea tomada de gestioncarnica)

**Qué se pidió.** La usuaria preguntó si tiene sentido que cada empresa tenga respaldos y exportaciones solo de sus datos, y comparamos con la pantalla de gestioncarnica (leyendo su código, sin entrar al sistema). Conclusión: sí, la idea es la misma. De lo que gestioncarnica tiene y el ERP no, eligió traer **«Pedir una restauración»** y el **manifiesto con huellas**. La aprobación por una segunda persona y el código de la app quedaron fuera.

**Pedir una restauración (empresa):**
- Reemplaza el botón «Restaurar» deshabilitado de Configuración → Respaldo y mantenimiento. Pide:
  - a qué fecha y hora volver (hasta 30 días atrás, nunca futura);
  - qué recuperar (3 a 300 caracteres);
  - qué pasó (10 a 1000 caracteres);
  - la contraseña.
- Lo pide quien tiene `tenant.backup`. Hay un pedido abierto a la vez por empresa (409) y se admiten 5 envíos por hora.
- Funciona con la suscripción en solo lectura.
- Avisos:
  - a los demás administradores, en la campana;
  - a cada superadministrador activo, por correo (`RestoreRequestMail`, plantilla `mail.details`).
- Queda en auditoría: `restore.requested`, y `restore.denied` si la contraseña es incorrecta.
- La pantalla muestra la tabla «Pedidos de restauración» (estado y respuesta de soporte), con exportación al pie.

**Atender (consola, Respaldo y mantenimiento):**
- Tabla «Pedidos de restauración», con los abiertos primero, un aviso si hay pedidos sin cerrar y exportación al pie.
- «Atender» pasa el pedido a En curso, Restaurado o Rechazado. La respuesta es obligatoria al cerrarlo, le llega por correo a quien lo pidió y queda en la auditoría de plataforma (`platform.restore_request_updated`).
- La restauración misma se hace por el acceso al servidor; la consola solo lleva el estado.

**Base (migración `2026_12_11_000200_restore_requests_and_backup_hash`):**
- `tenant_restore_requests`, con RLS por empresa.
- `erp_app` puede SELECT e INSERT; no puede cambiar ni borrar.
- `erp_platform` tiene su propia política y solo puede actualizar `status`, `platform_note`, `handled_by`, `handled_at` y `updated_at`.
- Un disparador impide cambiar lo que escribió la empresa y reabrir un pedido cerrado.
- `platform_restore_requests()` (SECURITY DEFINER) da la lista con el nombre de la empresa.

**Huellas:**
- Cada copia guarda la huella SHA-256 del ZIP (`tenant_backups.sha256`). Se ve en el historial, se copia al pulsarla y sale en la exportación.
- Dentro del ZIP, `manifiesto.json` trae cada archivo con su tamaño y su huella.
- El `LEEME.txt` explica cómo comprobarla en Windows y en Mac o Linux.

**Manual:** se actualizaron los temas «Respaldo y mantenimiento» de la empresa y de la consola.

**Cómo se probó:**
- `TenantBackupTest`:
  - el manifiesto coincide con cada archivo del ZIP y la huella del ZIP coincide con el archivo;
  - pedido nuevo: quién puede pedirlo, validaciones, contraseña, uno abierto a la vez, aviso, correo a soporte y auditoría;
  - la empresa no lo cambia ni lo borra y otra empresa no lo ve;
  - permisos por columna de la consola.
- `PlatformMaintenanceTest`: validaciones, pedido inexistente y que solo entra la consola.
- **Pasada real en la base local** con una fila confirmada, borrada al terminar: la consola la ve, cambia el estado y la respuesta, y se le rechaza cambiar lo pedido, reabrir y borrar.
- **Navegador, en local, con la cuenta E2E:**
  - lista de pedidos;
  - botón bloqueado con un pedido abierto;
  - formulario con la fecha propuesta y su rango, y los errores bajo cada campo.
- **No se envió un pedido completo desde el navegador**, para no mandar correos reales a los superadmins (el correo local sale por SMTP).

**Restaurar una sola empresa (resuelto después, el mismo día):**
- Script `infrastructure/deploy/restaurar_empresa.sh`, con dos modos:
  - **Sin `--aplicar`:** solo revisa. Monta el respaldo en una base aparte y muestra las tablas con diferencias.
  - **Con `--aplicar`:** hace un respaldo previo y, en una transacción, borra y carga las filas de esa empresa. Antes de confirmar comprueba las claves foráneas, y si alguna quedaría rota no cambia nada. Al final repone los adjuntos que falten.
- Procedimiento para soporte: `docs/restaurar-una-empresa.md`. La consola lo nombra en «Pedidos de restauración».
- Probado en local sobre una copia de la base:
  - la empresa volvió al respaldo;
  - las demás quedaron idénticas;
  - se repuso el adjunto;
  - con una relación rota se detuvo sin cambiar nada.
