# Restaurar los datos de una sola empresa

Procedimiento de soporte para atender un **pedido de restauración**: la empresa lo envía desde Configuración → Respaldo y mantenimiento y llega a la consola, en Respaldo y mantenimiento → Pedidos de restauración.

Lo hace el script `infrastructure/deploy/restaurar_empresa.sh`. Vuelve los datos de **una** empresa a un respaldo del servidor (`backup.sh`) **sin tocar a las demás**.

## Antes de empezar

- Hace falta acceso al servidor como root (`ssh cubo`) y trabajar en `/var/www/servicios.intelectalab.com`.
- Lo registrado por la empresa **después** de la fecha elegida se pierde. Antes de restaurar, confírmalo con quien hizo el pedido. Si quiere conservar algo, que descargue antes su copia completa desde Respaldo y mantenimiento.
- Mejor hacerlo en un momento de poco uso. La carga dura segundos, pero si alguien de esa empresa registra algo mientras tanto, se pierde.

## Pasos

1. **Marca el pedido como «En curso»** en la consola (Atender → En curso). A quien lo pidió le llega un correo.

2. **Elige el respaldo.** Lista los respaldos con su fecha:

   ```bash
   ls /root/backups/erp/
   ```

   Usa el más cercano **anterior** a la fecha y hora del pedido. El nombre empieza por la fecha: `20261210_211747_…` es el 10/12/2026 a las 21:17:47, hora del servidor. Los respaldos se hacen antes de cada despliegue y cuando se corre `backup.sh` a mano; no hay uno diario.

3. **Revisa sin cambiar nada.** El código de la empresa sale en la consola, en el pedido o en Empresas (por ejemplo, `EMP-F785A9`):

   ```bash
   cd /var/www/servicios.intelectalab.com
   bash infrastructure/deploy/restaurar_empresa.sh /root/backups/erp/<respaldo> <CÓDIGO>
   ```

   - El script monta el respaldo en una base aparte (`erp_restaurar_tmp`) y la borra al terminar.
   - Muestra las tablas donde la empresa tiene una cantidad de filas distinta hoy y en el respaldo. Si las cifras no tienen que ver con lo que la empresa contó, revisa que el respaldo sea el correcto.

4. **Restaura**, con el mismo comando y `--aplicar` al final:

   ```bash
   bash infrastructure/deploy/restaurar_empresa.sh /root/backups/erp/<respaldo> <CÓDIGO> --aplicar
   ```

   El script hace esto:
   1. Un respaldo completo previo (`antes_restaurar_<código>`), por si hay que volver atrás.
   2. En **una sola transacción**, borra las filas de la empresa y carga las del respaldo.
   3. Antes de confirmar, comprueba que ninguna relación quede rota. Si alguna lo estaría, se detiene con «No se restauró nada.» e indica cuál.
   4. Repone los archivos adjuntos de la empresa que falten en el disco, sacándolos de `archivos_subidos.tar.gz`. Nunca sobrescribe uno que exista.

5. **Comprueba** con la empresa que recuperó lo que pidió.

6. **Cierra el pedido** en la consola: Atender → Restaurado, con una respuesta que diga qué se restauró y a qué fecha. Si no se pudo, elige Rechazado y explica por qué. La respuesta le llega por correo a quien lo pidió.

## Qué vuelve y qué no

**Vuelve al respaldo:** todo lo que es de la empresa, que son las tablas con `tenant_id`, más `persons`, `organizations` y `role_permissions`, que se filtran por su tabla madre. Eso incluye:

- quién pertenece a la empresa y con qué roles;
- su marca y su configuración;
- el registro de accesos del Credential Vault.

**No se restaura (queda como está hoy):**

| Qué | Por qué |
|---|---|
| Auditoría (`audit_logs`) | Es el historial: no se reescribe. |
| Historial de copias y de pedidos de restauración | Es el historial de este mismo proceso. |
| Suscripción, módulos, pagos del plan, contadores de uso, cambios de estado de la empresa | Los maneja la plataforma, no la empresa. |
| Registro de preguntas del asistente, tablas técnicas (`idempotency_keys`, `outbox_events`) | No son datos de la empresa. |
| Cuentas de usuario (`users`) | Son globales: una cuenta nueva sigue existiendo, pero si se creó después del respaldo deja de pertenecer a la empresa. |

- Las tablas que **no existían** en el respaldo, porque se crearon con migraciones posteriores, no se tocan; el script las nombra.
- Si una tabla ganó columnas después del respaldo, esas columnas toman su valor por defecto.

## Si algo sale mal

- **«No se restauró nada.»** La base quedó como estaba. El mensaje dice qué relación quedaría rota: por ejemplo, una tabla que no se restaura y que apunta a un registro creado después del respaldo. Revísalo antes de reintentar.
- **Volver atrás después de restaurar:** usa el respaldo `antes_restaurar_<código>` con el mismo script:

  ```bash
  bash infrastructure/deploy/restaurar_empresa.sh /root/backups/erp/<…_antes_restaurar_código> <CÓDIGO> --aplicar
  ```

- **Quedó una base `erp_restaurar_tmp`** (por ejemplo, si se cortó la conexión). Bórrala:

  ```bash
  sudo -u postgres psql -c "DROP DATABASE IF EXISTS erp_restaurar_tmp"
  ```

## Cómo se probó (10/12/2026, en local)

- Sobre una copia de la base (`erp_prueba_vivo`) y una carpeta de respaldo armada para la prueba, sin tocar la base de trabajo:
  - después del respaldo se borraron 2 leads de la empresa E2E, se cambió otro y se cambió un lead de otra empresa;
  - la revisión mostró la diferencia y no cambió nada;
  - con `--aplicar` volvieron los 2 leads, se deshizo el cambio y se repuso el archivo adjunto que faltaba;
  - las demás empresas quedaron idénticas: el mismo conteo en todas sus tablas y el mismo contenido de sus leads, incluido el cambio que se les hizo.
- **Camino de error:** con una tabla que apuntaba a un lead creado después del respaldo, se detuvo con «Relación rota… No se restauró nada.» y la base quedó igual.
- La base temporal se borra al terminar.
