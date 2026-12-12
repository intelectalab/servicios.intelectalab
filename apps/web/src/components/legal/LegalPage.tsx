import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { BlogChrome } from "@/components/blog/BlogChrome";
import { blogDate, fetchLegalDocument } from "@/lib/blog-server";
import "@/components/blog/blog-article.css";

/** Las cuatro páginas legales, en el orden del pie de la landing. */
export const LEGAL_LINKS = [
  { page: "terminos", label: "Términos y condiciones" },
  { page: "privacidad", label: "Política de privacidad" },
  { page: "cookies", label: "Política de cookies" },
  { page: "nivel-de-servicio", label: "Nivel de servicio" },
] as const;

export type LegalSlug = (typeof LEGAL_LINKS)[number]["page"];

export async function legalMetadata(page: LegalSlug): Promise<Metadata> {
  const doc = await fetchLegalDocument(page);
  const label = LEGAL_LINKS.find((l) => l.page === page)!.label;
  return {
    title: `${doc?.title ?? label} · IntelectaERP`,
    description: `${doc?.title ?? label} de IntelectaERP, el ERP para empresas de servicios en Perú.`,
    alternates: { canonical: `/${page}` },
  };
}

/**
 * Página pública de un documento legal: muestra la versión vigente que publica la consola, con su
 * número y fecha. Mientras el abogado no la revise, lleva el aviso de borrador.
 */
export async function LegalPage({ page }: { page: LegalSlug }) {
  const doc = await fetchLegalDocument(page);
  if (!doc) notFound();

  return (
    <BlogChrome section="Legal">
      <article className="wrap" style={{ maxWidth: "800px", paddingTop: "40px" }}>
        <nav aria-label="Documentos legales" style={{ display: "flex", flexWrap: "wrap", gap: "8px", marginBottom: "22px" }}>
          {LEGAL_LINKS.map((l) => (
            <Link key={l.page} className={`chip${l.page === page ? " blue" : ""}`} href={`/${l.page}`} aria-current={l.page === page ? "page" : undefined}>{l.label}</Link>
          ))}
        </nav>
        <h1 style={{ fontSize: "clamp(1.9rem,3.4vw,2.5rem)", lineHeight: 1.15, margin: "0 0 10px" }}>{doc.title}</h1>
        <p style={{ color: "var(--ink-3)", fontSize: "13.5px", margin: 0 }}>Versión {doc.version} · vigente desde el {blogDate(doc.published_at)}</p>
        {!doc.legal_reviewed && (
          <p role="note" style={{ marginTop: "16px", padding: "12px 14px", borderRadius: "10px", background: "#fff7e6", border: "1px solid #f3d39a", color: "#7a4b00", fontSize: "14px" }}>
            Borrador pendiente de revisión legal. Los datos entre [corchetes] se completan antes de la versión final.
          </p>
        )}
        {/* El HTML lo limpia la API al guardar (solo las etiquetas del editor). */}
        <div className="blog-article" style={{ marginTop: "26px" }} dangerouslySetInnerHTML={{ __html: doc.body_html }} />
      </article>
    </BlogChrome>
  );
}
