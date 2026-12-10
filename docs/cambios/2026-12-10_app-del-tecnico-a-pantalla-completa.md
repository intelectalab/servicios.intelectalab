# App del técnico a pantalla completa: al técnico se le abre su app de campo, sin el ERP alrededor

Fecha: 2026-12-10.

## 1. Qué se pidió

Al instalar la app en el teléfono (la PWA, que abre en `/campo`), el técnico veía la página «App del técnico» del ERP completo:

- el menú lateral y la barra superior;
- el selector «Ver como»;
- el teléfono dibujado dentro de la página;
- las tarjetas «Cómo funciona el modo sin conexión», «Últimas sincronizaciones» y «Ruta sugerida».

Esa es la vista de prueba y supervisión del administrador, y se queda igual para él. Al técnico, en cambio, la app tiene que abrirle directamente su app de campo a pantalla completa, como una app nativa: barra propia, tema y botón de salir. El modo sin conexión (cola de cambios y sincronizar en orden) no podía cambiar.

## 2. Decisiones (consultadas)

- **El técnico ve otros módulos, no solo la app de campo.** En el rol Técnico de prueba son Órdenes de trabajo, Proyectos y tareas, Horas y costos, Entregables, Agenda y Vacaciones y ausencias, y cada empresa puede darle más. Por eso su app no lo encierra: el botón **«Ir al sistema»** de la barra abre el ERP con el menú de siempre (solo con las pantallas que su rol puede abrir), y «App del técnico» en ese menú lo devuelve a su app.
- **Quién es «técnico» lo decide el rol, no el modo de la ventana.** Es la misma regla que ya lo mandaba a `/campo` al iniciar sesión: tiene Órdenes de trabajo y `work_orders.manage`, pero no `work_orders.approve`. Así, también en el navegador del teléfono ve su app, y no depende de que el teléfono informe bien si la app está instalada.
- **Si un administrador o supervisor (puede aprobar órdenes) abre la app instalada, entra a su Panel de control.** «App del técnico», con «Ver como» y las tres tarjetas, sigue en Operaciones, sin cambios.

## 3. Qué se cambió

### 3.1. La app de campo a pantalla completa (`FieldAppFrame.tsx`, `FieldApp.tsx`)

- **Marco nuevo, `components/dashboard/operations/FieldAppFrame.tsx`:**
  - Barra propia con el color de la empresa (la marca personalizada la cambia sola, como al resto del sistema). Arriba, el logo de la empresa (o el de IntelectaERP) y tres botones: **Cambiar tema**, **Ir al sistema** y **Salir**.
  - Debajo, el nombre del técnico, «N visita(s) pendientes» con la hora, el estado «En línea / Sin conexión» y el botón **«Trabajar sin conexión» / «Volver a conectar»**.
  - Respeta las zonas seguras del teléfono (muesca y barra inferior). En pantallas anchas el contenido queda centrado, a 560 px como máximo.
  - **Salir con cambios sin enviar pide confirmación:** «Tienes N cambio(s) sin sincronizar. Se quedan guardados en este teléfono…». Sin conexión también avisa que no podrá volver a entrar hasta tener señal. Los cambios no se borran: siguen en el teléfono, guardados por usuario, y se envían cuando vuelve a entrar.
- **`FieldApp.tsx`:** el aviso de cambios guardados con «Sincronizar», el mapa y las visitas (checklist, fotos, repuesto, horas, bloquear, completar) son las mismas piezas en las dos vistas. Cambia solo lo de alrededor:
  - **Técnico:** el marco nuevo. Sin «Ver como», sin marco de teléfono y sin tarjetas laterales. Debajo de las visitas, «Últimas sincronizaciones» (cuando hay alguna) y «Cómo funciona el modo sin conexión», que viene plegado.
  - **Supervisor:** la misma página de antes.
- **Sin señal el nombre no se pierde:** se toma de la ruta guardada en el teléfono.

### 3.2. El armazón decide (`AppShell.tsx`, `lib/field-mode.ts`)

- **`lib/field-mode.ts`** (nuevo) reúne la regla `isTechnician` (antes estaba dentro de `AppShell.tsx`), el contexto que la app de campo lee y la pista que guarda el teléfono.
- **En `/campo`, si quien entra es técnico,** `AppShell` no dibuja el menú ni la barra del ERP: entrega la app a pantalla completa con su permiso, su marca y cómo salir. Si la suscripción está en solo lectura, arriba sale el aviso correspondiente.
- **Sin parpadeo y sin cargar dos veces:** mientras llega la sesión se usa lo último que se supo en ese teléfono (`erp-field-fullscreen` en el almacenamiento local). Así, la app no muestra el ERP un instante ni monta la pantalla dos veces. La primera vez en un teléfono se espera la respuesta.
- **Sin señal** (la sesión no responde), se usa esa misma pista. El técnico abre su app a pantalla completa con la ruta y la cola guardadas, igual que antes.
- **Al salir se borra la pista,** para que la siguiente cuenta que entre en el teléfono no herede la vista de la anterior.
- **Administrador o supervisor que abre la app instalada:** cuando la página se abre desde el ícono (`display-mode: standalone`, no al recargar ni al volver atrás) en `/campo`, va a `/dashboard`. Si después entra a «App del técnico» desde el menú, se queda en la supervisión.

### 3.3. Manifest y service worker

- **`app/manifest.ts`:** se mantiene `start_url: "/campo"`, `scope: "/"` y `display: "standalone"`. Se añade `id: "/campo"`, para que la app ya instalada en los teléfonos siga reconociéndose como la misma si algún día cambia `start_url`. Se actualizó el comentario.
- **`public/sw.js`:** sin cambios. Sigue guardando la pantalla `/campo` (primero la red y, sin señal, la guardada) y los archivos de la web.
- **`proxy.ts`:** sin cambios. `/campo` ya estaba entre las rutas de la empresa.

## 4. Cómo se probó

En `app.localhost:3000`, con el navegador de pruebas.

**Técnico (`tecnico@erp-saas.test`, 375 × 812, tres visitas pendientes)**

- **Inicio de sesión:** va a `/campo` a pantalla completa. No hay menú lateral, barra del ERP, «Ver como» ni desborde horizontal. Tema oscuro y claro funcionan (el botón cambia `data-theme` y lo guarda).
- **El mapa queda bajo la barra:** al desplazar la página, sus controles no la tapan.
- **Modo sin conexión:**
  - con «Trabajar sin conexión», desmarcar y volver a marcar un ítem del checklist deja «2 cambio(s) guardados en el teléfono»;
  - «Salir» pide confirmación con los 2 cambios y el aviso de sin conexión; «Cancelar» lo deja en la app;
  - con la API caída (llamadas a `/api/` rechazadas) y la app vuelta a montar, abre a pantalla completa con la ruta y la cola guardadas, sin «No se pudo cargar tu sesión»;
  - «Volver a conectar» y «Sincronizar» envían los 2 cambios en orden: «OK Checklist actualizado» dos veces, y el ítem queda marcado, como estaba.
- **«Ir al sistema»:** abre `/dashboard` con el menú del rol (Órdenes de trabajo, Proyectos, Horas y costos, Agenda, Vacaciones y ausencias, Tickets…). Desde ahí, «App del técnico» vuelve a la app a pantalla completa.
- **«Salir»** sin cambios pendientes cierra la sesión directamente.

**Supervisor (`operaciones@erp-saas.test`, aprueba órdenes, 375 px)**

- En `/campo` ve la supervisión de siempre: menú, «Ver como» y las tres tarjetas.
- Simulando la app instalada (`display-mode: standalone`) y abriendo `/campo` desde cero, va a `/dashboard`. Desde el menú, «App del técnico» abre la supervisión y se queda ahí.

**Administrador (`admin@erp-saas.test`, escritorio)**

- En `/campo` ve la supervisión igual que antes: menú, barra, «Ver como», el teléfono dibujado y las tres tarjetas.

**Revisión del código:** `tsc --noEmit` sin errores. `eslint` sin errores; quedan tres avisos de importaciones sin usar que ya estaban en `FieldApp.tsx`.

**Pendiente:** no se corrió la prueba con el service worker real (`e2e/campo-offline.spec.ts`). Solo se puede correr contra la compilación de producción, y compilar aquí pisaba la carpeta `.next` del servidor de desarrollo, que estaba en uso. La prueba entra como administrador y sigue esperando la supervisión, que no cambió. El indicador de Next en desarrollo («N») tapa el botón «Salir» en el teléfono; en producción no aparece.

## 5. Despliegue

- **2026-12-10:** desplegado `1d1f2dd` en el VPS, sin migraciones. Respaldo previo en `/root/backups/erp/20261210_203623_antes_deploy_d91253c` y registro en `/root/backups/deploy_20261210_app_tecnico.log`.
- **Comprobado en producción:** `/login` 200; `/api/v1/me` 401 (pide sesión); `/manifest.webmanifest` sirve `id` y `start_url` `/campo` con `display: standalone`; `/sw.js` 200.
- **Los demás sitios del VPS no se tocaron:** solo se reinició `servicios-web`; los otros procesos de pm2 siguen sin reinicios nuevos.
- Los teléfonos que ya tienen la app instalada toman la versión nueva al abrirla con señal: el service worker pide primero la red.
