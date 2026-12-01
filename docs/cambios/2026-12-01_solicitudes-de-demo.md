# Solicitudes de demo reales

Fecha: 2026-12-01.

## 1. Qué se pidió

En la revisión de la landing quedaban formularios que solo aparentaban funcionar. Al revisarlos:

- **«Solicitar demo»** (6 botones de la landing) mostraba «Solicitud registrada», pero no guardaba nada.
- **«Contratar plan» y «Agendar cita»**, del prototipo, ya no los abría ningún botón:
  - el plan se contrata con el registro real de la sección de precios;
  - la cita solo se abría desde el modal del plan, y sus horarios «ocupados» eran inventados.

La usuaria eligió:
- que las solicitudes de demo lleguen a una bandeja en la consola, con aviso por correo;
- llevar lo útil de la cita (modalidad, fecha y franja preferidas) al formulario de demo, y quitar los dos modales sin uso.

## 2. Qué se cambió

### 2.1. Base (migración `2026_12_01_000400`)

- **Tabla `demo_requests`**, de la plataforma: la usa el usuario de la consola, y `erp_app` no tiene acceso.
- **Lo que escribe el interesado:**
  - nombre y cargo, RUC y razón social, correo y teléfono;
  - colaboradores e interés;
  - la modalidad (videollamada, llamada o presencial);
  - la fecha y la franja preferidas;
  - sus comentarios.
- **El seguimiento de la plataforma:**
  - el estado: Nueva, Contactada, Demo agendada, Demo realizada o Descartada;
  - la fecha y hora acordadas, el enlace de la reunión y las notas internas;
  - cuándo salieron el aviso y la confirmación.
- **Lo que garantiza la base:**
  - lo que escribió el interesado no se cambia desde la consola;
  - las solicitudes no se borran: se descartan;
  - «Demo agendada» exige fecha y hora.

### 2.2. API

| Ruta | Para qué |
|---|---|
| `POST /v1/public/demo-requests` | Enviar la solicitud: exige aceptar la política de privacidad y tiene campo trampa contra robots. La fecha va de mañana a 3 meses. Como máximo 5 envíos cada 10 minutos por dirección; dos envíos seguidos de la misma persona dejan una sola solicitud |
| `GET /v1/superadmin/demo-requests` | Bandeja |
| `PUT /v1/superadmin/demo-requests/{id}` | Seguimiento: estado, fecha y hora (en hora de Lima), enlace, notas y, si se agenda, envío de la confirmación. Queda en la auditoría de la plataforma. Si otro superadmin guardó antes, responde 409 para no pisar sus cambios |

- **Correos:**
  - al enviar, sale un acuse al interesado y un aviso a los superadmins;
  - al agendar, la confirmación con la fecha, la modalidad y el enlace.
- **Si el correo falla** (como hoy en producción), la solicitud igual se guarda, y la consola avisa que el aviso no salió.

### 2.3. Landing

- **El formulario de demo** queda en dos partes: «Sus datos» y «La reunión».
  - «La reunión» trae la modalidad, la fecha preferida (desde mañana) y la franja (mañana, tarde o cualquier hora), sin prometer horarios libres: el consultor confirma.
  - Se agregaron los comentarios, la aceptación obligatoria y el mensaje de error si algo falla.
- **Textos nuevos** en el inglés de la landing.
- **Se quitaron** los modales «Contratar plan» y «Agendar cita», con su código y sus estilos.

### 2.4. Consola → Solicitudes de demo (nuevo en el menú)

- **Indicadores:** nuevas, contactadas, demos agendadas y demos realizadas.
- **Pestañas:** En curso, Realizadas, Descartadas y Todas, con búsqueda y exportación.
- **Ficha de la solicitud:**
  - los datos del interesado;
  - el aviso si no salió el correo;
  - los botones de WhatsApp (si el teléfono es peruano) y correo;
  - el seguimiento, con la casilla para enviar la confirmación al agendar.

### 2.5. Arreglo encontrado de paso

**Exportar no funcionaba** en el Libro de Reclamaciones, el Blog ni los suscriptores del boletín: mostraba «No se pudo exportar». La consola registra cada exportación en la auditoría, y esas tablas no estaban en la lista permitida. Se agregaron, junto con la bandeja nueva.

## 3. Cómo se probó

- **`DemoRequestTest`** (2 pruebas):
  - la aceptación obligatoria, el campo trampa, una fecha pasada y una modalidad inválida;
  - el límite de envíos y el doble envío;
  - el acuse y el aviso;
  - la bandeja, que exige sesión;
  - agendar, que exige fecha y guarda las 10:00 de Lima como 15:00 UTC;
  - la confirmación por correo, el 409 con una versión vieja y la auditoría;
  - la exportación de las 4 bandejas;
  - que la base no deja cambiar lo escrito ni borrar, y que `erp_app` no la lee;
  - con el correo caído, la solicitud igual se guarda.
- **La suite completa:** 408 pruebas en verde.
- **Navegador, landing** (con el correo local pasado a `log` solo durante la prueba; el `.env` volvió a quedar idéntico):
  - los modales viejos ya no están;
  - sin aceptar la política no se envía;
  - la solicitud se guardó con todos los campos, y salieron el acuse y los avisos;
  - al reabrir, el formulario vuelve limpio;
  - el inglés y el celular (390 px, sin desborde) se ven bien.
- **Navegador, consola**, con la API simulada (no hay sesión de superadmin local):
  - el menú, los indicadores y las pestañas;
  - la ficha con el aviso y el enlace de WhatsApp;
  - agendar con fecha, enlace y notas, con la confirmación marcada;
  - lo que se envía a la API.
- **Lo que no se probó:** la consola contra la API real en el navegador; la API real la cubre su prueba.

## 4. Despliegue (2026-12-01)

- **Lo que se subió:** GitHub y el servidor quedan en `f5aa0ac`. `deploy.sh` respaldó antes de actualizar (`/root/backups/erp/20261201_095248_antes_deploy_5678ea5`; registro en `/root/backups/deploy_20261201_demos.log`), corrió la migración `2026_12_01_000400` y recompiló la web.
- **Lo que se comprobó después:**
  - la landing tiene el formulario nuevo y ya no los modales de plan y cita;
  - un envío vacío responde con los mensajes en castellano y no guarda nada;
  - la bandeja de la API responde 401 sin sesión, y la pantalla de la consola pide sesión;
  - sin errores en el log de la API;
  - de los procesos pm2, solo se reinició el del ERP.

## 5. Pendiente

- **En la base local quedó la solicitud de prueba de «Rosa Prueba»** (no se borra por diseño; se puede descartar desde la consola).
