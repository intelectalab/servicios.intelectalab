import type { MetadataRoute } from "next";
import { siteOrigin } from "@/lib/site-origin";

// robots.txt: los buscadores pueden leer la landing, el blog, las páginas legales y las de ingreso;
// no la consola, el portal, el sistema por dentro ni la API.
export default function robots(): MetadataRoute.Robots {
  const origin = siteOrigin()?.origin;
  return {
    rules: [
      {
        userAgent: "*",
        allow: "/",
        disallow: ["/api/", "/consola", "/superadmin", "/portal", "/e/", "/blocked", "/login-preview", "/reset-password", "/dashboard", "/blog/baja"],
      },
    ],
    ...(origin ? { sitemap: `${origin}/sitemap.xml`, host: origin } : {}),
  };
}
