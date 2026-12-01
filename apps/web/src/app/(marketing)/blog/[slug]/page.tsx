import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { BlogChrome, PostCard } from "@/components/blog/BlogChrome";
import { blogDate, fetchBlogPost } from "@/lib/blog-server";
import "@/components/blog/blog-article.css";

export async function generateMetadata({ params }: { params: Promise<{ slug: string }> }): Promise<Metadata> {
  const { slug } = await params;
  const post = await fetchBlogPost(slug);
  if (!post) return { title: "Artículo no encontrado · IntelectaERP" };
  return {
    title: `${post.title} · Blog IntelectaERP`,
    description: post.excerpt,
    alternates: { canonical: `/blog/${post.slug}` },
    // Lo que se ve al compartir el enlace (WhatsApp, LinkedIn).
    openGraph: { type: "article", title: post.title, description: post.excerpt, publishedTime: post.published_at, images: post.cover ? [post.cover] : undefined },
  };
}

export default async function BlogPostPage({ params }: { params: Promise<{ slug: string }> }) {
  const { slug } = await params;
  const post = await fetchBlogPost(slug);
  if (!post) notFound();

  return (
    <BlogChrome>
      <article className="wrap" style={{ maxWidth: "760px", paddingTop: "40px" }}>
        <Link href={post.tag ? `/blog?tag=${encodeURIComponent(post.tag)}` : "/blog"} className="eyebrow" style={{ textDecoration: "none" }}>
          {post.tag ?? "Blog"}
        </Link>
        <h1 style={{ fontSize: "clamp(1.9rem,3.4vw,2.6rem)", lineHeight: 1.15, margin: "10px 0 12px" }}>{post.title}</h1>
        {post.excerpt && <p style={{ fontSize: "1.15rem", color: "var(--ink-2)", margin: 0 }}>{post.excerpt}</p>}
        <p style={{ color: "var(--ink-3)", fontSize: "13.5px", marginTop: "14px" }}>
          {post.author ? `${post.author} · ` : ""}{blogDate(post.published_at)} · {post.reading_minutes} min de lectura
        </p>
        {post.cover && (
          // eslint-disable-next-line @next/next/no-img-element -- imagen subida al blog, servida por la API.
          <img src={post.cover} alt="" style={{ width: "100%", aspectRatio: "16/9", objectFit: "cover", borderRadius: "14px", margin: "22px 0 6px" }} />
        )}
        {/* El HTML lo limpia la API al guardar (solo las etiquetas del editor). */}
        <div className="blog-article" style={{ marginTop: "26px" }} dangerouslySetInnerHTML={{ __html: post.body_html ?? "" }} />

        <aside style={{ marginTop: "40px", padding: "22px", borderRadius: "14px", background: "var(--sand)", border: "1px solid var(--line)", display: "flex", flexWrap: "wrap", gap: "14px", alignItems: "center", justifyContent: "space-between" }}>
          <div>
            <b style={{ display: "block", fontSize: "16px" }}>¿Quieres verlo funcionando en tu empresa?</b>
            <span style={{ color: "var(--ink-3)", fontSize: "14px" }}>Agenda una demo de 30 minutos con nuestro equipo.</span>
          </div>
          <Link className="btn btn-orange" href="/#solicitar-demo">Solicitar demo</Link>
        </aside>
      </article>

      {post.related && post.related.length > 0 && (
        <section className="sec" style={{ paddingTop: "40px" }}>
          <div className="wrap">
            <h2 style={{ fontSize: "1.4rem", marginBottom: "18px" }}>Sigue leyendo</h2>
            <div className="posts">
              {post.related.map((r, i) => <PostCard key={r.slug} post={r} index={i} date={blogDate(r.published_at)} />)}
            </div>
          </div>
        </section>
      )}
    </BlogChrome>
  );
}
