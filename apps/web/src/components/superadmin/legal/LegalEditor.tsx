"use client";

import { useEffect, useRef, useState } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { EditorContent, useEditor } from "@tiptap/react";
import StarterKit from "@tiptap/starter-kit";
import { Placeholder } from "@tiptap/extensions";
import { ArrowLeft, Eye, Lock, Save, Send, Trash2 } from "lucide-react";
import { ApiError, apiFetch } from "@/lib/api";
import { dateTime } from "@/lib/crm";
import { Badge, Btn, Card, Field, INPUT, LoadError, Modal, Notice, PageHead, Screen, useToasts } from "@/components/ui/proto";
import { Toolbar } from "@/components/superadmin/blog/BlogEditor";
import { LEGAL_STATES, type LegalVersion } from "@/types/legal";
import "@/components/blog/blog-article.css";

function firstError(err: unknown, fallback: string) {
  if (err instanceof ApiError) return (err.errors && Object.values(err.errors)[0]?.[0]) || err.message || fallback;
  return fallback;
}

/**
 * Una versión de un documento legal. El borrador se edita (mismo editor que el blog, sin imágenes)
 * y se publica; una versión publicada o reemplazada solo se lee: su texto ya no cambia.
 */
export function LegalEditor({ id }: { id: string }) {
  const router = useRouter();
  const { toast, toasts } = useToasts();
  const [doc, setDoc] = useState<LegalVersion | null>(null);
  const [error, setError] = useState(false);
  const [title, setTitle] = useState("");
  const [summary, setSummary] = useState("");
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [dirty, setDirty] = useState(false);
  const [busy, setBusy] = useState<string | null>(null);
  const [confirmPublish, setConfirmPublish] = useState(false);
  const [reviewed, setReviewed] = useState(false);
  const [confirmDelete, setConfirmDelete] = useState(false);
  const [preview, setPreview] = useState(false);

  const editable = doc?.status === "DRAFT";
  const editor = useEditor({
    immediatelyRender: false,
    extensions: [
      StarterKit.configure({ heading: { levels: [2, 3] }, link: { openOnClick: false, autolink: true, HTMLAttributes: { rel: "noopener noreferrer" } } }),
      Placeholder.configure({ placeholder: "Escribe aquí el texto del documento. Usa los botones de arriba para los títulos y las listas." }),
    ],
    editorProps: { attributes: { class: "blog-article min-h-[480px] px-6 py-5 outline-none", "aria-label": "Texto del documento" } },
    onUpdate: () => setDirty(true),
  });

  useEffect(() => {
    let cancelled = false;
    apiFetch<LegalVersion>(`/v1/superadmin/legal/versions/${id}`)
      .then((d) => { if (!cancelled) { setDoc(d); setTitle(d.title); setSummary(d.change_summary ?? ""); } })
      .catch(() => { if (!cancelled) setError(true); });
    return () => { cancelled = true; };
  }, [id]);

  const loaded = useRef(false);
  useEffect(() => {
    if (editor && doc && !loaded.current) {
      loaded.current = true;
      editor.commands.setContent(doc.body_html || "", { emitUpdate: false });
    }
    // Sin avisar de un cambio: abrir o publicar no es editar (si no, saldría «Cambios sin guardar»).
    if (editor && doc) editor.setEditable(doc.status === "DRAFT", false);
  }, [editor, doc]);

  useEffect(() => {
    if (!dirty) return;
    const warn = (e: BeforeUnloadEvent) => { e.preventDefault(); };
    window.addEventListener("beforeunload", warn);
    return () => window.removeEventListener("beforeunload", warn);
  }, [dirty]);

  if (error) return <Screen><PageHead title="Documento legal" /><Card><LoadError text="No se pudo cargar la versión." onRetry={() => router.refresh()} /></Card></Screen>;
  if (!doc || !editor) return <Screen><PageHead title="Documento legal" /><Card><div className="app-muted h-40 animate-pulse" /></Card></Screen>;

  const back = `/superadmin/legal?doc=${doc.page}`;

  async function save(quiet = false): Promise<LegalVersion | null> {
    setErrors({});
    setBusy("save");
    try {
      const saved = await apiFetch<LegalVersion>(`/v1/superadmin/legal/versions/${id}`, {
        method: "PUT",
        body: JSON.stringify({ title, change_summary: summary, body_html: editor!.getHTML(), lock_version: doc!.lock_version }),
      });
      setDoc(saved);
      editor!.commands.setContent(saved.body_html || "", { emitUpdate: false });
      setDirty(false);
      if (!quiet) toast("Borrador guardado");
      return saved;
    } catch (err) {
      if (err instanceof ApiError && err.errors) setErrors(Object.fromEntries(Object.entries(err.errors).map(([k, v]) => [k, v[0]])));
      toast(firstError(err, "No se pudo guardar el borrador."), "danger");
      return null;
    } finally {
      setBusy(null);
    }
  }

  async function publish() {
    const saved = await save(true);
    if (!saved) return;
    setBusy("publish");
    try {
      const done = await apiFetch<LegalVersion>(`/v1/superadmin/legal/versions/${id}/publish`, { method: "POST", body: JSON.stringify({ legal_reviewed: reviewed }) });
      setDoc(done);
      setConfirmPublish(false);
      toast(`Versión ${done.version} publicada: es la que se ve en la página desde ahora`);
    } catch (err) {
      if (err instanceof ApiError && err.errors) setErrors(Object.fromEntries(Object.entries(err.errors).map(([k, v]) => [k, v[0]])));
      setConfirmPublish(false);
      toast(firstError(err, "No se pudo publicar."), "danger");
    } finally {
      setBusy(null);
    }
  }

  async function remove() {
    setBusy("delete");
    try {
      await apiFetch(`/v1/superadmin/legal/versions/${id}`, { method: "DELETE" });
      setDirty(false);
      router.push(back);
    } catch (err) {
      toast(firstError(err, "No se pudo borrar."), "danger");
      setBusy(null);
    }
  }

  const [stateLabel, stateTone] = LEGAL_STATES[doc.status];

  return (
    <Screen>
      <PageHead
        title={`${doc.name} · versión ${doc.version}`}
        sub={
          <span className="inline-flex flex-wrap items-center gap-2">
            <Link href={back} className="inline-flex items-center gap-1 hover:underline"><ArrowLeft size={14} /> Documentos legales</Link>
            <Badge tone={stateTone}>{stateLabel}</Badge>
            {doc.status !== "DRAFT" && (doc.legal_reviewed ? <Badge tone="success">Revisión legal hecha</Badge> : <Badge tone="warning">Sin revisión legal</Badge>)}
            {dirty && <span className="text-[color:var(--p-warning-text)]">· Cambios sin guardar</span>}
          </span>
        }
        actions={editable ? (
          <>
            <Btn variant="ghost" onClick={() => setPreview(true)}><Eye size={15} /> Vista previa</Btn>
            <Btn variant="secondary" onClick={() => save()} disabled={busy !== null}><Save size={15} /> {busy === "save" ? "Guardando…" : "Guardar"}</Btn>
            <Btn onClick={() => { setReviewed(false); setConfirmPublish(true); }} disabled={busy !== null}><Send size={15} /> Publicar</Btn>
          </>
        ) : undefined}
      />

      {!editable && (
        <Notice>
          <span className="inline-flex items-center gap-1.5"><Lock size={14} /> Versión {doc.status === "PUBLISHED" ? "vigente" : "reemplazada"}: su texto no se cambia. Para cambiarlo, crea una versión nueva desde el listado.</span>
        </Notice>
      )}

      <div className="grid gap-[18px] lg:grid-cols-[minmax(0,1fr)_320px]">
        <div className="min-w-0">
          <Card flush>
            <div className="px-6 pt-5">
              <input
                className="w-full bg-transparent text-[26px] font-bold leading-tight tracking-[-0.01em] outline-none placeholder:text-[#9ca3af]"
                value={title} onChange={(e) => { setTitle(e.target.value); setDirty(true); }} readOnly={!editable}
                placeholder="Título del documento" maxLength={160} aria-label="Título del documento"
              />
              {errors.title && <small className="text-xs text-[color:var(--p-danger-text)]">{errors.title}</small>}
              {errors.body_html && <small className="block text-xs text-[color:var(--p-danger-text)]">{errors.body_html}</small>}
            </div>
            <div className="mt-3">
              {editable && <Toolbar editor={editor} busy={false} />}
              <EditorContent editor={editor} />
            </div>
          </Card>
        </div>

        <div className="min-w-0">
          <Card title="Datos de la versión">
            <div className="grid gap-3 pb-4">
              <Field label="Qué cambió en esta versión" required={editable} error={errors.change_summary}
                hint={editable ? `Se guarda en el historial; es obligatorio para publicar. ${summary.length}/300` : undefined}>
                {editable ? (
                  <textarea className={`${INPUT} min-h-[90px]`} value={summary} onChange={(e) => { setSummary(e.target.value); setDirty(true); }} maxLength={300}
                    placeholder="Por ejemplo: se completan la dirección y el plazo de aviso de precios." />
                ) : <p className="text-[13px]">{doc.change_summary || "—"}</p>}
              </Field>
              <dl className="grid gap-1.5 text-[13px]">
                {doc.published_at && <div><dt className="app-muted inline">Publicada: </dt><dd className="inline">{dateTime(doc.published_at)}{doc.published_by_name ? ` · ${doc.published_by_name}` : ""}</dd></div>}
                {doc.replaced_at && <div><dt className="app-muted inline">Reemplazada: </dt><dd className="inline">{dateTime(doc.replaced_at)}</dd></div>}
                {doc.legal_reviewed && doc.reviewed_at && <div><dt className="app-muted inline">Revisión legal: </dt><dd className="inline">{dateTime(doc.reviewed_at)}{doc.reviewed_by_name ? ` · ${doc.reviewed_by_name}` : ""}</dd></div>}
                <div><dt className="app-muted inline">Editada: </dt><dd className="inline">{dateTime(doc.updated_at)}</dd></div>
              </dl>
              {editable && (
                <p className="app-muted text-xs">Los datos que falten van entre [corchetes] para que el abogado los complete. Al publicar, esta versión reemplaza a la vigente y su texto ya no se cambia.</p>
              )}
            </div>
          </Card>
          {editable && <Btn variant="ghost" onClick={() => setConfirmDelete(true)} disabled={busy !== null}><Trash2 size={15} /> Borrar borrador</Btn>}
        </div>
      </div>

      {preview && (
        <Modal title="Vista previa" size="lg" onClose={() => setPreview(false)} footer={<Btn variant="ghost" onClick={() => setPreview(false)}>Cerrar</Btn>}>
          <article className="mx-auto max-w-[720px]">
            <h1 className="text-[28px] font-bold leading-tight">{title}</h1>
            <div className="blog-article mt-6" dangerouslySetInnerHTML={{ __html: editor.getHTML() }} />
          </article>
        </Modal>
      )}

      {confirmPublish && (
        <Modal title={`Publicar la versión ${doc.version}`} size="sm" onClose={() => setConfirmPublish(false)}
          footer={<><Btn variant="ghost" onClick={() => setConfirmPublish(false)}>Cancelar</Btn><Btn onClick={publish} disabled={busy !== null}><Send size={15} /> {busy === "publish" ? "Publicando…" : "Publicar"}</Btn></>}>
          <p>Pasa a ser la versión que se ve en /{doc.page}{["terminos", "privacidad"].includes(doc.page) ? " y la que aceptan las empresas nuevas al registrarse" : ""}. La anterior queda en el historial como reemplazada. Después de publicarla, su texto no se puede cambiar.</p>
          <label className="mt-4 flex items-start gap-2.5 text-[13px]">
            <input type="checkbox" className="mt-0.5 h-4 w-4" checked={reviewed} onChange={(e) => setReviewed(e.target.checked)} />
            <span>El abogado ya revisó este texto. Si no lo marcas, la página lo muestra con el aviso «Borrador pendiente de revisión legal».</span>
          </label>
        </Modal>
      )}

      {confirmDelete && (
        <Modal title="Borrar borrador" size="sm" onClose={() => setConfirmDelete(false)}
          footer={<><Btn variant="ghost" onClick={() => setConfirmDelete(false)}>Cancelar</Btn><Btn variant="danger" onClick={remove} disabled={busy !== null}><Trash2 size={15} /> Borrar</Btn></>}>
          <p>Se borra el borrador de la versión {doc.version} y no se puede recuperar. La versión vigente no cambia.</p>
        </Modal>
      )}
      {toasts}
    </Screen>
  );
}
