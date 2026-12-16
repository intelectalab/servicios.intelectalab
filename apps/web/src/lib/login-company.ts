/** Enlaces de ingreso por empresa (/e/{nombre-corto}) y a dónde volver al cerrar sesión. Sin React: lo usa también lib/api.ts. */

const SLUG = /^[a-z0-9](?:[a-z0-9-]{1,38}[a-z0-9])$/;

/** Enlace de ingreso de una empresa, relativo al sistema. */
export const loginPath = (slug: string | null | undefined) => (slug && SLUG.test(slug) ? `/e/${slug}` : "/login");

/** Agrega ?empresa= a una ruta de ingreso para que la pantalla siguiente conserve la marca. */
export const withCompany = (path: string, slug: string | null | undefined) =>
  slug ? `${path}${path.includes("?") ? "&" : "?"}empresa=${encodeURIComponent(slug)}` : path;

/**
 * Quien entra por el enlace de su empresa (/e/{nombre-corto}) vuelve ahí al salir. Se guarda en
 * este navegador al iniciar sesión; entrar por el ingreso general lo borra.
 */
const COMPANY_KEY = "erp-login-company";

export function rememberLoginCompany(slug: string | null | undefined) {
  try {
    if (slug && SLUG.test(slug)) localStorage.setItem(COMPANY_KEY, slug);
    else localStorage.removeItem(COMPANY_KEY);
  } catch {
    // Sin almacenamiento (navegación privada estricta): al salir, el ingreso general.
  }
}

/**
 * A dónde ir al cerrar sesión. Si se entró por el ingreso general, a la página de ingreso de su
 * área (/ingresar, /clientes o /consola). Si se entró por el
 * enlace de la empresa, a su enlace vigente: el que devuelve la API al salir (`serverSlug`, sacado
 * de la configuración de la empresa de la sesión; null si ya no tiene enlace o no está activa). Si
 * la API no pudo responder (`undefined`), el que se guardó al entrar.
 */
/** Página de ingreso de cada área: portal de clientes, consola de la plataforma o empresa. */
export function areaLoginPath(pathname?: string): string {
  const path = pathname ?? (typeof window !== "undefined" ? window.location.pathname : "");
  if (path === "/portal" || path.startsWith("/portal/")) return "/clientes";
  if (path === "/superadmin" || path.startsWith("/superadmin/")) return "/consola";
  return "/ingresar";
}

export function logoutPath(serverSlug?: string | null): string {
  let stored: string | null = null;
  try {
    stored = localStorage.getItem(COMPANY_KEY);
  } catch {
    stored = null;
  }
  if (!stored) return areaLoginPath();
  const slug = serverSlug === undefined ? stored : serverSlug;
  return slug ? loginPath(slug) : areaLoginPath();
}
