/**
 * Textos fijos de la landing que se pueden cambiar desde Consola → Landing → Secciones.
 * `es` es el texto de siempre (el que está en LandingPage.tsx dentro de <T k="…">); el inglés de siempre
 * sale de landing-en.ts. Entre asteriscos va la parte resaltada (*así*), solo donde hay `mark`.
 * Generado al crear el editor: si cambia un texto en LandingPage.tsx, cámbielo también aquí.
 */
export interface LandingTextDef { key: string; group: string; label: string; es: string; mark?: string }

export const LANDING_TEXT_GROUPS: Record<string, string> = {
  "hero": "Portada",
  "proceso": "Cómo funciona",
  "video": "Videos",
  "modulos": "Módulos",
  "comparativa": "Comparativa",
  "implementacion": "Implementación",
  "precios": "Planes",
  "arquitectura": "Seguridad",
  "casos": "Casos",
  "faq": "Preguntas frecuentes",
  "blog": "Blog y boletín",
  "cta": "Llamado final",
  "foot": "Pie de página",
};

export const LANDING_TEXTS: LandingTextDef[] = [
  {"key": "hero.title", "group": "hero", "label": "Título", "es": "El ERP de las empresas que venden servicios"},
  {"key": "hero.sub", "group": "hero", "label": "Bajada", "es": "Órdenes de trabajo, facturación, cobranza y contabilidad en un solo sistema, para consultoras, ingenierías, integradores y empresas de mantenimiento del Perú."},
  {"key": "hero.cta1", "group": "hero", "label": "Botón principal", "es": "Agendar demo de 30 minutos"},
  {"key": "hero.cta2", "group": "hero", "label": "Enlace al video", "es": "Ver el video de 4 minutos"},
  {"key": "hero.note", "group": "hero", "label": "Pie de la imagen", "es": "Pantalla real: flujo de caja a 13 semanas. Servicios Técnicos Andinos S.A.C. es una empresa de ejemplo."},
  {"key": "proceso.title", "group": "proceso", "label": "Título", "es": "Una visita técnica, desde la orden hasta el asiento contable"},
  {"key": "proceso.sub", "group": "proceso", "label": "Bajada", "es": "Este es un mantenimiento de bombas de S/ 2,450.00 más IGV, tal como queda en el sistema. Nadie vuelve a digitar un dato: cada área continúa lo que dejó la anterior."},
  {"key": "proceso.s1-title", "group": "proceso", "label": "Paso 1: título", "es": "1. Operaciones asigna la orden"},
  {"key": "proceso.s1-text", "group": "proceso", "label": "Paso 1: texto", "es": "La orden nace del contrato, con su checklist. El sistema comprueba que el técnico tenga libre ese horario."},
  {"key": "proceso.s2-title", "group": "proceso", "label": "Paso 2: título", "es": "2. El técnico la atiende desde su celular"},
  {"key": "proceso.s2-text", "group": "proceso", "label": "Paso 2: texto", "es": "Ve su ruta, completa el checklist y registra repuestos, incluso sin señal."},
  {"key": "proceso.s3-title", "group": "proceso", "label": "Paso 3: título", "es": "3. Finanzas factura lo que se ejecutó"},
  {"key": "proceso.s3-text", "group": "proceso", "label": "Paso 3: texto", "es": "Al cerrar la orden aparece en «Por facturar», con el monto pactado en el contrato y el IGV calculado."},
  {"key": "proceso.s4-title", "group": "proceso", "label": "Paso 4: título", "es": "4. El abono se concilia con el banco"},
  {"key": "proceso.s4-text", "group": "proceso", "label": "Paso 4: texto", "es": "Se importa el extracto y cada línea se empareja con su cobro por monto y número de operación."},
  {"key": "proceso.s5-title", "group": "proceso", "label": "Paso 5: título", "es": "5. Contabilidad ya tiene los asientos"},
  {"key": "proceso.s5-text", "group": "proceso", "label": "Paso 5: texto", "es": "El repuesto, la venta, la detracción y el cobro quedan registrados con sus cuentas, listos para revisar."},
  {"key": "video.title", "group": "video", "label": "Título", "es": "Véalo funcionando"},
  {"key": "video.sub", "group": "video", "label": "Bajada", "es": "Grabado en el sistema real con una empresa de ejemplo. Los videos llevan subtítulos y no tienen sonido."},
  {"key": "modulos.title", "group": "modulos", "label": "Título", "es": "Lo que cubre el sistema, área por área"},
  {"key": "comparativa.title", "group": "comparativa", "label": "Título", "es": "Frente a lo que suele usarse hoy"},
  {"key": "implementacion.title", "group": "implementacion", "label": "Título", "es": "Diez días hábiles para empezar a operar"},
  {"key": "implementacion.sub", "group": "implementacion", "label": "Bajada", "es": "Un consultor asignado carga sus propios datos con usted. Cada etapa se valida antes de pasar a la siguiente."},
  {"key": "precios.title", "group": "precios", "label": "Título", "es": "Planes sin cobro por comprobante"},
  {"key": "precios.sub", "group": "precios", "label": "Bajada", "es": "El plan mensual no tiene permanencia y puede exportar sus datos cuando quiera."},
  {"key": "precios.needs", "group": "precios", "label": "Ayuda para elegir plan", "es": "¿No sabe cuál elegir? Marque lo que necesita"},
  {"key": "precios.extra", "group": "precios", "label": "Nota bajo la tabla", "es": "Se puede sumar usuarios, otra razón social o una implementación asistida."},
  {"key": "arquitectura.title", "group": "arquitectura", "label": "Título", "es": "Lo que preguntará su área de sistemas"},
  {"key": "arquitectura.sub", "group": "arquitectura", "label": "Bajada", "es": "Y también su auditor."},
  {"key": "casos.title", "group": "casos", "label": "Título", "es": "Empresas de servicios que ordenaron su operación"},
  {"key": "faq.title", "group": "faq", "label": "Título", "es": "Antes de contratar"},
  {"key": "faq.help-text", "group": "faq", "label": "Texto de ayuda", "es": "Si su consulta no está aquí, escríbanos o abra el chat. Atendemos de lunes a viernes, de 8:00 a 18:00."},
  {"key": "blog.title", "group": "blog", "label": "Título", "es": "Guías para gerencia y finanzas"},
  {"key": "blog.news-title", "group": "blog", "label": "Boletín: título", "es": "Boletín mensual"},
  {"key": "blog.news-sub", "group": "blog", "label": "Boletín: texto", "es": "Cambios normativos y buenas prácticas, una vez al mes."},
  {"key": "cta.title", "group": "cta", "label": "Título", "es": "Véalo con una orden de su propia empresa"},
  {"key": "cta.text", "group": "cta", "label": "Texto", "es": "En 30 minutos un consultor recorre un caso típico de su sector y responde sobre migración, plan y fechas."},
  {"key": "cta.btn1", "group": "cta", "label": "Botón", "es": "Agendar demo de 30 minutos"},
  {"key": "foot.text", "group": "foot", "label": "Descripción", "es": "ERP en la nube para consultoras, ingenierías, integradores y empresas de mantenimiento en Perú."},
];
