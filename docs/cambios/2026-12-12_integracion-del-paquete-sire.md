# Integración del paquete del 11/12 (SIRE, Nubefact, pasarelas, exportación contable)

Fecha: 2026-12-12 · Rama: `integracion-sire-traspaso` (no está en `main`, ni subida, ni desplegada)

## Qué se hizo

1. **Se trajo el paquete** `intelectaerp-traspaso-2026-12-11.zip` (9 commits) encima de `main`. El único
   choque fue una fila de este README: se dejaron las dos.
2. **Autoría:** los 9 commits quedan a nombre de la empresa, sin la línea de firma de Claude ni los
   enlaces a sus sesiones.
3. **Migraciones:** las dos nuevas (`accounting_sync` y `payment_gateways`) corren bien en la base local, y
   `schema_reference.sql` quedó regenerado (lo usa el CI de la empresa).
4. **Pruebas:** el paquete trae 60 pruebas que nunca se habían corrido. Al correrlas fallaron 50.
   Ahora pasan 539 de 541. Las dos que faltan son del antivirus (ver abajo).

## Lo que se corrigió en el código (no solo en las pruebas)

| Dónde | Qué pasaba | Arreglo |
| --- | --- | --- |
| SIRE: texto en ASCII | Al quitar tildes, según el servidor «CONSTRUCCIÓN» salía «CONSTRUCCI'ON». SUNAT lo rechazaría. | Se separa la letra de su tilde (forma Unicode NFD) y se borra la tilde. Ya no depende de `iconv`. |
| Avisos de pago (`payment_webhook_events`) | La tabla quedó sin aislamiento por empresa (RLS), la única de 200. La pantalla Seguridad lo marcaba en rojo. | RLS como todas, y la empresa obligatoria en cada fila. La empresa se sabe por la conexión de la URL antes de guardar, así que el aviso sigue funcionando y la clave única sigue frenando duplicados. |
| Consulta de DNI | Solo llenaba «apellido» con el paterno; el materno se perdía. | Devuelve nombres, paterno y materno por separado y llena las tres cajas nuevas de la ficha. |
| Aviso de contrato por vencer | Armaba el nombre del cliente con `family_name`. | Usa `display_name` («Paterno Materno, Nombres»), igual que el resto. |

## Lo que se corrigió solo en las pruebas

Las pruebas se escribieron contra una versión anterior del sistema:

- Faltaba el tipo de comprobante (factura o boleta) al generar desde eventos.
- El RUC del cliente de prueba ahora es al azar.
- Las compras exigen centro de costo.
- Los tipos de actividad válidos son `CALL` y `MEETING`, no `LLAMADA` ni `REUNION`.
- El reporte de utilización necesita el módulo de horas.
- Hay dos plantillas de mensaje nuevas.
- Nubefact aparece como proveedor disponible.

Había además errores de la propia prueba:

- `Http::fake` acumula respuestas y gana la primera.
- La prueba de avisos entraba con el mismo usuario que debía recibir el aviso.
- Faltaba volver a poner la empresa activa para leer bajo RLS.
- El disparador del asiento descuadrado es diferido y no corría dentro de la transacción de la prueba.
- El conteo de reenvíos no sumaba los intentos fallidos.

`phpunit.xml` fija el idioma en castellano para las pruebas.

## Cómo se probó en el navegador (local, administrador de Tenant AB)

- **SIRE, ventas, octubre 2026:** 6 comprobantes; base 6,750.68 + IGV 1,215.12 = 7,965.80. La nota de
  crédito sale en negativo y enlazada a su boleta.
- **SIRE, compras, octubre 2026:** 7 compras. La de dólares sale convertida a soles con su tipo de cambio,
  y las que tienen detracción llevan la «D».
- **Registrar cobro de S/ 100 con «aplicar a las más antiguas»:** F001-00000001 pasó de 75.59 a 0, y
  F001-00000002 de 1038.00 a 1013.59. Es el mismo comportamiento de antes.
- **Ficha nueva de persona, DNI 12345678 (padrón de prueba):** llenó JUAN CARLOS / PEREZ / QUISPE.

## Pendiente antes de desplegar

- **Contadora:** validar el formato del SIRE contra las plantillas oficiales de SUNAT (Anexos 3 y 11). La
  pantalla descarga el archivo marcado «POR-VALIDAR» hasta entonces. Además, revisar dos criterios:
  - un recibo por honorarios (tipo 02) entra en el Registro de Compras;
  - los importes en dólares se escriben convertidos a soles.
- **Antivirus:** sus dos pruebas fallan en Windows porque el puerto de prueba rechaza la conexión. El mismo
  código, corrido por fuera de las pruebas, responde bien («stream: OK»). Falta confirmarlo en el CI de
  Linux.
- **Idioma en producción:** el `.env` del servidor dice hoy `APP_LOCALE=en` (revisado el 12/12). Está
  aprobado cambiarlo a `APP_LOCALE=es` en el mismo despliegue, con copia previa del `.env`.
  `APP_FALLBACK_LOCALE` se queda en `en`.
- **Despliegue:** corre dos migraciones nuevas, y el cobro por pasarela no se activa hasta que una empresa
  conecte la suya.
