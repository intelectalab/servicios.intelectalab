/**
 * Consultar el portal sin señal (HU-POR-PWA): lo último que la persona vio con señal de Inicio y Mis
 * servicios (con sus órdenes de trabajo) queda en el navegador de su celular, ligado a su sesión, y se
 * muestra con la fecha en que se guardó. Se borra al salir de la cuenta. No se guardan comprobantes
 * ni documentos.
 */
import { ApiError, TIMEOUT_STATUS, apiFetch } from "@/lib/api";
import { getSessionKey } from "@/lib/auth";

const PREFIX = "portal-offline:";
/** Solo estas lecturas se guardan para consultar sin señal. */
const CACHEABLE = ["/v1/portal/home", "/v1/portal/services", "/v1/portal/me"];

export type Offline<T> = { data: T; savedAt: string | null };

/** Marca corta de la sesión (como la app del técnico): una copia solo la ve la sesión que la guardó. */
function sessionKey(): string {
  const token = getSessionKey() ?? "";
  if (!token) return "";
  let hash = 0;
  for (let index = 0; index < token.length; index += 1) hash = (hash * 31 + token.charCodeAt(index)) | 0;
  return String(hash);
}

const storageKey = (path: string) => `${PREFIX}${sessionKey()}:${path}`;

/**
 * Lee con señal (y guarda una copia) o, sin señal, devuelve la copia guardada con su fecha.
 * Un error de la API (no de la red) se lanza igual que siempre.
 */
export async function portalRead<T>(path: string): Promise<Offline<T>> {
  try {
    const data = await apiFetch<T>(path);
    if (CACHEABLE.includes(path) && sessionKey()) {
      try {
        window.localStorage.setItem(storageKey(path), JSON.stringify({ at: new Date().toISOString(), data }));
      } catch {
        // sin espacio o sin almacenamiento: solo no se guarda la copia
      }
    }
    return { data, savedAt: null };
  } catch (error) {
    // Sin señal: fetch falla (no es ApiError) o vence la espera (ApiError con estado 0).
    if (error instanceof ApiError && error.status !== TIMEOUT_STATUS) throw error;
    try {
      const saved = JSON.parse(window.localStorage.getItem(storageKey(path)) ?? "null") as { at: string; data: T } | null;
      if (saved) return { data: saved.data, savedAt: saved.at };
    } catch {
      // copia ilegible: se comporta como sin copia
    }
    throw error;
  }
}

/** Al salir de la cuenta: borra todo lo guardado del portal en este navegador. */
export function clearPortalOffline() {
  try {
    for (let i = window.localStorage.length - 1; i >= 0; i--) {
      const key = window.localStorage.key(i);
      // También las copias de la versión anterior (sin sesión): portal_offline_home / _services.
      if (key?.startsWith(PREFIX) || key?.startsWith("portal_offline_")) window.localStorage.removeItem(key);
    }
  } catch {
    // sin almacenamiento
  }
}
