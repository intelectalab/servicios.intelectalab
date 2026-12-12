import type { PublicBlogList, PublicBlogPost } from "@/types/blog";
import type { LandingData } from "@/components/landing/LandingContent";

/**
 * Lecturas del blog desde el servidor web (páginas /blog y /blog/[artículo]): así Google recibe la
 * página completa. La API se consulta por su dirección absoluta; cada respuesta se guarda 60 s.
 */
function apiBase(): string {
  const internal = process.env.INTERNAL_API_URL;
  if (internal) return internal.replace(/\/+$/, "");
  const pub = process.env.NEXT_PUBLIC_API_URL ?? "";
  if (/^https?:\/\//.test(pub)) return pub.replace(/\/+$/, "");
  return `${(process.env.API_PROXY_TARGET ?? "http://127.0.0.1:8000").replace(/\/+$/, "")}/api`;
}

async function get<T>(path: string, revalidate = 60): Promise<T | null> {
  try {
    const res = await fetch(`${apiBase()}${path}`, {
      headers: { Accept: "application/json" },
      next: { revalidate },
      signal: AbortSignal.timeout(4000),
    });
    return res.ok ? ((await res.json()) as T) : null;
  } catch {
    return null;
  }
}

export function fetchBlogList(params: { tag?: string; page?: number; limit?: number } = {}): Promise<PublicBlogList | null> {
  const qs = new URLSearchParams();
  if (params.tag) qs.set("tag", params.tag);
  if (params.page && params.page > 1) qs.set("page", String(params.page));
  if (params.limit) qs.set("limit", String(params.limit));
  const query = qs.toString();
  return get<PublicBlogList>(`/v1/public/blog${query ? `?${query}` : ""}`);
}

export function fetchBlogPost(slug: string): Promise<PublicBlogPost | null> {
  if (!/^[a-z0-9]+(-[a-z0-9]+)*$/.test(slug)) return Promise.resolve(null);
  return get<PublicBlogPost>(`/v1/public/blog/posts/${slug}`);
}

/** Datos públicos de la plataforma para Nosotros y Contacto (los define el superadmin o el .env de la API). */
export interface PublicContact { whatsapp: string | null; email: string | null; schedule: string | null }
export interface PublicProvider { name: string; ruc: string; address: string }

export async function fetchPublicContact(): Promise<PublicContact | null> {
  return (await get<{ contact: PublicContact }>("/v1/public/contact"))?.contact ?? null;
}

export async function fetchProvider(): Promise<PublicProvider | null> {
  return (await get<{ provider: PublicProvider }>("/v1/public/complaints/info"))?.provider ?? null;
}

/** Fecha corta en castellano (Lima): «1 dic. 2026». */
export function blogDate(iso: string): string {
  return new Intl.DateTimeFormat("es-PE", { day: "numeric", month: "short", year: "numeric", timeZone: "America/Lima" }).format(new Date(iso));
}

/** Contenido publicado de la landing (textos, orden, ocultos y secciones nuevas); se renueva cada 30 s. */
export function fetchLandingContent(): Promise<LandingData | null> {
  return get<LandingData>("/v1/public/landing", 30);
}

/** Documento legal publicado (términos, privacidad, cookies, nivel de servicio). Se guarda 60 s. */
export interface PublicLegalDocument { page: string; kind: string; title: string; version: number; body_html: string; published_at: string; legal_reviewed: boolean }

export function fetchLegalDocument(page: string): Promise<PublicLegalDocument | null> {
  return get<PublicLegalDocument>(`/v1/public/legal/${page}`);
}
