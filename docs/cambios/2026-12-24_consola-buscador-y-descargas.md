# Consola: buscador de empresas, descargas de Documentos legales y aviso «Cambios sin guardar»

Fecha: 2026-12-24.

## Qué pasaba

Se vio al probar los guardados de la consola con el rediseño. Los cuatro puntos venían de antes:

1. El buscador (Ctrl K) decía «Buscar en la plataforma…», pero solo encontraba pantallas.
2. En **Documentos legales**, una versión ya publicada decía «Cambios sin guardar» al abrirla.
3. En **Documentos legales**, «Exportar a Excel» y «CSV» respondían «No se pudo exportar», en las versiones y en las aceptaciones.
4. Cada Excel de la consola pedía la marca de una empresa que la consola no tiene. El archivo salía bien, pero quedaba un error en el registro del servidor.

## Qué cambió

1. `GlobalSearch`: en la consola busca también empresas por nombre, razón social, RUC o código, con o sin tildes, y abre su ficha.
2. `LegalEditor`: abrir o publicar una versión ya no cuenta como una edición.
3. `PlatformDashboardController::EXPORTS`: se agregan `legal_documents` y `legal_acceptances`.
4. `lib/branding.ts`: la consola no pide marca; sus archivos salen con los colores de siempre.

## Pruebas

- `PlatformDashboardTest` revisa que todas las tablas de la consola estén en la lista de descargas permitidas.
- Guardados, descargas y confirmaciones de la consola, sobre una copia de la base y sin enviar correos reales.
