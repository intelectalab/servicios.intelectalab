/**
 * Subdominio de cada empresa: {nombre-corto}.{dominio de TENANT_URL}. Sin TENANT_URL no hay.
 * Lo usan el proxy y las páginas del servidor; el navegador no lo necesita.
 */
const TENANT_HOST = process.env.TENANT_URL ? new URL(process.env.TENANT_URL).host.toLowerCase() : null;
/** Nombres bajo el dominio que no son de una empresa (igual que TenantSite en la API). */
const GENERAL = ["www", "app"];

/** Encabezado con el que el proxy avisa a la página de ingreso que ya se está en el subdominio. */
export const TENANT_HOST_HEADER = "x-tenant-host";

/** Nombre corto de la empresa según la dirección visitada; null en la dirección general. */
export function tenantOfHost(host: string | null | undefined): string | null {
  const suffix = `.${TENANT_HOST}`;
  const clean = host?.toLowerCase() ?? "";
  if (!TENANT_HOST || !clean.endsWith(suffix)) return null;
  const label = clean.slice(0, -suffix.length);
  return !/^[a-z0-9-]+$/.test(label) || GENERAL.includes(label) ? null : label;
}
