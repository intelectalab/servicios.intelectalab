import type { LoginBrand } from "@/lib/login-brand";

/**
 * Dirección absoluta de la API para las consultas que hace el servidor web. La web llama a la API
 * por "/api" (mismo origen, por la cookie de la sesión), pero `fetch` en el servidor necesita una
 * dirección completa: con "/api" se toma el origen de API_PROXY_TARGET; si no hay, en producción el
 * del sistema (APP_URL, SITE_URL o TENANT_URL, donde nginx atiende /api) y en desarrollo la API local. Nunca
 * sale del encabezado Host de la visita, que lo elige quien la hace.
 */
function serverApiBase(): string | null {
  const base = (process.env.NEXT_PUBLIC_API_URL ?? "").replace(/\/+$/, "");
  if (/^https?:\/\//.test(base)) return base;
  if (!base.startsWith("/")) return null;
  const origin = process.env.API_PROXY_TARGET
    ?? (process.env.NODE_ENV === "production" ? process.env.APP_URL || process.env.SITE_URL || process.env.TENANT_URL : "http://127.0.0.1:8000");
  return origin && /^https?:\/\//.test(origin) ? `${origin.replace(/\/+$/, "")}${base}` : null;
}

/**
 * La marca de la empresa, consultada por el servidor web antes de enviar la página: así el
 * navegador recibe la pantalla de ingreso ya con su logo y su color, sin cambiar al cargar.
 * Cada enlace se consulta a la API como mucho una vez por minuto (la API limita las consultas
 * por dirección y todas estas salen del servidor web); el navegador la vuelve a pedir al abrir la
 * página, así que un cambio recién guardado se ve enseguida. Si la API no responde a tiempo, null:
 * la página sale con el ingreso general hasta que responda la consulta del navegador.
 */
export async function fetchLoginBrand(slug: string | null | undefined): Promise<LoginBrand | null> {
  const clean = (slug ?? "").toLowerCase().trim();
  if (!/^[a-z0-9-]{3,40}$/.test(clean)) return null;
  const base = serverApiBase();
  if (!base) return null;

  try {
    const res = await fetch(`${base}/v1/public/login-brand/${encodeURIComponent(clean)}`, {
      headers: { Accept: "application/json" },
      next: { revalidate: 60 },
      signal: AbortSignal.timeout(2500),
    });
    return res.ok ? ((await res.json()) as LoginBrand) : null;
  } catch {
    return null;
  }
}
