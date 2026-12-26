"use client";

import { useEffect, useState } from "react";
import { apiFetch } from "@/lib/api";
import type { PublicBlogList, PublicBlogPost } from "@/types/blog";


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

  if (posts === null) return <div className="lp-posts" aria-busy="true" />;
  if (posts.length === 0) return <p>Pronto publicaremos los primeros artículos. Suscríbase al boletín para recibirlos.</p>;
  return (
    <div className="lp-posts">
      {posts.map((post) => (
        <a key={post.slug} href={`/blog/${post.slug}`}>
          <b>{post.title}</b>
          <small>{post.excerpt}</small>
        </a>
      ))}
    </div>
  );
}
