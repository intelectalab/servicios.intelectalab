# El ERP pasa a intelectaerp.com (26/12/2026)

**intelectaerp.com** es el servidor principal. `servicios.intelectalab.com` solo redirige.

## Qué cambió

| | Antes | Ahora |
|---|---|---|
| Dirección | `servicios.intelectalab.com` | `intelectaerp.com`, y `empresa.intelectaerp.com` para cada empresa |
| Servidor | Compartido con otros sistemas | Propio |
| Carpeta | `/var/www/servicios.intelectalab.com` | `/var/www/intelectaerp.com` |
| Proceso de la web (pm2) | `servicios-web` | `intelectaerp-web` |
| Correo que envía | Cuenta de pruebas | `notificaciones@intelectaerp.com` |

## En el servidor anterior

- Las páginas llevan a la misma ruta en intelectaerp.com. Es una redirección temporal (302), para poder deshacerla. La API responde 410 con la dirección nueva.
- Su programador está apagado, para que las facturas recurrentes, los recordatorios y los avisos no salgan dos veces.
- No se borró nada. Los otros sistemas de ese servidor no se tocaron. La copia y los pasos para volver atrás están en el propio servidor (`/root/backups/erp_mudanza_20261226/LEEME.txt`). Lo registrado en intelectaerp.com después de la mudanza no estaría allá.

## Datos

Se compararon los dos servidores antes del cambio: mismas empresas, usuarios y suscripciones. No hizo falta volver a copiar.

## Para quien lo usa

- Ingresa de nuevo, con su misma contraseña.
- Quien instaló la app desde la dirección anterior la instala otra vez desde `/instalar`.

## Para desplegar

En intelectaerp.com, como root:

```bash
bash /var/www/intelectaerp.com/infrastructure/deploy/deploy.sh
```

`deploy.sh` ya usa ese servidor por defecto. No hay que desplegar en el anterior.

## Pendiente

Guardar los respaldos también fuera del servidor: hoy quedan en el mismo.
