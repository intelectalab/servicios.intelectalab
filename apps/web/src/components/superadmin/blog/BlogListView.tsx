"use client";

import { useEffect, useMemo, useState } from "react";
import { useRouter } from "next/navigation";
import { ExternalLink, FileText, Mail, Newspaper, Plus, Send } from "lucide-react";
import { apiFetch } from "@/lib/api";
import { dateTime } from "@/lib/crm";
import type { ExportColumn } from "@/lib/export-table";
import { Badge, Btn, Card, Kpi, Kpis, LoadError, Notice, PageHead, Screen, SearchInput, Tabs, useToasts } from "@/components/ui/proto";
import { ClientTable, type ClientColumn } from "@/components/superadmin/ClientTable";
import { BLOG_STATES, type BlogPostRow, type NewsletterSubscriber } from "@/types/blog";

type Tab = "posts" | "subscribers";

/** Consola → Blog: artículos de la landing (borradores, programados y publicados) y suscriptores del boletín. */
export function BlogListView() {
  const router = useRouter();
  const { toast, toasts } = useToasts();
  const [tab, setTab] = useState<Tab>("posts");
  const [posts, setPosts] = useState<BlogPostRow[] | null>(null);
  const [subs, setSubs] = useState<{ data: NewsletterSubscriber[]; active: number } | null>(null);
  const [error, setError] = useState(false);
  const [search, setSearch] = useState("");
  const [creating, setCreating] = useState(false);
  const [reload, setReload] = useState(0);

  useEffect(() => {
    let cancelled = false;
    async function load() {
      setError(false);
      try {
        const [p, s] = await Promise.all([
          apiFetch<{ data: BlogPostRow[] }>("/v1/superadmin/blog/posts"),
          apiFetch<{ data: NewsletterSubscriber[]; active: number }>("/v1/superadmin/blog/subscribers"),
        ]);
        if (!cancelled) {
          setPosts(p.data);
          setSubs(s);
        }
      } catch {
        if (!cancelled) setError(true);
      }
    }
    void load();
    return () => { cancelled = true; };
  }, [reload]);

  const filtered = useMemo(() => {
    const q = search.trim().toLowerCase();
    return (posts ?? []).filter((p) => !q || `${p.title} ${p.tag ?? ""} ${p.excerpt}`.toLowerCase().includes(q));
  }, [posts, search]);

  const count = (status: BlogPostRow["status"]) => (posts ?? []).filter((p) => p.status === status).length;

  async function create() {
    setCreating(true);
    try {
      const post = await apiFetch<BlogPostRow>("/v1/superadmin/blog/posts", { method: "POST", body: JSON.stringify({ title: "Artículo sin título" }) });
      router.push(`/superadmin/blog/${post.id}`);
    } catch {
      toast("No se pudo crear el artículo.", "danger");
      setCreating(false);
    }
  }

  const cols: ClientColumn<BlogPostRow>[] = [
    {
      label: "Artículo",
      sortValue: (p) => p.title,
      render: (p) => (
        <div className="min-w-[220px]">
          <strong className="font-semibold">{p.title}</strong>
          <small className="app-muted block max-w-[52ch] truncate text-xs">{p.excerpt || "Sin resumen"}</small>
        </div>
      ),
    },
    { label: "Etiqueta", sortValue: (p) => p.tag ?? "", render: (p) => p.tag ?? "—" },
    { label: "Estado", sortValue: (p) => p.status, render: (p) => <Badge tone={BLOG_STATES[p.status][1]}>{BLOG_STATES[p.status][0]}</Badge> },
    { label: "Publicación", sortValue: (p) => p.published_at ?? "", render: (p) => (p.published_at && p.status !== "DRAFT" ? dateTime(p.published_at) : "—") },
    { label: "Lectura", sortValue: (p) => p.reading_minutes, render: (p) => `${p.reading_minutes} min` },
    { label: "Editado", sortValue: (p) => p.updated_at, render: (p) => dateTime(p.updated_at) },
    {
      label: "",
      render: (p) => (p.status === "PUBLISHED" ? (
        <a href={`/blog/${p.slug}`} target="_blank" rel="noopener noreferrer" onClick={(e) => e.stopPropagation()} className="inline-flex items-center gap-1 text-xs font-medium text-[color:var(--p-brand-text)] hover:underline">
          Ver en la web <ExternalLink size={12} />
        </a>
      ) : null),
    },
  ];
  const exportCols: ExportColumn<BlogPostRow>[] = [
    { label: "Título", value: (p) => p.title, width: 44 },
    { label: "Etiqueta", value: (p) => p.tag ?? "", width: 16 },
    { label: "Estado", value: (p) => BLOG_STATES[p.status][0], width: 14, kind: "center" },
    { label: "Publicación", value: (p) => (p.published_at && p.status !== "DRAFT" ? dateTime(p.published_at) : ""), width: 20, kind: "center" },
    { label: "Enlace", value: (p) => `/blog/${p.slug}`, width: 50 },
  ];

  const subCols: ClientColumn<NewsletterSubscriber>[] = [
    { label: "Correo", sortValue: (s) => s.email, render: (s) => <strong className="font-semibold">{s.email}</strong> },
    { label: "Aceptó el", sortValue: (s) => s.consent_at, render: (s) => dateTime(s.consent_at) },
    { label: "Estado", sortValue: (s) => (s.unsubscribed_at ? 1 : 0), render: (s) => (s.unsubscribed_at ? <Badge tone="muted">Se dio de baja</Badge> : <Badge tone="success">Suscrito</Badge>) },
    { label: "Baja", sortValue: (s) => s.unsubscribed_at ?? "", render: (s) => (s.unsubscribed_at ? dateTime(s.unsubscribed_at) : "—") },
  ];
  const subExport: ExportColumn<NewsletterSubscriber>[] = [
    { label: "Correo", value: (s) => s.email, width: 36 },
    { label: "Aceptó el", value: (s) => dateTime(s.consent_at), width: 20, kind: "center" },
    { label: "Estado", value: (s) => (s.unsubscribed_at ? "Se dio de baja" : "Suscrito"), width: 16, kind: "center" },
    { label: "Baja", value: (s) => (s.unsubscribed_at ? dateTime(s.unsubscribed_at) : ""), width: 20, kind: "center" },
  ];

  return (
    <Screen>
      <PageHead
        title="Blog"
        sub="Artículos de la landing (los 3 últimos publicados se ven en la portada) y suscriptores del boletín."
        actions={<Btn onClick={create} disabled={creating}><Plus size={16} /> Nuevo artículo</Btn>}
      />
      <Kpis>
        <Kpi label="Publicados" value={posts ? String(count("PUBLISHED")) : "—"} icon={<Newspaper size={22} />} />
        <Kpi label="Programados" value={posts ? String(count("SCHEDULED")) : "—"} icon={<Send size={22} />} />
        <Kpi label="Borradores" value={posts ? String(count("DRAFT")) : "—"} icon={<FileText size={22} />} />
        <Kpi label="Suscriptores activos" value={subs ? String(subs.active) : "—"} icon={<Mail size={22} />} />
      </Kpis>
      <Tabs
        value={tab}
        onChange={(v) => setTab(v as Tab)}
        tabs={[
          ["posts", "Artículos", posts?.length ?? null],
          ["subscribers", "Suscriptores del boletín", subs?.data.length ?? null],
        ]}
      />
      {error ? (
        <Card><LoadError text="No se pudo cargar el blog." onRetry={() => setReload((n) => n + 1)} /></Card>
      ) : tab === "posts" ? (
        <>
          <div className="mb-3 flex flex-wrap items-center gap-2">
            <SearchInput value={search} onChange={setSearch} placeholder="Buscar por título, etiqueta o resumen" />
          </div>
          <Card flush>
            <ClientTable
              table="blog_posts" title="Artículos del blog" file="blog-articulos" cols={cols} rows={filtered} rowKey={(p) => p.id}
              exportCols={exportCols} empty="No hay artículos con este filtro." toast={toast} loading={!posts}
              onRowClick={(p) => router.push(`/superadmin/blog/${p.id}`)}
            />
          </Card>
        </>
      ) : (
        <>
          <Notice>El envío del boletín se activa cuando el correo de la plataforma vuelva a funcionar. Mientras tanto, puedes exportar la lista.</Notice>
          <Card flush>
            <ClientTable
              table="newsletter_subscribers" title="Suscriptores del boletín" file="boletin-suscriptores" cols={subCols} rows={subs?.data ?? []}
              rowKey={(s) => s.email} exportCols={subExport} empty="Aún no hay suscriptores." toast={toast} loading={!subs}
            />
          </Card>
        </>
      )}
      {toasts}
    </Screen>
  );
}
