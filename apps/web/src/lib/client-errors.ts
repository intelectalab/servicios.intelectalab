import { APP_HEADERS } from "@/lib/auth";
import { ApiError } from "@/lib/api";

/**
 * Aviso de las pantallas que fallan (consola → Errores del sistema). Solo viaja el mensaje, dónde
 * pasó y el rastro técnico: nada de lo que la persona escribió. Nunca interrumpe ni muestra nada.
 */

// Ruido que no es una falla del sistema: cortes de red, extensiones del navegador y avisos inofensivos.
const IGNORED = /^Script error\.?$|ResizeObserver loop|Failed to fetch|NetworkError|Load failed|Network request failed|AbortError|aborted|chrome-extension:|moz-extension:|safari-web-extension:|NEXT_REDIRECT|NEXT_NOT_FOUND|NEXT_HTTP_ERROR/i;
/** Tras publicar una versión, una pestaña abierta desde antes pide archivos que ya no existen. */
const OLD_VERSION = /ChunkLoadError|Loading (?:CSS )?chunk|Failed to load chunk|dynamically imported module|Importing a module script failed/i;

const REPEAT_MS = 60_000;
const sent = new Map<string, number>();

const parts = (error: unknown) => (error instanceof Error
  ? { name: error.name, message: error.message, stack: error.stack }
  : { name: undefined, message: typeof error === "string" ? error : "", stack: undefined });

export function isOldVersion(error: unknown): boolean {
  const { name, message } = parts(error);
  return OLD_VERSION.test(`${name ?? ""} ${message}`);
}

export function reportClientError(error: unknown): void {
  try {
    // Lo que respondió la API ya lo registra la API.
    if (error instanceof ApiError || isOldVersion(error)) return;
    const { name, message, stack } = parts(error);
    if (!message || IGNORED.test(`${name ?? ""} ${message} ${stack ?? ""}`)) return;

    const route = window.location.pathname;
    const key = `${route}|${message}`;
    const now = Date.now();
    if (now - (sent.get(key) ?? 0) < REPEAT_MS) return;
    if (sent.size > 50) sent.clear();
    sent.set(key, now);

    void fetch(`${process.env.NEXT_PUBLIC_API_URL ?? ""}/v1/public/client-errors`, {
      method: "POST",
      keepalive: true,
      credentials: "same-origin",
      headers: { "Content-Type": "application/json", Accept: "application/json", ...APP_HEADERS },
      body: JSON.stringify({ message: message.slice(0, 2000), route: route.slice(0, 500), kind: name?.slice(0, 80), stack: stack?.slice(0, 8000) }),
    }).catch(() => undefined);
  } catch {
    // Avisar de una falla nunca causa otra.
  }
}
