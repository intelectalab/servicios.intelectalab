import type { Metadata } from "next";
import Link from "next/link";
import { BlogChrome, PostCard } from "@/components/blog/BlogChrome";
import { blogDate, fetchBlogList } from "@/lib/blog-server";

export const metadata: Metadata = {
  title: "Blog · IntelectaERP",
  description: "Guías prácticas para empresas de servicios en Perú: operaciones, inventario, facturación SUNAT, tesorería y contabilidad.",
  alternates: { canonical: "/blog" },
};

/** Todos los artículos publicados, con filtro por etiqueta y páginas. */
export default async function BlogIndexPage({ searchParams }: { searchParams: Promise<{ tag?: string; page?: string }> }) {
  const { tag, page } = await searchParams;
  const current = Math.max(1, Number(page) || 1);
  const list = await fetchBlogList({ tag, page: current });
  const posts = list?.data ?? [];
  const href = (t?: string, p?: number) => {
    const qs = new URLSearchParams();
    if (t) qs.set("tag", t);
    if (p && p > 1) qs.set("page", String(p));
    const q = qs.toString();
    return `/blog${q ? `?${q}` : ""}`;
  };

  return (
    <BlogChrome>
      <section className="sec">
        <div className="wrap">
          <div className="sec-head" style={{ marginBottom: "22px" }}>
            <span className="eyebrow">Blog</span>
            <h1 style={{ fontSize: "clamp(1.8rem,3vw,2.4rem)" }}>Guías prácticas para empresas de servicios en Perú</h1>
          </div>
          {list && list.tags.length > 0 && (
            <nav aria-label="Filtrar por etiqueta" style={{ display: "flex", flexWrap: "wrap", gap: "8px", marginBottom: "22px" }}>
              <Link className={`chip${!tag ? " blue" : ""}`} href={href()} aria-current={!tag ? "page" : undefined}>Todos</Link>
              {list.tags.map((t) => (
                <Link key={t} className={`chip${tag === t ? " blue" : ""}`} href={href(t)} aria-current={tag === t ? "page" : undefined}>{t}</Link>
              ))}
            </nav>
          )}
          {!list ? (
            <p style={{ color: "var(--ink-3)" }}>No se pudieron cargar los artículos. Vuelve a intentarlo en unos minutos.</p>
          ) : posts.length === 0 ? (
            <p style={{ color: "var(--ink-3)" }}>{tag ? `Aún no hay artículos de ${tag}.` : "Pronto publicaremos los primeros artículos."}</p>
          ) : (
            <div className="posts">
              {posts.map((post, i) => <PostCard key={post.slug} post={post} index={i} date={blogDate(post.published_at)} />)}
            </div>
          )}
          {list && list.last_page > 1 && (
            <nav aria-label="Páginas" style={{ display: "flex", gap: "8px", justifyContent: "center", marginTop: "28px" }}>
              {current > 1 && <Link className="btn btn-secondary btn-sm" href={href(tag, current - 1)}>← Anteriores</Link>}
              <span style={{ alignSelf: "center", color: "var(--ink-3)", fontSize: "13px" }}>Página {current} de {list.last_page}</span>
              {current < list.last_page && <Link className="btn btn-secondary btn-sm" href={href(tag, current + 1)}>Siguientes →</Link>}
            </nav>
          )}
        </div>
      </section>
    </BlogChrome>
  );
}
