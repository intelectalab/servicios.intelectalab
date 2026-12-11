"use client";

import { useRef, useState, type ReactNode } from "react";
import { ArrowDown, ArrowUp, Eye, EyeOff, ImagePlus, Plus, RotateCcw, Save, Send, Trash2, X } from "lucide-react";
import { ApiError, apiFetch } from "@/lib/api";
import { Badge, Btn, Field, INPUT, Modal, Notice } from "@/components/ui/proto";
import { PickSelect } from "@/components/ui/pick-select";
import { BACKGROUNDS, BUTTON_ACTIONS, MODEL_BY_TYPE, type FieldDef } from "./sectionModels";
import { RichField } from "./RichField";

export type Lang = "es" | "en";
export type Obj = Record<string, unknown>;
export type Errors = Record<string, string[]>;

export interface AdminSection {
  id: string; key: string; type: string; name: string;
  status: "DRAFT" | "PUBLISHED" | "CHANGED";
  draft: Obj; published: Obj | null; missing_en: boolean;
  published_at: string | null; updated_at: string; lock_version: number;
}

export const STATUS: Record<AdminSection["status"], [string, "muted" | "success" | "warning"]> = {
  DRAFT: ["Borrador", "muted"], PUBLISHED: ["Publicada", "success"], CHANGED: ["Cambios sin publicar", "warning"],
};

const imageSrc = (name: string) => `/api/v1/public/landing/images/${name}`;

function pair(v: unknown): { es: string; en: string } {
  const p = (v && typeof v === "object" ? v : {}) as { es?: string; en?: string };
  return { es: p.es ?? "", en: p.en ?? "" };
}

function videoUrl(v: unknown): string {
  if (typeof v === "string") return v;
  const o = v as { provider?: string; id?: string } | null;
  if (o?.provider === "youtube") return `https://youtu.be/${o.id}`;
  if (o?.provider === "vimeo") return `https://vimeo.com/${o.id}`;
  return "";
}

export function errorsOf(err: unknown): Errors {
  return err instanceof ApiError && err.errors ? (err.errors as Errors) : {};
}

function firstError(err: unknown, fallback: string) {
  if (err instanceof ApiError) return (err.errors && Object.values(err.errors)[0]?.[0]) || err.message || fallback;
  return fallback;
}

/** Mensajes de un campo (y de sus partes: «button.url», «items.0.title»). */
function messages(errors: Errors, path: string) {
  return Object.entries(errors).filter(([k]) => k === path || k.startsWith(`${path}.`)).flatMap(([, v]) => v);
}

function FieldErrors({ list }: { list: string[] }) {
  if (!list.length) return null;
  return <p className="mt-1 text-[12.5px] text-[color:var(--p-danger-text)]" role="alert">{list[0]}</p>;
}

/** Como Field, pero en un <div>: adentro hay botones o un editor y un <label> les pasaría los clics. */
function Box({ label, hint, children }: { label: string; hint?: ReactNode; children: ReactNode }) {
  return (
    <div className="flex min-w-0 flex-col gap-[5px]">
      <span className="text-[12.5px] font-medium">{label}</span>
      {children}
      {hint ? <small className="app-muted text-xs">{hint}</small> : null}
    </div>
  );
}

/** Formulario de una sección según su modelo; guarda borrador, publica, descarta y abre la vista previa. */
export function SectionEditor({
  section, icons, onClose, onSaved, onDelete, toast,
}: {
  section: AdminSection;
  icons: string[];
  onClose: () => void;
  onSaved: (s: AdminSection) => void;
  onDelete: (s: AdminSection) => void;
  toast: (text: string, tone?: "success" | "danger" | "warning") => void;
}) {
  const model = MODEL_BY_TYPE[section.type];
  const [current, setCurrent] = useState(section);
  const [name, setName] = useState(section.name);
  const [draft, setDraft] = useState<Obj>(section.draft);
  const [lang, setLang] = useState<Lang>("es");
  const [errors, setErrors] = useState<Errors>({});
  const [busy, setBusy] = useState(false);
  const [dirty, setDirty] = useState(false);

  function change(next: Obj) {
    setDraft(next);
    setDirty(true);
  }

  async function save(quiet = false): Promise<AdminSection | null> {
    setBusy(true);
    try {
      const saved = await apiFetch<AdminSection>(`/v1/superadmin/landing/sections/${current.id}`, {
        method: "PUT", body: JSON.stringify({ name, draft, lock_version: current.lock_version }),
      });
      setCurrent(saved);
      setDraft(saved.draft);
      setErrors({});
      setDirty(false);
      onSaved(saved);
      if (!quiet) toast("Borrador guardado. Los visitantes siguen viendo lo publicado.", "success");
      return saved;
    } catch (err) {
      setErrors(errorsOf(err));
      toast(firstError(err, "No se pudo guardar la sección."), "danger");
      return null;
    } finally {
      setBusy(false);
    }
  }

  async function action(path: "publish" | "unpublish" | "discard", done: string) {
    if (path === "publish" && !(await save(true))) return;
    setBusy(true);
    try {
      const saved = await apiFetch<AdminSection>(`/v1/superadmin/landing/sections/${current.id}/${path}`, { method: "POST" });
      setCurrent(saved);
      setDraft(saved.draft);
      setErrors({});
      setDirty(false);
      onSaved(saved);
      toast(done, "success");
    } catch (err) {
      setErrors(errorsOf(err));
      toast(firstError(err, "No se pudo completar la acción."), "danger");
    } finally {
      setBusy(false);
    }
  }

  async function preview() {
    if (dirty && !(await save(true))) return;
    window.open("/?preview=1#" + current.key, "_blank", "noopener");
  }

  const [statusLabel, statusTone] = STATUS[current.status];

  return (
    <Modal
      title={`${model?.label ?? "Sección"} · ${current.name}`}
      size="lg"
      onClose={onClose}
      footer={
        <>
          {current.status === "DRAFT"
            ? <Btn variant="danger-ghost" onClick={() => onDelete(current)} disabled={busy}><Trash2 size={15} /> Borrar</Btn>
            : <Btn variant="ghost" onClick={() => action("unpublish", "Sección despublicada: ya no se ve en la landing.")} disabled={busy}><EyeOff size={15} /> Despublicar</Btn>}
          {current.status === "CHANGED" && <Btn variant="ghost" onClick={() => action("discard", "Cambios descartados: el borrador volvió a lo publicado.")} disabled={busy}><RotateCcw size={15} /> Descartar cambios</Btn>}
          <span className="flex-1" />
          <Btn variant="secondary" onClick={preview} disabled={busy}><Eye size={15} /> Vista previa</Btn>
          <Btn variant="secondary" onClick={() => save()} disabled={busy || !dirty}><Save size={15} /> Guardar borrador</Btn>
          <Btn onClick={() => action("publish", "Sección publicada: ya la ven los visitantes.")} disabled={busy}><Send size={15} /> Publicar</Btn>
        </>
      }
    >
      <div className="grid gap-3.5">
        <div className="flex flex-wrap items-center gap-2 text-[13px]">
          <Badge tone={statusTone}>{statusLabel}</Badge>
          {current.missing_en && <Badge tone="warning">Falta el inglés: se mostrará el castellano</Badge>}
          {dirty && <span className="app-muted">Cambios sin guardar</span>}
        </div>
        <NameAndBackground name={name} onName={(v) => { setName(v); setDirty(true); }} draft={draft} onDraft={change} />

        <div role="tablist" aria-label="Idioma de los textos" className="flex items-center gap-2">
          <span className="text-[13px] font-semibold">Textos en</span>
          {([["es", "Castellano"], ["en", "Inglés"]] as [Lang, string][]).map(([k, label]) => (
            <button key={k} role="tab" type="button" aria-selected={lang === k} onClick={() => setLang(k)}
              className={`rounded-full border px-3 py-1 text-[13px] ${lang === k ? "border-[color:var(--p-accent,#1B8FC9)] bg-[var(--p-brand-soft)] text-[color:var(--p-brand-text)]" : "border-[color:var(--app-border)]"}`}>
              {label}
            </button>
          ))}
        </div>
        {lang === "en" && <Notice>En gris ves el castellano. Si dejas un texto vacío, la versión en inglés mostrará el castellano.</Notice>}

        <SectionFields type={section.type} draft={draft} onDraft={change} lang={lang} errors={errors} icons={icons} toast={toast} />
      </div>
    </Modal>
  );
}

/** Nombre interno y fondo de la sección (en la ventana y en el editor en vivo). */
export function NameAndBackground({ name, onName, draft, onDraft, narrow = false }: {
  name: string; onName: (v: string) => void; draft: Obj; onDraft: (v: Obj) => void; narrow?: boolean;
}) {
  return (
    <div className={`grid gap-3 ${narrow ? "" : "sm:grid-cols-2"}`}>
      <Field label="Nombre en la consola *" hint="Solo lo ves tú, en la lista de secciones.">
        <input className={INPUT} value={name} maxLength={80} onChange={(e) => onName(e.target.value)} />
      </Field>
      <Box label="Fondo">
        <PickSelect value={String(draft.background ?? "white")} onChange={(v) => onDraft({ ...draft, background: v })} options={BACKGROUNDS} ariaLabel="Fondo" className={INPUT} />
      </Box>
    </div>
  );
}

/** Los campos del modelo de la sección, en el idioma elegido. */
export function SectionFields({ type, draft, onDraft, lang, errors, icons, toast }: {
  type: string; draft: Obj; onDraft: (v: Obj) => void; lang: Lang; errors: Errors; icons: string[];
  toast: (text: string, tone?: "success" | "danger" | "warning") => void;
}) {
  const model = MODEL_BY_TYPE[type];
  if (!model) return <Notice tone="warn">Este modelo de sección no existe en esta versión de la consola.</Notice>;
  return <Fields fields={model.fields} value={draft} onChange={onDraft} lang={lang} errors={errors} path="" icons={icons} toast={toast} />;
}

function Fields({ fields, value, onChange, lang, errors, path, icons, toast }: {
  fields: FieldDef[]; value: Obj; onChange: (v: Obj) => void; lang: Lang; errors: Errors; path: string; icons: string[];
  toast: (text: string, tone?: "success" | "danger" | "warning") => void;
}) {
  return (
    <div className="grid gap-3">
      {fields.map((f) => {
        const at = path ? `${path}.${f.name}` : f.name;
        return (
          <OneField key={f.name} f={f} value={value[f.name]} lang={lang} errors={errors} path={at} icons={icons} toast={toast}
            onChange={(v) => onChange({ ...value, [f.name]: v })} />
        );
      })}
    </div>
  );
}

function OneField({ f, value, onChange, lang, errors, path, icons, toast }: {
  f: FieldDef; value: unknown; onChange: (v: unknown) => void; lang: Lang; errors: Errors; path: string; icons: string[];
  toast: (text: string, tone?: "success" | "danger" | "warning") => void;
}) {
  const label = `${f.label}${f.req && f.kind !== "consent" ? " *" : ""}`;
  const errs = messages(errors, path);

  switch (f.kind) {
    case "text":
    case "textarea": {
      const p = pair(value);
      const props = {
        className: f.kind === "textarea" ? `${INPUT} min-h-[90px]` : INPUT, maxLength: f.max, value: p[lang],
        placeholder: lang === "en" ? p.es : "", "aria-label": `${f.label} (${lang === "es" ? "castellano" : "inglés"})`,
        onChange: (e: { target: { value: string } }) => onChange({ ...p, [lang]: e.target.value }),
      };
      return (
        <Field label={label} hint={f.max ? `${f.hint ? f.hint + " " : ""}${p[lang].length} / ${f.max}` : f.hint}>
          {f.kind === "textarea" ? <textarea {...props} /> : <input {...props} />}
          <FieldErrors list={errs} />
        </Field>
      );
    }
    case "rich": {
      const p = pair(value);
      return (
        <Box label={label}>
          <RichField key={lang} value={p[lang]} label={`${f.label} (${lang === "es" ? "castellano" : "inglés"})`} onChange={(html) => onChange({ ...p, [lang]: html })} />
          <FieldErrors list={errs} />
        </Box>
      );
    }
    case "image":
      return (
        <Box label={label}>
          <ImageField name={typeof value === "string" ? value : ""} onChange={onChange} toast={toast} alt={f.label} />
          <FieldErrors list={errs} />
        </Box>
      );
    case "side":
      return (
        <Box label={label}>
          <PickSelect value={String(value ?? "left")} onChange={onChange} options={[["left", "Izquierda"], ["right", "Derecha"]]} ariaLabel={f.label} className={INPUT} />
        </Box>
      );
    case "icon":
      return (
        <Box label={label}>
          <PickSelect value={String(value ?? icons[0])} onChange={onChange} options={icons.map((i) => [i, i.replace(/_/g, " ")])} ariaLabel={f.label} className={INPUT} searchable />
        </Box>
      );
    case "consent":
      return (
        <div>
          <label className="flex items-start gap-2 text-[13.5px]">
            <input type="checkbox" className="mt-0.5" checked={value === true} onChange={(e) => onChange(e.target.checked)} />
            <span>{f.label} <span className="app-muted">(obligatorio para publicar)</span></span>
          </label>
          <FieldErrors list={errs} />
        </div>
      );
    case "video":
      return (
        <Field label={label} hint="Pega el enlace de YouTube (youtube.com/watch?v=… o youtu.be/…) o de Vimeo (vimeo.com/…).">
          <input className={INPUT} value={videoUrl(value)} placeholder="https://www.youtube.com/watch?v=…" maxLength={300} onChange={(e) => onChange(e.target.value)} />
          <FieldErrors list={errs} />
        </Field>
      );
    case "button": {
      const b = (value && typeof value === "object" ? value : {}) as { action?: string; label?: unknown; url?: string };
      const action = b.action ?? "none";
      const lp = pair(b.label);
      return (
        <fieldset className="rounded-[10px] border border-[color:var(--app-border)] p-3">
          <legend className="px-1 text-[13px] font-semibold">{label}</legend>
          <div className="grid gap-3 sm:grid-cols-2">
            <Box label="Qué hace">
              <PickSelect value={action} onChange={(v) => onChange({ ...b, action: v })} options={BUTTON_ACTIONS} ariaLabel={`${f.label}: qué hace`} className={INPUT} />
            </Box>
            {action !== "none" && (
              <Field label={`Texto del botón (${lang === "es" ? "castellano" : "inglés"})`} hint={`${lp[lang].length} / 40`}>
                <input className={INPUT} maxLength={40} value={lp[lang]} placeholder={lang === "en" ? lp.es : ""} onChange={(e) => onChange({ ...b, label: { ...lp, [lang]: e.target.value } })} />
              </Field>
            )}
          </div>
          {action === "link" && (
            <div className="mt-3">
              <Field label="Enlace" hint="https://…, mailto:…, /página del sitio o #sección de la landing (por ejemplo #precios).">
                <input className={INPUT} maxLength={300} value={b.url ?? ""} placeholder="https://" onChange={(e) => onChange({ ...b, url: e.target.value })} />
              </Field>
            </div>
          )}
          <FieldErrors list={errs} />
        </fieldset>
      );
    }
    case "list": {
      const items = Array.isArray(value) ? (value as Obj[]) : [];
      const max = f.maxItems ?? 10;
      const move = (i: number, d: number) => {
        const next = items.slice();
        [next[i], next[i + d]] = [next[i + d], next[i]];
        onChange(next);
      };
      return (
        <div>
          <div className="mb-1.5 flex items-center justify-between gap-2">
            <b className="text-[13px]">{f.label} <span className="app-muted font-normal">({items.length} de {max}{f.min ? `; al menos ${f.min} para publicar` : ""})</span></b>
            {items.length < max && <Btn variant="ghost" onClick={() => onChange([...items, {}])}><Plus size={14} /> Agregar {f.itemLabel?.toLowerCase()}</Btn>}
          </div>
          <div className="grid gap-2.5">
            {items.map((it, i) => (
              <div key={i} className="rounded-[10px] border border-[color:var(--app-border)] p-3">
                <div className="mb-2 flex items-center justify-between gap-2">
                  <b className="text-[13px]">{f.itemLabel} {i + 1}</b>
                  <span className="flex gap-1">
                    <Btn variant="ghost" onClick={() => move(i, -1)} disabled={i === 0} aria-label={`Subir ${f.itemLabel} ${i + 1}`}><ArrowUp size={14} /></Btn>
                    <Btn variant="ghost" onClick={() => move(i, 1)} disabled={i === items.length - 1} aria-label={`Bajar ${f.itemLabel} ${i + 1}`}><ArrowDown size={14} /></Btn>
                    <Btn variant="danger-ghost" onClick={() => onChange(items.filter((_, j) => j !== i))} aria-label={`Quitar ${f.itemLabel} ${i + 1}`}><Trash2 size={14} /></Btn>
                  </span>
                </div>
                <Fields fields={f.item ?? []} value={it} lang={lang} errors={errors} path={`${path}.${i}`} icons={icons} toast={toast}
                  onChange={(v) => onChange(items.map((x, j) => (j === i ? v : x)))} />
              </div>
            ))}
          </div>
          <FieldErrors list={messages(errors, path).length && !Object.keys(errors).some((k) => k.startsWith(`${path}.`)) ? messages(errors, path) : []} />
        </div>
      );
    }
  }
}

function ImageField({ name, onChange, toast, alt }: { name: string; onChange: (v: string | null) => void; toast: (t: string, tone?: "success" | "danger" | "warning") => void; alt: string }) {
  const input = useRef<HTMLInputElement>(null);
  const [busy, setBusy] = useState(false);

  async function upload(file: File) {
    setBusy(true);
    try {
      const body = new FormData();
      body.set("image", file);
      const res = await apiFetch<{ name: string }>("/v1/superadmin/landing/images", { method: "POST", body });
      onChange(res.name);
    } catch (err) {
      toast(firstError(err, "No se pudo subir la imagen."), "danger");
    } finally {
      setBusy(false);
      if (input.current) input.current.value = "";
    }
  }

  let content: ReactNode;
  if (name) {
    content = (
      <div className="flex flex-wrap items-center gap-3">
        {/* eslint-disable-next-line @next/next/no-img-element */}
        <img src={imageSrc(name)} alt={alt} className="h-20 max-w-[200px] rounded-md border border-[color:var(--app-border)] object-contain" />
        <Btn variant="secondary" onClick={() => input.current?.click()} disabled={busy}><ImagePlus size={14} /> Cambiar</Btn>
        <Btn variant="ghost" onClick={() => onChange(null)} disabled={busy}><X size={14} /> Quitar</Btn>
      </div>
    );
  } else {
    content = <Btn variant="secondary" onClick={() => input.current?.click()} disabled={busy}><ImagePlus size={14} /> {busy ? "Subiendo…" : "Subir imagen"}</Btn>;
  }
  return (
    <div className="relative">
      {content}
      <p className="app-muted mt-1 text-[12px]">JPG, PNG o WebP de hasta 8 MB. Se guarda en WebP de hasta 1600 px de ancho.</p>
      <input ref={input} type="file" accept="image/jpeg,image/png,image/webp" className="sr-only" aria-label={`Subir ${alt}`}
        onChange={(e) => { const file = e.target.files?.[0]; if (file) void upload(file); }} />
    </div>
  );
}
