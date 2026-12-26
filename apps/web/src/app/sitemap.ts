import type { MetadataRoute } from "next";
import { fetchBlogList } from "@/lib/blog-server";
import { siteOrigin } from "@/lib/site-origin";

// sitemap.xml: las páginas públicas y cada artículo publicado del blog. Se renueva cada hora.
export const revalidate = 3600;

const PAGES: { path: string; priority: number; changeFrequency: "daily" | "weekly" | "monthly" | "yearly" }[] = [
  { path: "/", priority: 1, changeFrequency: "weekly" },
  { path: "/blog", priority: 0.8, changeFrequency: "daily" },
  { path: "/nosotros", priority: 0.6, changeFrequency: "monthly" },
  { path: "/contacto", priority: 0.6, changeFrequency: "monthly" },
  { path: "/ingresar", priority: 0.5, changeFrequency: "yearly" },
  { path: "/instalar", priority: 0.5, changeFrequency: "yearly" },
  { path: "/clientes", priority: 0.5, changeFrequency: "yearly" },
  { path: "/terminos", priority: 0.3, changeFrequency: "yearly" },
  { path: "/privacidad", priority: 0.3, changeFrequency: "yearly" },
  { path: "/cookies", priority: 0.3, changeFrequency: "yearly" },
  { path: "/nivel-de-servicio", priority: 0.3, changeFrequency: "yearly" },
];

export default async function sitemap(): Promise<MetadataRoute.Sitemap> {
  const origin = siteOrigin()?.origin ?? "";
  const entries: MetadataRoute.Sitemap = PAGES.map((p) => ({ url: `${origin}${p.path}`, changeFrequency: p.changeFrequency, priority: p.priority }));

  // Artículos del blog, página por página (la API entrega hasta 24 por página). Si la API no responde,
  // el sitemap sale igual con las páginas fijas.
  for (let page = 1, last = 1; page <= last && page <= 50; page++) {
    const list = await fetchBlogList({ page, limit: 24 });
    if (!list) break;
    last = list.last_page;
    for (const post of list.data) {
      entries.push({ url: `${origin}/blog/${post.slug}`, lastModified: post.published_at, changeFrequency: "monthly", priority: 0.7 });
    }
  }
  return entries;
}
