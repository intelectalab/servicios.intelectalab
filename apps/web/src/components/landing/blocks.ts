import type { LandingBlocks } from "./LandingContent";

/** Bloques fijos de la landing, en su orden de siempre (los data-block de LandingPage.tsx). */
export const FIXED_BLOCKS: [string, string][] = [
  ["proceso", "Cómo funciona"], ["video", "Videos"], ["modulos", "Módulos"], ["comparativa", "Comparativa"],
  ["implementacion", "Implementación"], ["precios", "Planes"], ["arquitectura", "Seguridad"], ["casos", "Casos"],
  ["faq", "Preguntas frecuentes"], ["blog", "Blog y boletín"], ["cta", "Llamado final"],
];

/** Bloques que tenía la landing anterior y ya no existen (rediseño del 23/12/2026). */
const RETIRED = new Set(["cifras", "sectores", "problema", "beneficios", "integraciones"]);

/**
 * El orden guardado antes del rediseño nombra bloques que ya no existen y pondría los planes antes
 * que el recorrido. Ese orden se cambia por el nuevo, conservando los bloques ocultos y las secciones
 * creadas en la consola (antes del llamado final). Al guardar desde la consola queda ya el nuevo.
 */
export function currentBlocks(blocks: LandingBlocks | null): LandingBlocks | null {
  if (!blocks || !blocks.order.some((k) => RETIRED.has(k))) return blocks;
  const fixed = FIXED_BLOCKS.map(([k]) => k);
  const added = blocks.order.filter((k) => !fixed.includes(k) && !RETIRED.has(k));
  const cta = fixed.indexOf("cta");
  return {
    order: [...fixed.slice(0, cta), ...added, ...fixed.slice(cta)],
    hidden: blocks.hidden.filter((k) => !RETIRED.has(k)),
  };
}
