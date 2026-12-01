"use client";

import { useEffect, useState } from "react";
import { apiFetch } from "@/lib/api";
import type { PublicBlogList, PublicBlogPost } from "@/types/blog";

const COVERS = ["c1", "c2", "c3"];
const fmt = (iso: string) => new Intl.DateTimeFormat("es-PE", { month: "short", year: "numeric", timeZone: "America/Lima" }).format(new Date(iso));

/** Los 3 últimos artículos publicados del blog (los escribe el superadmin en la consola). */
export function LandingBlogPosts() {
  const [posts, setPosts] = useState<PublicBlogPost[] | null>(null);

  useEffect(() => {
    let cancelled = false;
    apiFetch<PublicBlogList>("/v1/public/blog?limit=3")
      .then((res) => { if (!cancelled) setPosts(res.data); })
      .catch(() => { if (!cancelled) setPosts([]); });
    return () => { cancelled = true; };
  }, []);

  if (posts === null) return <div className="posts" aria-busy="true" />;
  if (posts.length === 0) {
    return <p style={{ color: "var(--ink-3)", margin: "4px 0 0" }}>Pronto publicaremos los primeros artículos. Suscríbete al boletín para recibirlos.</p>;
  }
  return (
    <div className="posts">
      {posts.map((post, i) => {
        const initials = (post.tag ?? post.title).split(" ").filter(Boolean).slice(0, 2).map((w) => w[0]).join("").toUpperCase();
        return (
          <a key={post.slug} className="post" href={`/blog/${post.slug}`}>
            <div className={`post-cover ${COVERS[i % 3]}`} style={post.cover ? { backgroundImage: `url(${post.cover})`, backgroundSize: "cover", backgroundPosition: "center" } : undefined}>
              {post.tag && <span className="tag">{post.tag}</span>}
              {!post.cover && <span className="big">{initials}</span>}
            </div>
            <div className="post-b">
              <h3>{post.title}</h3>
              <p>{post.excerpt}</p>
              <div className="post-m"><span>{post.reading_minutes} min de lectura · {fmt(post.published_at)}</span><b>Leer <span className="ms">arrow_forward</span></b></div>
            </div>
          </a>
        );
      })}
    </div>
  );
}
