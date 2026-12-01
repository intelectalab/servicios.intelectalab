import Link from "next/link";
import type { ReactNode } from "react";
import type { PublicBlogPost } from "@/types/blog";

/** Cabecera y pie de las páginas públicas (blog, Nosotros, Contacto), con el estilo de la landing (landing.css). */
export function BlogChrome({ children, section = "Blog" }: { children: ReactNode; section?: string }) {
  return (
    <div className="landing-blog">
      <header className="hdr-wrap" style={{ borderBottom: "1px solid var(--line)", background: "var(--surface)" }}>
        <div className="wrap hdr">
          <Link className="logo" href="/" aria-label="IntelectaERP, volver al inicio">
            <span className="logo-mark"><svg viewBox="0 0 24 24" fill="none" stroke="#fff" strokeWidth="2.4" strokeLinecap="square"><path d="M5 4v16M10 9v11M15 6v14" /></svg></span>
            <span className="logo-txt"><b>Intelecta<span>ERP</span></b><small>{section}</small></span>
          </Link>
          <div className="hdr-r">
            {section === "Blog" && <Link className="btn btn-ghost btn-sm" href="/blog">Todos los artículos</Link>}
            <Link className="btn btn-orange btn-sm" href="/#solicitar-demo">Solicitar demo</Link>
          </div>
        </div>
      </header>
      <main>{children}</main>
      <footer style={{ borderTop: "1px solid var(--line)", padding: "28px 0", marginTop: "48px" }}>
        <div className="wrap" style={{ display: "flex", flexWrap: "wrap", gap: "12px", justifyContent: "space-between", color: "var(--ink-3)", fontSize: "13px" }}>
          <span>© {new Date().getFullYear()} IntelectaERP · ERP para empresas de servicios en Perú</span>
          <Link href="/" style={{ color: "var(--blue-ink)" }}>Volver a la página principal</Link>
        </div>
      </footer>
    </div>
  );
}

const COVERS = ["c1", "c2", "c3"];

/** Tarjeta de un artículo (la misma de la landing): portada o, sin portada, el color con las iniciales de su etiqueta. */
export function PostCard({ post, index, date }: { post: PublicBlogPost; index: number; date: string }) {
  const initials = (post.tag ?? post.title).replace(/[^A-Za-zÁÉÍÓÚÑáéíóúñ ]/g, "").split(" ").filter(Boolean).slice(0, 2).map((w) => w[0]).join("").toUpperCase();
  return (
    <Link className="post" href={`/blog/${post.slug}`}>
      <div className={`post-cover ${COVERS[index % 3]}`} style={post.cover ? { backgroundImage: `url(${post.cover})`, backgroundSize: "cover", backgroundPosition: "center" } : undefined}>
        {post.tag && <span className="tag">{post.tag}</span>}
        {!post.cover && <span className="big">{initials || "IE"}</span>}
      </div>
      <div className="post-b">
        <h3>{post.title}</h3>
        <p>{post.excerpt}</p>
        <div className="post-m"><span>{post.reading_minutes} min de lectura · {date}</span><b>Leer <span className="ms">arrow_forward</span></b></div>
      </div>
    </Link>
  );
}
