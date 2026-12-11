/**
 * Editor en vivo de la landing: la consola (/superadmin/landing) tiene la landing real en un iframe
 * del mismo dominio (/?preview=1&live=1) y le pasa el borrador con postMessage en cada cambio, sin
 * guardar. La landing avisa qué se pulsó o se arrastró. Ambos lados comprueban el origen y la
 * ventana que envía.
 */
import type { Lang, LandingData } from "./LandingContent";

export const LIVE_PREFIX = "landing-live:";

/** Consola → landing. */
export type ToLanding =
  | { type: "landing-live:state"; data: LandingData; lang: Lang; theme: "light" | "dark"; names: Record<string, string>; selected: string | null }
  | { type: "landing-live:scroll"; key: string };

/** Landing → consola. */
export type FromLanding =
  | { type: "landing-live:ready" }
  | { type: "landing-live:select"; block: string | null; text: string | null }
  | { type: "landing-live:move"; key: string; before: string | null }
  | { type: "landing-live:step"; key: string; d: -1 | 1 }
  | { type: "landing-live:hide"; key: string };

export function isLiveMessage<T extends { type: string }>(e: MessageEvent, source: MessageEventSource | null): e is MessageEvent<T> {
  return e.origin === window.location.origin && e.source === source && typeof e.data?.type === "string" && e.data.type.startsWith(LIVE_PREFIX);
}

/** Igual que la API al publicar: el nombre de la imagen pasa a su dirección y se quita la marca de autorización. */
export function liveContent(draft: Record<string, unknown>): Record<string, unknown> {
  const walk = (v: unknown, key?: string): unknown => {
    if (key === "image" && typeof v === "string" && v && !v.startsWith("/")) return `/api/v1/public/landing/images/${v}`;
    if (key === "video" && typeof v === "string") return parseVideo(v);
    if (Array.isArray(v)) return v.map((x) => walk(x));
    if (v && typeof v === "object") return Object.fromEntries(Object.entries(v).filter(([k]) => k !== "consent").map(([k, x]) => [k, walk(x, k)]));
    return v;
  };
  return walk(draft) as Record<string, unknown>;
}

/** Enlace de YouTube o Vimeo escrito en el formulario (la API hace la misma lectura al guardar). */
export function parseVideo(url: string): { provider: string; id: string } | null {
  const u = url.trim();
  const yt = u.match(/(?:youtube(?:-nocookie)?\.com\/(?:watch\?(?:.*&)?v=|embed\/|shorts\/|live\/)|youtu\.be\/)([A-Za-z0-9_-]{11})/);
  if (yt) return { provider: "youtube", id: yt[1] };
  const vm = u.match(/vimeo\.com\/(?:video\/)?(\d{6,12})/);
  if (vm) return { provider: "vimeo", id: vm[1] };
  return null;
}
