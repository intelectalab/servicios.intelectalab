import { APP_HEADERS, startSession } from "./auth";

/**
 * Modo supervisor: la consola entra a ver una empresa en solo lectura (SupervisionController).
 * La API cambia la cookie de la sesión por una de supervisión (30 min) y guarda la de la consola
 * en otra cookie; aquí se recuerda qué empresa se está viendo, para volver a su ficha al salir
 * o cuando la supervisión vence (entonces la API ya no la acepta y se usa /supervision/resume).
 */
const FLAG = "erp.supervision";
const API_BASE = process.env.NEXT_PUBLIC_API_URL ?? "";

export type SupervisionInfo = { tenant_id: string; reason: string; started_at: string | null; expires_at: string | null; read_only: boolean };

export function rememberSupervision(tenantId: string) {
  try { window.sessionStorage.setItem(FLAG, tenantId); } catch { /* sin almacenamiento: al vencer, va al ingreso */ }
}

export function supervisedTenant(): string | null {
  if (typeof window === "undefined") return null;
  try { return window.sessionStorage.getItem(FLAG); } catch { return null; }
}

function forget() {
  try { window.sessionStorage.removeItem(FLAG); } catch { /* nada que borrar */ }
}

function consoleUrl(tenantId: string | null, note?: string) {
  return tenantId ? `/superadmin/tenants/${tenantId}${note ? `?supervision=${note}` : ""}` : "/superadmin/tenants";
}

let leaving: Promise<string | null> | null = null;

/**
 * Vuelve a la consola. «exit»: la sesión de supervisión sigue viva y se cierra. «resume»: ya
 * venció. Devuelve la dirección a la que ir, o null si la consola tampoco tiene sesión.
 */
export function leaveSupervision(how: "exit" | "resume"): Promise<string | null> {
  leaving ??= (async () => {
    const tenantId = supervisedTenant();
    const response = await fetch(`${API_BASE}/v1/supervision/${how}`, {
      method: "POST",
      credentials: "include",
      headers: { Accept: "application/json", ...APP_HEADERS },
    }).catch(() => null);
    const data = response?.ok ? await response.json().catch(() => null) : null;
    forget();
    if (!data?.restored) return null;
    startSession("platform", false);
    return consoleUrl(tenantId, how === "resume" ? (data.ended === "cut" ? "cortada" : "vencida") : undefined);
  })().finally(() => { leaving = null; });
  return leaving;
}

let lastScreen = "";

/** Anota en las dos auditorías la pantalla que abre el supervisor (una vez por cambio de pantalla). */
export function recordScreen(path: string, title: string) {
  if (path === lastScreen) return;
  lastScreen = path;
  void fetch(`${API_BASE}/v1/supervision/screen`, {
    method: "POST",
    credentials: "include",
    headers: { Accept: "application/json", "Content-Type": "application/json", ...APP_HEADERS },
    body: JSON.stringify({ path: path.slice(0, 300), title: title.slice(0, 120) || null }),
  }).catch(() => { lastScreen = ""; });
}
