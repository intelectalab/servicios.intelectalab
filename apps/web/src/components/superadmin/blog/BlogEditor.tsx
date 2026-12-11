"use client";

import { useEffect, useRef, useState, type ReactNode } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { EditorContent, useEditor, useEditorState, type Editor } from "@tiptap/react";
import StarterKit from "@tiptap/starter-kit";
import Image from "@tiptap/extension-image";
import { Placeholder } from "@tiptap/extensions";
import {
  ArrowLeft, Bold, CalendarClock, Eye, EyeOff, Heading2, Heading3, ImagePlus, Italic, Link2, List, ListOrdered, Minus,
  Quote, Redo2, Save, Send, Trash2, Underline, Undo2, Upload, X, ExternalLink,
} from "lucide-react";
import { ApiError, apiFetch } from "@/lib/api";
import { dateTime } from "@/lib/crm";
import { Badge, Btn, Card, Field, INPUT, LoadError, Modal, PageHead, Screen, useToasts } from "@/components/ui/proto";
import { BLOG_STATES, type BlogPost } from "@/types/blog";
import "@/components/blog/blog-article.css";

type Form = { title: string; slug: string; excerpt: string; tag: string; author_name: string; cover_image: string | null; cover: string | null };

function firstError(err: unknown, fallback: string) {
  if (err instanceof ApiError) return (err.errors && Object.values(err.errors)[0]?.[0]) || err.message || fallback;
  return fallback;
}

async function uploadImage(file: File): Promise<{ name: string; url: string }> {
  const body = new FormData();
  body.set("image", file);
  return apiFetch("/v1/superadmin/blog/images", { method: "POST", body });
}

function B({ on, title, onClick, disabled, children }: { on?: boolean; title: string; onClick: () => void; disabled?: boolean; children: ReactNode }) {
  return (
    <button
      type="button" title={title} aria-label={title} aria-pressed={on} disabled={disabled}
      onMouseDown={(e) => e.preventDefault()} onClick={onClick}
      className={`grid h-8 w-8 place-items-center rounded-md transition-colors disabled:opacity-40 ${on ? "bg-[var(--p-brand-soft)] text-[color:var(--p-brand-text)]" : "hover:bg-[var(--app-hover,#f1f5f9)]"}`}
    >
      {children}
    </button>
  );
}

/** Barra de botones del editor (estilo Word): cada botón muestra si está activo. */
export function Toolbar({ editor, onImage, busy }: { editor: Editor; onImage?: () => void; busy: boolean }) {
  const state = useEditorState({
    editor,
    selector: ({ editor: e }) => ({
      bold: e.isActive("bold"), italic: e.isActive("italic"), underline: e.isActive("underline"),
      h2: e.isActive("heading", { level: 2 }), h3: e.isActive("heading", { level: 3 }),
      bullet: e.isActive("bulletList"), ordered: e.isActive("orderedList"), quote: e.isActive("blockquote"), link: e.isActive("link"),
      undo: e.can().undo(), redo: e.can().redo(),
    }),
  });
  function link() {
    const prev = editor.getAttributes("link").href as string | undefined;
    const url = window.prompt("Dirección del enlace (https://…). Déjalo vacío para quitarlo.", prev ?? "https://");
    if (url === null) return;
    if (url.trim() === "" ) editor.chain().focus().extendMarkRange("link").unsetLink().run();
    else editor.chain().focus().extendMarkRange("link").setLink({ href: url.trim() }).run();
  }
  return (
    <div role="toolbar" aria-label="Formato del texto" className="sticky top-0 z-10 flex flex-wrap items-center gap-0.5 border-b border-[color:var(--app-border)] bg-[var(--app-surface,#fff)] px-2 py-1.5">
      <B title="Negrita" on={state.bold} onClick={() => editor.chain().focus().toggleBold().run()}><Bold size={16} /></B>
      <B title="Cursiva" on={state.italic} onClick={() => editor.chain().focus().toggleItalic().run()}><Italic size={16} /></B>
      <B title="Subrayado" on={state.underline} onClick={() => editor.chain().focus().toggleUnderline().run()}><Underline size={16} /></B>
      <span className="mx-1 h-5 w-px bg-[var(--app-border)]" />
      <B title="Subtítulo" on={state.h2} onClick={() => editor.chain().focus().toggleHeading({ level: 2 }).run()}><Heading2 size={16} /></B>
      <B title="Subtítulo menor" on={state.h3} onClick={() => editor.chain().focus().toggleHeading({ level: 3 }).run()}><Heading3 size={16} /></B>
      <span className="mx-1 h-5 w-px bg-[var(--app-border)]" />
      <B title="Lista" on={state.bullet} onClick={() => editor.chain().focus().toggleBulletList().run()}><List size={16} /></B>
      <B title="Lista numerada" on={state.ordered} onClick={() => editor.chain().focus().toggleOrderedList().run()}><ListOrdered size={16} /></B>
      <B title="Cita" on={state.quote} onClick={() => editor.chain().focus().toggleBlockquote().run()}><Quote size={16} /></B>
      <B title="Enlace" on={state.link} onClick={link}><Link2 size={16} /></B>
      {onImage && <B title="Imagen" onClick={onImage} disabled={busy}><ImagePlus size={16} /></B>}
      <B title="Separador" onClick={() => editor.chain().focus().setHorizontalRule().run()}><Minus size={16} /></B>
      <span className="mx-1 h-5 w-px bg-[var(--app-border)]" />
      <B title="Deshacer" disabled={!state.undo} onClick={() => editor.chain().focus().undo().run()}><Undo2 size={16} /></B>
      <B title="Rehacer" disabled={!state.redo} onClick={() => editor.chain().focus().redo().run()}><Redo2 size={16} /></B>
    </div>
  );
}

export function BlogEditor({ id }: { id: string }) {
  const router = useRouter();
  const { toast, toasts } = useToasts();
  const [post, setPost] = useState<BlogPost | null>(null);
  const [error, setError] = useState(false);
  const [form, setForm] = useState<Form | null>(null);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [dirty, setDirty] = useState(false);
  const [busy, setBusy] = useState<string | null>(null);
  const [preview, setPreview] = useState(false);
  const [schedule, setSchedule] = useState<string | null>(null);
  const [confirmDelete, setConfirmDelete] = useState(false);
  const coverInput = useRef<HTMLInputElement>(null);
  const bodyImageInput = useRef<HTMLInputElement>(null);

  const editor = useEditor({
    immediatelyRender: false,
    extensions: [
      StarterKit.configure({ heading: { levels: [2, 3] }, link: { openOnClick: false, autolink: true, HTMLAttributes: { rel: "noopener noreferrer nofollow" } } }),
      Image.configure({ inline: false }),
      Placeholder.configure({ placeholder: "Escribe aquí el artículo. Usa los botones de arriba para dar formato." }),
    ],
    editorProps: { attributes: { class: "blog-article min-h-[420px] px-6 py-5 outline-none", "aria-label": "Texto del artículo" } },
    onUpdate: () => setDirty(true),
  });

  useEffect(() => {
    let cancelled = false;
    async function load() {
      try {
        const data = await apiFetch<BlogPost>(`/v1/superadmin/blog/posts/${id}`);
        if (cancelled) return;
        setPost(data);
        setForm({ title: data.title, slug: data.slug, excerpt: data.excerpt, tag: data.tag ?? "", author_name: data.author_name ?? "", cover_image: data.cover_image, cover: data.cover });
      } catch {
        if (!cancelled) setError(true);
      }
    }
    void load();
    return () => { cancelled = true; };
  }, [id]);

  // El texto entra al editor cuando ambos están listos (el editor se crea en el navegador).
  const loadedBody = useRef(false);
  useEffect(() => {
    if (editor && post && !loadedBody.current) {
      loadedBody.current = true;
      editor.commands.setContent(post.body_html || "", { emitUpdate: false });
    }
  }, [editor, post]);

  // Cambios sin guardar: el navegador avisa antes de salir.
  useEffect(() => {
    if (!dirty) return;
    const warn = (e: BeforeUnloadEvent) => { e.preventDefault(); };
    window.addEventListener("beforeunload", warn);
    return () => window.removeEventListener("beforeunload", warn);
  }, [dirty]);

  if (error) return <Screen><PageHead title="Artículo del blog" /><Card><LoadError text="No se pudo cargar el artículo." onRetry={() => router.refresh()} /></Card></Screen>;
  if (!post || !form || !editor) return <Screen><PageHead title="Artículo del blog" /><Card><div className="app-muted h-40 animate-pulse" /></Card></Screen>;

  const set = (key: keyof Form) => (e: { target: { value: string } }) => { setForm({ ...form, [key]: e.target.value }); setDirty(true); };

  async function save(quiet = false): Promise<BlogPost | null> {
    setErrors({});
    setBusy("save");
    try {
      const saved = await apiFetch<BlogPost>(`/v1/superadmin/blog/posts/${id}`, {
        method: "PUT",
        body: JSON.stringify({ ...form, slug: form!.slug.trim() || null, body_html: editor!.getHTML(), lock_version: post!.lock_version }),
      });
      setPost(saved);
      setForm((f) => (f ? { ...f, slug: saved.slug } : f));
      // Lo que se guardó es lo limpio: el editor muestra eso.
      editor!.commands.setContent(saved.body_html || "", { emitUpdate: false });
      setDirty(false);
      if (!quiet) toast("Artículo guardado");
      return saved;
    } catch (err) {
      if (err instanceof ApiError && err.errors) setErrors(Object.fromEntries(Object.entries(err.errors).map(([k, v]) => [k, v[0]])));
      toast(firstError(err, "No se pudo guardar el artículo."), "danger");
      return null;
    } finally {
      setBusy(null);
    }
  }

  async function publish(at: string | null) {
    const saved = await save(true);
    if (!saved) return;
    setBusy("publish");
    try {
      const done = await apiFetch<BlogPost>(`/v1/superadmin/blog/posts/${id}/publish`, {
        method: "POST", body: JSON.stringify(at ? { published_at: new Date(at).toISOString() } : {}),
      });
      setPost(done);
      setSchedule(null);
      toast(done.status === "SCHEDULED" ? `Programado para el ${dateTime(done.published_at!)}` : "Artículo publicado");
    } catch (err) {
      toast(firstError(err, "No se pudo publicar."), "danger");
    } finally {
      setBusy(null);
    }
  }

  async function unpublish() {
    setBusy("unpublish");
    try {
      setPost(await apiFetch<BlogPost>(`/v1/superadmin/blog/posts/${id}/unpublish`, { method: "POST" }));
      toast("Artículo despublicado: ya no se ve en la web");
    } catch (err) {
      toast(firstError(err, "No se pudo despublicar."), "danger");
    } finally {
      setBusy(null);
    }
  }

  async function remove() {
    setBusy("delete");
    try {
      await apiFetch(`/v1/superadmin/blog/posts/${id}`, { method: "DELETE" });
      setDirty(false);
      router.push("/superadmin/blog");
    } catch (err) {
      toast(firstError(err, "No se pudo borrar."), "danger");
      setBusy(null);
    }
  }

  async function onCover(file: File | undefined) {
    if (!file) return;
    setBusy("cover");
    try {
      const img = await uploadImage(file);
      setForm({ ...form!, cover_image: img.name, cover: img.url });
      setDirty(true);
    } catch (err) {
      toast(firstError(err, "No se pudo subir la portada."), "danger");
    } finally {
      setBusy(null);
      if (coverInput.current) coverInput.current.value = "";
    }
  }

  async function onBodyImage(file: File | undefined) {
    if (!file) return;
    setBusy("image");
    try {
      const img = await uploadImage(file);
      const alt = window.prompt("Describe la imagen en pocas palabras (para quien no la ve):", "") ?? "";
      editor!.chain().focus().setImage({ src: img.url, alt }).run();
    } catch (err) {
      toast(firstError(err, "No se pudo subir la imagen."), "danger");
    } finally {
      setBusy(null);
      if (bodyImageInput.current) bodyImageInput.current.value = "";
    }
  }

  const [stateLabel, stateTone] = BLOG_STATES[post.status];

  return (
    <Screen>
      <PageHead
        title={form.title || "Artículo del blog"}
        sub={
          <span className="inline-flex flex-wrap items-center gap-2">
            <Link href="/superadmin/blog" className="inline-flex items-center gap-1 hover:underline"><ArrowLeft size={14} /> Blog</Link>
            <Badge tone={stateTone}>{stateLabel}</Badge>
            {post.status !== "DRAFT" && post.published_at && <span>{post.status === "SCHEDULED" ? "Se publica el" : "Publicado el"} {dateTime(post.published_at)}</span>}
            {dirty && <span className="text-[color:var(--p-warning-text)]">· Cambios sin guardar</span>}
          </span>
        }
        actions={
          <>
            <Btn variant="ghost" onClick={() => setPreview(true)}><Eye size={15} /> Vista previa</Btn>
            {post.status === "PUBLISHED" && (
              <a href={`/blog/${post.slug}`} target="_blank" rel="noopener noreferrer" className="inline-flex h-9 items-center gap-1.5 rounded-lg px-3 text-[13px] font-medium hover:bg-[var(--app-hover,#f1f5f9)]">
                <ExternalLink size={15} /> Ver en la web
              </a>
            )}
            <Btn variant="secondary" onClick={() => save()} disabled={busy !== null}><Save size={15} /> {busy === "save" ? "Guardando…" : "Guardar"}</Btn>
            {post.status === "DRAFT" ? (
              <>
                <Btn variant="secondary" onClick={() => setSchedule("")} disabled={busy !== null}><CalendarClock size={15} /> Programar</Btn>
                <Btn onClick={() => publish(null)} disabled={busy !== null}><Send size={15} /> Publicar ahora</Btn>
              </>
            ) : (
              <Btn variant="secondary" onClick={unpublish} disabled={busy !== null}><EyeOff size={15} /> Despublicar</Btn>
            )}
          </>
        }
      />

      <div className="grid gap-[18px] lg:grid-cols-[minmax(0,1fr)_320px]">
        <div className="min-w-0">
          <Card flush>
            <div className="px-6 pt-5">
              <input
                className="w-full bg-transparent text-[26px] font-bold leading-tight tracking-[-0.01em] outline-none placeholder:text-[#9ca3af]"
                value={form.title} onChange={set("title")} placeholder="Título del artículo" maxLength={160} aria-label="Título del artículo"
              />
              {errors.title && <small className="text-xs text-[color:var(--p-danger-text)]">{errors.title}</small>}
            </div>
            <div className="mt-3">
              <Toolbar editor={editor} onImage={() => bodyImageInput.current?.click()} busy={busy === "image"} />
              <EditorContent editor={editor} />
            </div>
            <input ref={bodyImageInput} type="file" accept="image/jpeg,image/png,image/webp" className="hidden" onChange={(e) => onBodyImage(e.target.files?.[0])} />
          </Card>
        </div>

        <div className="min-w-0">
          <Card title="Datos del artículo">
            <div className="grid gap-3 pb-4">
              <Field label="Resumen" hint={`Se ve en la tarjeta de la landing y al compartir. ${form.excerpt.length}/300`} error={errors.excerpt}>
                <textarea className={`${INPUT} min-h-[90px]`} value={form.excerpt} onChange={set("excerpt")} maxLength={300} />
              </Field>
              <Field label="Etiqueta" hint="Por ejemplo: Inventario, Operaciones, Tesorería." error={errors.tag}>
                <input className={INPUT} value={form.tag} onChange={set("tag")} maxLength={40} list="blog-tags" />
              </Field>
              <datalist id="blog-tags">{["Inventario", "Operaciones", "Tesorería", "Facturación", "SUNAT", "Contabilidad", "Gestión"].map((t) => <option key={t} value={t} />)}</datalist>
              <Field label="Autor" error={errors.author_name}>
                <input className={INPUT} value={form.author_name} onChange={set("author_name")} maxLength={120} placeholder="Equipo IntelectaERP" />
              </Field>
              <Field label="Enlace" hint={`intelectaerp.com/blog/${form.slug || "…"}`} error={errors.slug}>
                <input className={INPUT} value={form.slug} onChange={set("slug")} maxLength={120} />
              </Field>
              <div>
                <span className="mb-1.5 block text-[12.5px] font-medium">Portada</span>
                {form.cover ? (
                  <div className="relative overflow-hidden rounded-lg border border-[color:var(--app-border)]">
                    {/* eslint-disable-next-line @next/next/no-img-element -- imagen subida al blog, servida por la API. */}
                    <img src={form.cover} alt="Portada del artículo" className="aspect-[16/9] w-full object-cover" />
                    <button type="button" aria-label="Quitar portada" onClick={() => { setForm({ ...form, cover_image: null, cover: null }); setDirty(true); }}
                      className="absolute right-2 top-2 grid h-7 w-7 place-items-center rounded-full bg-black/60 text-white hover:bg-black/80"><X size={14} /></button>
                  </div>
                ) : (
                  <button type="button" onClick={() => coverInput.current?.click()} disabled={busy === "cover"}
                    className="grid aspect-[16/9] w-full place-items-center rounded-lg border border-dashed border-[color:var(--app-border)] text-[13px] text-[color:var(--app-muted)] hover:bg-[var(--app-hover,#f8fafc)]">
                    <span className="inline-flex items-center gap-2"><Upload size={16} /> {busy === "cover" ? "Subiendo…" : "Subir portada (JPG, PNG o WebP)"}</span>
                  </button>
                )}
                <input ref={coverInput} type="file" accept="image/jpeg,image/png,image/webp" className="hidden" onChange={(e) => onCover(e.target.files?.[0])} />
              </div>
              <p className="app-muted text-xs">Lectura estimada: {post.reading_minutes} min · Editado el {dateTime(post.updated_at)}</p>
            </div>
          </Card>
          {post.status === "DRAFT" && (
            <Btn variant="ghost" onClick={() => setConfirmDelete(true)} disabled={busy !== null}><Trash2 size={15} /> Borrar borrador</Btn>
          )}
        </div>
      </div>

      {preview && (
        <Modal title="Vista previa" size="lg" onClose={() => setPreview(false)} footer={<Btn variant="ghost" onClick={() => setPreview(false)}>Cerrar</Btn>}>
          <article className="mx-auto max-w-[720px]">
            {form.tag && <span className="text-xs font-semibold uppercase tracking-wide text-[color:var(--p-brand-text)]">{form.tag}</span>}
            <h1 className="mt-1 text-[30px] font-bold leading-tight">{form.title}</h1>
            {form.excerpt && <p className="app-muted mt-2 text-[17px]">{form.excerpt}</p>}
            {/* eslint-disable-next-line @next/next/no-img-element -- imagen subida al blog. */}
            {form.cover && <img src={form.cover} alt="" className="mt-5 aspect-[16/9] w-full rounded-xl object-cover" />}
            <div className="blog-article mt-6" dangerouslySetInnerHTML={{ __html: editor.getHTML() }} />
            <p className="app-muted mt-6 text-xs">La vista previa muestra el texto tal como está en el editor; al guardar se limpia lo que no es del editor.</p>
          </article>
        </Modal>
      )}

      {schedule !== null && (
        <Modal title="Programar publicación" size="sm" onClose={() => setSchedule(null)}
          footer={<><Btn variant="ghost" onClick={() => setSchedule(null)}>Cancelar</Btn><Btn onClick={() => publish(schedule)} disabled={!schedule || busy !== null}><CalendarClock size={15} /> Programar</Btn></>}>
          <Field label="Fecha y hora de publicación (hora de Lima)" hint="El artículo aparece en la web desde ese momento (una fecha pasada lo publica ya).">
            <input type="datetime-local" className={INPUT} value={schedule} onChange={(e) => setSchedule(e.target.value)} />
          </Field>
        </Modal>
      )}

      {confirmDelete && (
        <Modal title="Borrar borrador" size="sm" onClose={() => setConfirmDelete(false)}
          footer={<><Btn variant="ghost" onClick={() => setConfirmDelete(false)}>Cancelar</Btn><Btn variant="danger" onClick={remove} disabled={busy !== null}><Trash2 size={15} /> Borrar</Btn></>}>
          <p>Se borra «{form.title}» y no se puede recuperar. Las imágenes subidas quedan en el servidor.</p>
        </Modal>
      )}
      {toasts}
    </Screen>
  );
}
