// Dirección pública del sitio: la de la página pública (SITE_URL) o, con un solo dominio, la de la API.
// La usan las vistas previas al compartir un enlace (Open Graph), robots.txt y sitemap.xml.
export function siteOrigin(): URL | undefined {
  for (const value of [process.env.SITE_URL, process.env.NEXT_PUBLIC_API_URL]) {
    try {
      if (value && /^https?:\/\//.test(value)) return new URL(new URL(value).origin);
    } catch {
      // Valor mal escrito: se prueba el siguiente.
    }
  }
  return undefined;
}
