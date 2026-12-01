import type { Metadata } from "next";
import { BlogChrome } from "@/components/blog/BlogChrome";
import { NewsletterUnsubscribe } from "@/components/blog/NewsletterUnsubscribe";

export const metadata: Metadata = { title: "Darse de baja del boletín · IntelectaERP", robots: { index: false } };

/** Enlace de baja de cada boletín (/blog/baja?token=…). */
export default async function NewsletterUnsubscribePage({ searchParams }: { searchParams: Promise<{ token?: string }> }) {
  const { token } = await searchParams;
  return (
    <BlogChrome>
      <section className="sec">
        <div className="wrap" style={{ maxWidth: "560px" }}>
          <h1 style={{ fontSize: "1.7rem" }}>Boletín de IntelectaERP</h1>
          <NewsletterUnsubscribe token={token ?? ""} />
        </div>
      </section>
    </BlogChrome>
  );
}
