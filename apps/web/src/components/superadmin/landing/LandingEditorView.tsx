"use client";

import { useEffect, useMemo, useState } from "react";
import { ArrowDown, ArrowUp, Eye, EyeOff, FilePenLine, LayoutList, Plus, RotateCcw, Save, Send, Trash2 } from "lucide-react";
import { ApiError, apiFetch } from "@/lib/api";
import { dateTime } from "@/lib/crm";
import type { ExportColumn } from "@/lib/export-table";
import { Badge, Btn, Card, Field, INPUT, Kpi, Kpis, LoadError, Modal, Notice, PageHead, Screen, Tabs, useToasts } from "@/components/ui/proto";
import { PickSelect } from "@/components/ui/pick-select";
import { ClientTable, type ClientColumn } from "@/components/superadmin/ClientTable";
import { EN } from "@/app/(marketing)/landing-en";
import { LANDING_TEXTS, LANDING_TEXT_GROUPS } from "@/app/(marketing)/landing-texts";
import { currentBlocks } from "@/components/landing/blocks";
import { FIXED_BLOCKS, MODELS, MODEL_BY_TYPE } from "./sectionModels";
import { STATUS, SectionEditor, type AdminSection } from "./SectionEditor";

type Pair = { es: string; en: string };
type Texts = Record<string, Pair>;
interface Blocks { order: string[]; hidden: string[] }
interface Payload { data: AdminSection[]; blocks: Blocks | null; blocks_published?: Blocks | null; texts: { draft: Texts; published: Texts }; icons: string[]; max: number }

interface Row { key: string; name: string; kind: string; section: AdminSection | null; hidden: boolean; pos: number; last: boolean }

const FIXED_NAME = Object.fromEntries(FIXED_BLOCKS);
const FIXED_KEYS = FIXED_BLOCKS.map(([k]) => k);

/** El inglés de siempre de un texto fijo (landing-en.ts); las partes *resaltadas* se traducen por separado. */
export function englishDefault(es: string): string {
  if (!es.includes("*")) return EN[es] ?? "";
  return es.split("*").map((part) => {
    const t = part.trim();
    if (!t) return part;
    return part.replace(t, EN[t] ?? t);
  }).join("*");
}

/** Orden completo: el guardado, con los bloques que falten (las secciones nuevas, antes del llamado final). */
export function fullOrder(blocks: Blocks | null, sections: AdminSection[]): string[] {
  const known = new Set([...FIXED_KEYS, ...sections.map((s) => s.key)]);
  const order = (currentBlocks(blocks)?.order ?? FIXED_KEYS).filter((k) => known.has(k));
  for (const k of FIXED_KEYS) if (!order.includes(k)) order.push(k);
  for (const s of sections) {
    if (order.includes(s.key)) continue;
    const cta = order.indexOf("cta");
    order.splice(cta >= 0 ? cta : order.length, 0, s.key);
  }
  return order;
}

export function firstError(err: unknown, fallback: string) {
  if (err instanceof ApiError) return (err.errors && Object.values(err.errors)[0]?.[0]) || err.message || fallback;
  return fallback;
}

const samePairs = (a: Texts, b: Texts) => JSON.stringify(Object.entries(a).sort()) === JSON.stringify(Object.entries(b).sort());

/** Consola → Landing → Modificar Landing: secciones por modelo, textos fijos, orden y ocultos. */
export function LandingEditorView() {
  const { toast, toasts } = useToasts();
  const [data, setData] = useState<Payload | null>(null);
  const [error, setError] = useState(false);
  const [reload, setReload] = useState(0);
  const [tab, setTab] = useState("sections");
  const [editing, setEditing] = useState<AdminSection | null>(null);
  const [creating, setCreating] = useState(false);
  const [confirmDelete, setConfirmDelete] = useState<AdminSection | null>(null);
  const [busy, setBusy] = useState(false);
  const [texts, setTexts] = useState<Texts>({});
  const [textsDirty, setTextsDirty] = useState(false);
  const [focusGroup, setFocusGroup] = useState<string | null>(null);

  useEffect(() => {
    let cancelled = false;
    async function load() {
      try {
        const res = await apiFetch<Payload>("/v1/superadmin/landing/sections");
        if (cancelled) return;
        setData(res);
        setTexts(res.texts.draft);
        setTextsDirty(false);
        setError(false);
      } catch {
        if (!cancelled) setError(true);
      }
    }
    void load();
    return () => { cancelled = true; };
  }, [reload]);

  useEffect(() => {
    if (tab !== "texts" || !focusGroup) return;
    const el = document.getElementById(`g-${focusGroup}`);
    el?.scrollIntoView({ behavior: "smooth", block: "start" });
    el?.querySelector<HTMLInputElement>("input")?.focus({ preventScroll: true });
  }, [tab, focusGroup]);

  const sections = useMemo(() => data?.data ?? [], [data]);
  const order = useMemo(() => fullOrder(data?.blocks ?? null, sections), [data, sections]);
  const hidden = useMemo(() => new Set(data?.blocks?.hidden ?? []), [data]);
  const byKey = useMemo(() => new Map(sections.map((s) => [s.key, s])), [sections]);
  const rows: Row[] = order.map((key, i) => {
    const section = byKey.get(key) ?? null;
    return {
      key, section, pos: i + 1, last: i === order.length - 1, hidden: hidden.has(key),
      name: section ? section.name : FIXED_NAME[key] ?? key,
      kind: section ? MODEL_BY_TYPE[section.type]?.label ?? section.type : "Bloque fijo",
    };
  });

  const publishedTexts = data?.texts.published ?? {};
  const textsChanged = !samePairs(texts, publishedTexts);
  const blocksChanged = Boolean(data?.blocks) && JSON.stringify(data?.blocks) !== JSON.stringify(data?.blocks_published ?? null);
  const pending = sections.filter((s) => s.status === "CHANGED").length + (textsChanged ? 1 : 0) + (blocksChanged ? 1 : 0);

  function updateSection(s: AdminSection) {
    setData((d) => (d ? { ...d, data: d.data.map((x) => (x.id === s.id ? s : x)) } : d));
  }

  async function saveBlocks(nextOrder: string[], nextHidden: string[], done: string) {
    const before = data?.blocks ?? null;
    setData((d) => (d ? { ...d, blocks: { order: nextOrder, hidden: nextHidden } } : d));
    try {
      const res = await apiFetch<{ blocks: Blocks }>("/v1/superadmin/landing-blocks", { method: "PUT", body: JSON.stringify({ order: nextOrder, hidden: nextHidden }) });
      setData((d) => (d ? { ...d, blocks: res.blocks } : d));
      toast(`${done} Queda en borrador hasta «Publicar cambios».`, "success");
    } catch (err) {
      setData((d) => (d ? { ...d, blocks: before } : d));
      toast(firstError(err, "No se pudo guardar el orden."), "danger");
    }
  }

  function move(row: Row, d: number) {
    const next = order.slice();
    const i = row.pos - 1;
    [next[i], next[i + d]] = [next[i + d], next[i]];
    void saveBlocks(next, [...hidden], `«${row.name}» ${d < 0 ? "subió" : "bajó"} un lugar.`);
  }

  function toggleHidden(row: Row) {
    const next = row.hidden ? [...hidden].filter((k) => k !== row.key) : [...hidden, row.key];
    void saveBlocks(order, next, row.hidden ? `«${row.name}» vuelve a mostrarse.` : `«${row.name}» quedó oculto.`);
  }

  function openRow(row: Row) {
    if (row.section) {
      setEditing(row.section);
      return;
    }
    if (!LANDING_TEXTS.some((t) => t.group === row.key)) {
      toast(row.key === "precios" ? "Los precios salen de Planes: este bloque no tiene textos propios que editar aquí." : "Este bloque no tiene textos editables.", "warning");
      return;
    }
    setFocusGroup(row.key);
    setTab("texts");
  }

  async function remove() {
    if (!confirmDelete) return;
    setBusy(true);
    try {
      await apiFetch(`/v1/superadmin/landing/sections/${confirmDelete.id}`, { method: "DELETE" });
      toast(`Sección «${confirmDelete.name}» borrada.`, "success");
      setConfirmDelete(null);
      setEditing(null);
      setReload((n) => n + 1);
    } catch (err) {
      toast(firstError(err, "No se pudo borrar la sección."), "danger");
    } finally {
      setBusy(false);
    }
  }

  async function textsAction(kind: "save" | "publish" | "discard") {
    setBusy(true);
    try {
      if (kind !== "discard") {
        const saved = await apiFetch<{ draft: Texts; published: Texts }>("/v1/superadmin/landing/texts", { method: "PUT", body: JSON.stringify({ texts }) });
        setTexts(saved.draft);
      }
      if (kind !== "save") {
        const res = await apiFetch<{ draft: Texts; published: Texts }>(`/v1/superadmin/landing/texts/${kind}`, { method: "POST" });
        setTexts(res.draft);
        setData((d) => (d ? { ...d, texts: res } : d));
      }
      setTextsDirty(false);
      toast(kind === "save" ? "Textos guardados como borrador. Los visitantes siguen viendo los publicados." : kind === "publish" ? "Textos publicados: ya los ven los visitantes." : "Cambios descartados: los textos volvieron a los publicados.", "success");
    } catch (err) {
      toast(firstError(err, "No se pudieron guardar los textos."), "danger");
    } finally {
      setBusy(false);
    }
  }

  function setText(key: string, lang: "es" | "en", value: string) {
    setTexts((t) => {
      const next = { ...t, [key]: { ...(t[key] ?? { es: "", en: "" }), [lang]: value } };
      if (!next[key].es && !next[key].en) delete next[key];
      return next;
    });
    setTextsDirty(true);
  }

  async function publishAll() {
    setBusy(true);
    try {
      if (textsDirty) await apiFetch("/v1/superadmin/landing/texts", { method: "PUT", body: JSON.stringify({ texts }) });
      const res = await apiFetch<{ published: number; skipped: { name: string; errors: Record<string, string[]> }[] }>("/v1/superadmin/landing/publish", { method: "POST" });
      setReload((n) => n + 1);
      if (res.skipped.length) toast(`Publicado, salvo «${res.skipped.map((s) => s.name).join("», «")}»: le falta algo obligatorio. Ábrela para ver qué.`, "warning");
      else toast(res.published ? "Cambios publicados: ya los ven los visitantes." : "No había cambios por publicar.", "success");
    } catch (err) {
      toast(firstError(err, "No se pudo publicar."), "danger");
    } finally {
      setBusy(false);
    }
  }

  async function openPreview() {
    if (textsDirty) await textsAction("save");
    window.open("/?preview=1", "_blank", "noopener");
  }

  const stateOf = (r: Row): [string, "success" | "muted" | "warning"] => {
    if (r.hidden) return ["Oculto", "muted"];
    if (!r.section) return ["Visible", "success"];
    if (r.section.status === "DRAFT") return ["No se ve: borrador", "muted"];
    if (r.section.status === "CHANGED") return ["Visible, con cambios sin publicar", "warning"];
    return ["Visible", "success"];
  };

  const cols: ClientColumn<Row>[] = [
    {
      label: "Orden", sortValue: (r) => r.pos,
      render: (r) => (
        <span className="flex items-center gap-1" onClick={(e) => e.stopPropagation()}>
          <b className="w-6 text-right tabular-nums">{r.pos}</b>
          <Btn variant="ghost" size="sm" onClick={() => move(r, -1)} disabled={r.pos === 1} aria-label={`Subir «${r.name}»`} title="Subir"><ArrowUp size={14} /></Btn>
          <Btn variant="ghost" size="sm" onClick={() => move(r, 1)} disabled={r.last} aria-label={`Bajar «${r.name}»`} title="Bajar"><ArrowDown size={14} /></Btn>
        </span>
      ),
    },
    { label: "Bloque", sortValue: (r) => r.name, render: (r) => <div className="min-w-[180px]"><strong className="font-semibold">{r.name}</strong><small className="app-muted block text-xs">{r.kind}</small></div> },
    {
      label: "En la landing", sortValue: (r) => stateOf(r)[0],
      render: (r) => { const [t, tone] = stateOf(r); return <Badge tone={tone}>{t}</Badge>; },
    },
    {
      label: "Publicación", sortValue: (r) => (r.section ? r.section.status : ""),
      render: (r) => (r.section ? <Badge tone={STATUS[r.section.status][1]}>{STATUS[r.section.status][0]}</Badge> : <span className="app-muted">{LANDING_TEXTS.some((t) => t.group === r.key) ? "Textos en «Textos fijos»" : "Sin textos editables"}</span>),
    },
    { label: "Inglés", sortValue: (r) => (r.section?.missing_en ? 1 : 0), render: (r) => (r.section?.missing_en ? <Badge tone="warning">Falta</Badge> : <span className="app-muted">—</span>) },
    { label: "Actualizado", sortValue: (r) => r.section?.updated_at ?? "", render: (r) => (r.section ? dateTime(r.section.updated_at) : <span className="app-muted">—</span>) },
    {
      label: "Mostrar", render: (r) => (
        <span onClick={(e) => e.stopPropagation()}>
          <Btn variant="ghost" size="sm" onClick={() => toggleHidden(r)} aria-pressed={!r.hidden} aria-label={r.hidden ? `Mostrar «${r.name}»` : `Ocultar «${r.name}»`} title={r.hidden ? "Mostrar" : "Ocultar"}>
            {r.hidden ? <EyeOff size={15} /> : <Eye size={15} />}
          </Btn>
        </span>
      ),
    },
  ];
  const exportCols: ExportColumn<Row>[] = [
    { label: "Orden", value: (r) => r.pos, width: 8, kind: "center" },
    { label: "Bloque", value: (r) => r.name, width: 30 },
    { label: "Tipo", value: (r) => r.kind, width: 24 },
    { label: "En la landing", value: (r) => stateOf(r)[0], width: 30 },
    { label: "Publicación", value: (r) => (r.section ? STATUS[r.section.status][0] : "Bloque fijo"), width: 22 },
    { label: "Falta el inglés", value: (r) => (r.section?.missing_en ? "Sí" : "No"), width: 14, kind: "center" },
    { label: "Actualizado", value: (r) => (r.section ? dateTime(r.section.updated_at) : ""), width: 20 },
  ];

  const groups = Object.entries(LANDING_TEXT_GROUPS);
  const changedTexts = LANDING_TEXTS.filter((t) => texts[t.key]).length;

  return (
    <Screen>
      <PageHead
        title="Modificar Landing"
        sub="Secciones nuevas a partir de modelos con el diseño de la landing, textos en castellano e inglés, orden y bloques ocultos. Todo queda en borrador hasta «Publicar cambios»."
        actions={
          <>
            <Btn variant="secondary" onClick={openPreview}><Eye size={15} /> Vista previa</Btn>
            <Btn variant="secondary" onClick={publishAll} disabled={!data || busy || pending + sections.filter((s) => s.status === "DRAFT").length === 0}><Send size={15} /> Publicar cambios</Btn>
            <Btn onClick={() => setCreating(true)} disabled={!data || sections.length >= (data?.max ?? 30)} title={data && sections.length >= data.max ? `Máximo ${data.max} secciones nuevas` : undefined}><Plus size={15} /> Nueva sección</Btn>
          </>
        }
      />
      <Kpis>
        <Kpi label="Secciones publicadas" value={data ? String(sections.filter((s) => s.status !== "DRAFT").length) : "—"} icon={<LayoutList size={22} />} tone="success" />
        <Kpi label="Cambios sin publicar" value={data ? String(pending) : "—"} icon={<FilePenLine size={22} />} tone="warning" />
        <Kpi label="Borradores" value={data ? String(sections.filter((s) => s.status === "DRAFT").length) : "—"} icon={<FilePenLine size={22} />} />
        <Kpi label="Bloques ocultos" value={data ? String(rows.filter((r) => r.hidden).length) : "—"} icon={<EyeOff size={22} />} />
      </Kpis>

      <Tabs tabs={[["sections", "Secciones y orden", rows.length], ["texts", "Textos fijos", changedTexts]]} value={tab} onChange={setTab} />

      {error ? <Card><LoadError text="No se pudo cargar la landing." onRetry={() => setReload((n) => n + 1)} /></Card> : tab === "sections" ? (
        <>
          <Notice>Subir, bajar, ocultar y las secciones nuevas quedan en borrador hasta «Publicar cambios», que publica todo junto. Pulsa una fila para editarla.</Notice>
          <div className="h-3" />
          <Card flush>
            <ClientTable table="landing_sections" title="Bloques de la landing" file="landing-bloques" cols={cols} rows={rows} rowKey={(r) => r.key}
              exportCols={exportCols} empty="Sin bloques." toast={toast} loading={!data} onRowClick={openRow} />
          </Card>
        </>
      ) : (
        <div className="grid gap-3.5">
          <Notice>Deja un campo vacío para usar el texto de siempre (en gris). En la portada, el texto entre asteriscos (*así*) va resaltado. Si escribes el castellano y no el inglés, la versión en inglés mostrará tu castellano.</Notice>
          {groups.map(([group, title]) => (
            <div key={group} id={`g-${group}`} className={`scroll-mt-4 rounded-[14px] ${focusGroup === group ? "ring-2 ring-[color:var(--p-accent,#1B8FC9)]" : ""}`}>
              <Card title={title}>
                <div className="grid gap-3">
                  {LANDING_TEXTS.filter((t) => t.group === group).map((t) => {
                    const v = texts[t.key] ?? { es: "", en: "" };
                    const long = t.es.length > 70;
                    const changed = JSON.stringify(texts[t.key] ?? null) !== JSON.stringify(publishedTexts[t.key] ?? null);
                    return (
                      <div key={t.key} className="grid gap-2 md:grid-cols-2">
                        <Field label={`${t.label} · castellano${changed ? " (sin publicar)" : ""}`}>
                          {long
                            ? <textarea className={`${INPUT} min-h-[70px]`} maxLength={600} value={v.es} placeholder={t.es} onChange={(e) => setText(t.key, "es", e.target.value)} />
                            : <input className={INPUT} maxLength={600} value={v.es} placeholder={t.es} onChange={(e) => setText(t.key, "es", e.target.value)} />}
                        </Field>
                        <Field label={`${t.label} · inglés`}>
                          {long
                            ? <textarea className={`${INPUT} min-h-[70px]`} maxLength={600} value={v.en} placeholder={v.es || englishDefault(t.es)} onChange={(e) => setText(t.key, "en", e.target.value)} />
                            : <input className={INPUT} maxLength={600} value={v.en} placeholder={v.es || englishDefault(t.es)} onChange={(e) => setText(t.key, "en", e.target.value)} />}
                          {v.es && !v.en && <small className="text-xs text-[color:var(--p-warning-text)]">Falta el inglés: se mostrará el castellano.</small>}
                        </Field>
                      </div>
                    );
                  })}
                </div>
              </Card>
            </div>
          ))}
          <div className="sticky bottom-0 z-10 flex flex-wrap items-center justify-end gap-2 rounded-[12px] border border-[color:var(--app-border)] bg-[var(--app-surface)] px-3.5 py-2.5 shadow-[0_-6px_18px_rgba(8,25,55,.08)]">
            <span className="app-muted mr-auto text-[13px]">{textsDirty ? "Cambios sin guardar" : textsChanged ? "Borrador guardado, sin publicar" : "Todo publicado"}</span>
            {textsChanged && <Btn variant="ghost" onClick={() => textsAction("discard")} disabled={busy}><RotateCcw size={15} /> Descartar cambios</Btn>}
            <Btn variant="secondary" onClick={openPreview} disabled={busy}><Eye size={15} /> Vista previa</Btn>
            <Btn variant="secondary" onClick={() => textsAction("save")} disabled={busy || !textsDirty}><Save size={15} /> Guardar borrador</Btn>
            <Btn onClick={() => textsAction("publish")} disabled={busy || (!textsDirty && !textsChanged)}><Send size={15} /> Publicar textos</Btn>
          </div>
        </div>
      )}

      {creating && data && (
        <NewSection order={order} names={Object.fromEntries(rows.map((r) => [r.key, r.name]))} onClose={() => setCreating(false)} toast={toast}
          onCreated={(s) => { setCreating(false); setReload((n) => n + 1); setEditing(s); }} />
      )}

      {editing && data && (
        <SectionEditor key={editing.id} section={editing} icons={data.icons} toast={toast}
          onClose={() => setEditing(null)} onSaved={updateSection} onDelete={(s) => setConfirmDelete(s)} />
      )}

      {confirmDelete && (
        <Modal title="Borrar sección" size="sm" onClose={() => setConfirmDelete(null)}
          footer={<><Btn variant="ghost" onClick={() => setConfirmDelete(null)}>Cancelar</Btn><Btn variant="danger" onClick={remove} disabled={busy}><Trash2 size={15} /> Borrar</Btn></>}>
          <Notice tone="warn">Se borrará la sección «{confirmDelete.name}» con sus textos. No se puede deshacer (queda en la auditoría).</Notice>
        </Modal>
      )}
      {toasts}
    </Screen>
  );
}

export function NewSection({ order, names, onClose, onCreated, toast }: {
  order: string[]; names: Record<string, string>; onClose: () => void; onCreated: (s: AdminSection, after: string) => void;
  toast: (text: string, tone?: "success" | "danger" | "warning") => void;
}) {
  const [type, setType] = useState(MODELS[0].type);
  const [name, setName] = useState("");
  const ctaAt = order.indexOf("cta");
  const [after, setAfter] = useState(order[ctaAt > 0 ? ctaAt - 1 : order.length - 1] ?? "");
  const [busy, setBusy] = useState(false);

  async function create() {
    setBusy(true);
    try {
      const s = await apiFetch<AdminSection>("/v1/superadmin/landing/sections", { method: "POST", body: JSON.stringify({ type, name, after }) });
      toast("Sección creada como borrador.", "success");
      onCreated(s, after);
    } catch (err) {
      toast(firstError(err, "No se pudo crear la sección."), "danger");
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal title="Nueva sección" size="lg" onClose={onClose}
      footer={<><Btn variant="ghost" onClick={onClose}>Cancelar</Btn><Btn onClick={create} disabled={busy || !name.trim()}><Plus size={15} /> Crear borrador</Btn></>}>
      <div className="grid gap-3.5">
        <div role="radiogroup" aria-label="Modelo de sección" className="grid gap-2 sm:grid-cols-2">
          {MODELS.map((m) => (
            <button key={m.type} type="button" role="radio" aria-checked={type === m.type} onClick={() => setType(m.type)}
              className={`rounded-[10px] border p-3 text-left ${type === m.type ? "border-[color:var(--p-accent,#1B8FC9)] bg-[var(--p-brand-soft)]" : "border-[color:var(--app-border)] hover:bg-[var(--app-surface-muted)]"}`}>
              <b className={`block text-[13.5px] ${type === m.type ? "text-[color:var(--p-brand-text)]" : ""}`}>{m.label}</b>
              <small className="app-muted block text-[12.5px]">{m.description}</small>
            </button>
          ))}
        </div>
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label="Nombre en la consola *" hint="Solo lo ves tú: «Beneficios para ingenierías».">
            <input className={INPUT} value={name} maxLength={80} onChange={(e) => setName(e.target.value)} autoFocus />
          </Field>
          <div className="flex min-w-0 flex-col gap-[5px]">
            <span className="text-[12.5px] font-medium">Ubicar después de</span>
            <PickSelect value={after} onChange={setAfter} options={order.map((k) => [k, names[k] ?? k])} ariaLabel="Ubicar después de" className={INPUT} searchable />
          </div>
        </div>
      </div>
    </Modal>
  );
}
