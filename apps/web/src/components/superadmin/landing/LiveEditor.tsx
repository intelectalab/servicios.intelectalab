"use client";

import { useCallback, useEffect, useMemo, useRef, useState, type PointerEvent as ReactPointerEvent } from "react";
import { ArrowLeft, Eye, EyeOff, GripVertical, Laptop, Maximize2, Minimize2, Moon, Plus, RotateCcw, Save, Send, Smartphone, Sun, Tablet, Trash2 } from "lucide-react";
import { apiFetch } from "@/lib/api";
import { Badge, Btn, Field, INPUT, LoadError, Modal, Notice, useToasts } from "@/components/ui/proto";
import { LANDING_TEXTS, LANDING_TEXT_GROUPS } from "@/app/(marketing)/landing-texts";
import type { LandingData } from "@/components/landing/LandingContent";
import { isLiveMessage, liveContent, type FromLanding, type ToLanding } from "@/components/landing/live";
import { currentBlocks } from "@/components/landing/blocks";
import { FIXED_BLOCKS, MODEL_BY_TYPE } from "./sectionModels";
import { NameAndBackground, STATUS, SectionFields, errorsOf, type AdminSection, type Errors, type Lang, type Obj } from "./SectionEditor";
import { NewSection, englishDefault, firstError, fullOrder } from "./LandingEditorView";

type Pair = { es: string; en: string };
type Texts = Record<string, Pair>;
interface Blocks { order: string[]; hidden: string[] }
interface Payload {
  data: AdminSection[]; blocks: Blocks | null; blocks_published: Blocks | null;
  texts: { draft: Texts; published: Texts }; icons: string[]; max: number;
}
type Selection = { kind: "list" } | { kind: "section"; id: string } | { kind: "texts"; group: string; focus: string | null };
type Device = "desktop" | "tablet" | "mobile";

const FIXED_NAME: Record<string, string> = Object.fromEntries(FIXED_BLOCKS);
const DEVICE_WIDTH: Record<Device, string> = { desktop: "100%", tablet: "768px", mobile: "375px" };
const GROUP_OF = Object.fromEntries(LANDING_TEXTS.map((t) => [t.key, t.group]));
const sameJson = (a: unknown, b: unknown) => JSON.stringify(a) === JSON.stringify(b);
const omit = <T,>(o: Record<string, T>, key: string) => Object.fromEntries(Object.entries(o).filter(([k]) => k !== key));
const sortedPairs = (t: Texts) => JSON.stringify(Object.entries(t).sort());

/** Mueve `key` antes de `before` (al final si es null). */
function moveBefore(order: string[], key: string, before: string | null): string[] {
  const rest = order.filter((k) => k !== key);
  const at = before ? rest.indexOf(before) : -1;
  rest.splice(at >= 0 ? at : rest.length, 0, key);
  return rest;
}

/**
 * Consola → Modificar Landing → Editar en vivo: a la izquierda el panel (bloques, formulario de la
 * sección o textos fijos), a la derecha la landing real en un iframe que cambia con cada letra.
 * Todo queda en borrador hasta «Publicar cambios», que publica orden, textos y secciones juntos.
 */
export function LiveEditor({ onDirtyChange }: { onDirtyChange?: (dirty: boolean) => void }) {
  const { toast, toasts } = useToasts();
  const [data, setData] = useState<Payload | null>(null);
  const [error, setError] = useState(false);
  const [reload, setReload] = useState(0);
  // Borrador local (lo que se ve en la página): orden, textos y secciones editadas sin guardar.
  const [blocks, setBlocks] = useState<Blocks>({ order: [], hidden: [] });
  const [blocksDirty, setBlocksDirty] = useState(false);
  const [texts, setTexts] = useState<Texts>({});
  const [textsDirty, setTextsDirty] = useState(false);
  const [edits, setEdits] = useState<Record<string, { name: string; draft: Obj }>>({});
  const [errors, setErrors] = useState<Record<string, Errors>>({});
  const [sel, setSel] = useState<Selection>({ kind: "list" });
  const [lang, setLang] = useState<Lang>("es");
  const [theme, setTheme] = useState<"light" | "dark">("light");
  const [device, setDevice] = useState<Device>("desktop");
  const [pane, setPane] = useState<"panel" | "page">("panel");
  /** Página completa: la vista ocupa toda la pantalla, con lo que aún no se guardó. */
  const [full, setFull] = useState(false);
  const [busy, setBusy] = useState(false);
  const [creating, setCreating] = useState(false);
  const [confirm, setConfirm] = useState<null | { kind: "delete"; section: AdminSection } | { kind: "discard" }>(null);
  const [ready, setReady] = useState(false);
  const frame = useRef<HTMLIFrameElement>(null);
  const [draggingKey, setDraggingKey] = useState<string | null>(null);
  const listRef = useRef<HTMLUListElement>(null);
  const [dropAt, setDropAt] = useState<string | null>(null);

  useEffect(() => {
    queueMicrotask(() => setTheme(document.documentElement.dataset.theme === "dark" ? "dark" : "light"));
  }, []);

  useEffect(() => {
    let cancelled = false;
    async function load() {
      try {
        const res = await apiFetch<Payload>("/v1/superadmin/landing/sections");
        if (cancelled) return;
        setData(res);
        setBlocks({ order: fullOrder(res.blocks, res.data), hidden: currentBlocks(res.blocks)?.hidden ?? [] });
        setTexts(res.texts.draft);
        setBlocksDirty(false);
        setTextsDirty(false);
        setEdits({});
        setError(false);
      } catch {
        if (!cancelled) setError(true);
      }
    }
    void load();
    return () => { cancelled = true; };
  }, [reload]);

  const sections = useMemo(() => data?.data ?? [], [data]);
  const byKey = useMemo(() => new Map(sections.map((s) => [s.key, s])), [sections]);
  const byId = useMemo(() => new Map(sections.map((s) => [s.id, s])), [sections]);
  const hidden = useMemo(() => new Set(blocks.hidden), [blocks.hidden]);
  const dirty = blocksDirty || textsDirty || Object.keys(edits).length > 0;
  const nameOf = useCallback((key: string) => {
    const s = byKey.get(key);
    return s ? (edits[s.id]?.name ?? s.name) : FIXED_NAME[key] ?? key;
  }, [byKey, edits]);
  const names = useMemo(() => Object.fromEntries(blocks.order.map((k) => [k, nameOf(k)])), [blocks.order, nameOf]);

  // Algo guardado como borrador que los visitantes todavía no ven.
  const unpublished = Boolean(data) && (
    !sameJson(data?.blocks ?? null, data?.blocks_published ?? null) && data?.blocks !== null
    || sortedPairs(data?.texts.draft ?? {}) !== sortedPairs(data?.texts.published ?? {})
    || sections.some((s) => s.status !== "PUBLISHED")
  );

  useEffect(() => { onDirtyChange?.(dirty); }, [dirty, onDirtyChange]);
  useEffect(() => {
    if (!dirty) return;
    const warn = (e: BeforeUnloadEvent) => { e.preventDefault(); };
    window.addEventListener("beforeunload", warn);
    return () => window.removeEventListener("beforeunload", warn);
  }, [dirty]);

  // ---- La página (iframe) ----

  const selectedBlock = sel.kind === "section" ? byId.get(sel.id)?.key ?? null : sel.kind === "texts" && blocks.order.includes(sel.group) ? sel.group : null;

  const landingData: LandingData = useMemo(() => ({
    preview: true,
    blocks,
    sections: sections.map((s) => ({ key: s.key, type: s.type, content: liveContent(edits[s.id]?.draft ?? s.draft) })),
    texts,
  }), [blocks, sections, edits, texts]);

  const send = useCallback((m: ToLanding) => {
    frame.current?.contentWindow?.postMessage(m, window.location.origin);
  }, []);

  useEffect(() => {
    if (!ready || !data) return;
    send({ type: "landing-live:state", data: landingData, lang, theme, names, selected: selectedBlock });
  }, [ready, data, landingData, lang, theme, names, selectedBlock, send]);

  const openBlock = useCallback((key: string, focus: string | null = null) => {
    const s = byKey.get(key);
    if (s) { setSel({ kind: "section", id: s.id }); return; }
    if (!LANDING_TEXTS.some((t) => t.group === key)) {
      toast(key === "precios" ? "Los precios salen de Planes: este bloque no tiene textos propios que editar aquí." : `«${FIXED_NAME[key] ?? key}» no tiene textos editables.`, "warning");
      return;
    }
    setSel({ kind: "texts", group: key, focus });
  }, [byKey, toast]);

  const changeOrder = useCallback((next: Blocks) => { setBlocks(next); setBlocksDirty(true); }, []);

  useEffect(() => {
    if (!full) return;
    const onKey = (e: KeyboardEvent) => { if (e.key === "Escape") setFull(false); };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [full]);

  useEffect(() => {
    const onMessage = (e: MessageEvent) => {
      if (!isLiveMessage<FromLanding>(e, frame.current?.contentWindow ?? null)) return;
      const m = e.data;
      if (m.type === "landing-live:ready") setReady(true);
      else if (m.type === "landing-live:select") {
        setPane("panel");
        setFull(false);
        if (m.text && GROUP_OF[m.text]) setSel({ kind: "texts", group: GROUP_OF[m.text], focus: m.text });
        else if (m.block) openBlock(m.block);
      } else if (m.type === "landing-live:move") {
        setBlocks((b) => ({ ...b, order: moveBefore(b.order, m.key, m.before) }));
        setBlocksDirty(true);
      } else if (m.type === "landing-live:step") {
        setBlocks((b) => {
          const visible = b.order.filter((k) => !b.hidden.includes(k));
          const i = visible.indexOf(m.key);
          const j = i + m.d;
          if (i < 0 || j < 0 || j >= visible.length) return b;
          const before = m.d < 0 ? visible[j] : visible[j + 1] ?? null;
          return { ...b, order: moveBefore(b.order, m.key, before) };
        });
        setBlocksDirty(true);
      } else if (m.type === "landing-live:hide") {
        setBlocks((b) => ({ ...b, hidden: [...new Set([...b.hidden, m.key])] }));
        setBlocksDirty(true);
        toast(`«${nameOf(m.key)}» quedó oculto. Vuelve a mostrarlo con el ojo, en la lista de bloques.`, "success");
      }
    };
    window.addEventListener("message", onMessage);
    return () => window.removeEventListener("message", onMessage);
  }, [openBlock, nameOf, toast]);

  useEffect(() => {
    if (!ready || !selectedBlock) return;
    // Un momento después: una sección recién creada aún no está en la página.
    const t = window.setTimeout(() => send({ type: "landing-live:scroll", key: selectedBlock }), 250);
    return () => window.clearTimeout(t);
    // Solo al elegir otro bloque, no con cada letra.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [ready, selectedBlock]);

  // ---- Guardar y publicar ----

  async function saveAll(quiet = false): Promise<boolean> {
    let ok = true;
    const nextErrors: Record<string, Errors> = { ...errors };
    for (const [id, edit] of Object.entries(edits)) {
      const s = byId.get(id);
      if (!s) continue;
      try {
        const saved = await apiFetch<AdminSection>(`/v1/superadmin/landing/sections/${id}`, {
          method: "PUT", body: JSON.stringify({ name: edit.name, draft: edit.draft, lock_version: s.lock_version }),
        });
        setData((d) => (d ? { ...d, data: d.data.map((x) => (x.id === id ? saved : x)) } : d));
        // Si siguió escribiendo mientras se guardaba, lo nuevo queda pendiente.
        setEdits((e) => (e[id] !== edit ? e : omit(e, id)));
        delete nextErrors[id];
      } catch (err) {
        ok = false;
        nextErrors[id] = errorsOf(err);
        toast(`«${edit.name}»: ${firstError(err, "no se pudo guardar.")}`, "danger");
      }
    }
    setErrors(nextErrors);
    if (textsDirty) {
      try {
        const res = await apiFetch<{ draft: Texts; published: Texts }>("/v1/superadmin/landing/texts", { method: "PUT", body: JSON.stringify({ texts }) });
        setData((d) => (d ? { ...d, texts: res } : d));
        setTextsDirty(false);
      } catch (err) {
        ok = false;
        toast(firstError(err, "No se pudieron guardar los textos."), "danger");
      }
    }
    if (blocksDirty) {
      try {
        const res = await apiFetch<{ blocks: Blocks }>("/v1/superadmin/landing-blocks", { method: "PUT", body: JSON.stringify(blocks) });
        setData((d) => (d ? { ...d, blocks: res.blocks } : d));
        setBlocksDirty(false);
      } catch (err) {
        ok = false;
        toast(firstError(err, "No se pudo guardar el orden."), "danger");
      }
    }
    if (ok && !quiet) toast("Borrador guardado. Los visitantes siguen viendo lo publicado.", "success");
    return ok;
  }

  async function run(fn: () => Promise<void>) {
    setBusy(true);
    try { await fn(); } finally { setBusy(false); }
  }

  const publishAll = () => run(async () => {
    if (!(await saveAll(true))) return;
    try {
      const res = await apiFetch<{ published: number; skipped: { id: string; name: string; errors: Errors }[] }>("/v1/superadmin/landing/publish", { method: "POST" });
      setReload((n) => n + 1);
      setErrors(Object.fromEntries(res.skipped.map((s) => [s.id, s.errors])));
      if (res.skipped.length) {
        const first = res.skipped[0];
        toast(`Publicado, salvo ${res.skipped.length === 1 ? `«${first.name}»` : `${res.skipped.length} secciones`}: ${Object.values(first.errors)[0]?.[0] ?? "le falta algo obligatorio"}`, "warning");
        setSel({ kind: "section", id: first.id });
        setPane("panel");
      } else {
        toast(res.published ? "Cambios publicados: ya los ven los visitantes." : "No había cambios por publicar.", "success");
      }
    } catch (err) {
      toast(firstError(err, "No se pudo publicar."), "danger");
    }
  });

  const discardAll = () => run(async () => {
    try {
      await apiFetch("/v1/superadmin/landing/discard", { method: "POST" });
      setErrors({});
      setConfirm(null);
      setReload((n) => n + 1);
      toast("Cambios descartados: todo volvió a lo publicado.", "success");
    } catch (err) {
      toast(firstError(err, "No se pudieron descartar los cambios."), "danger");
    }
  });

  async function sectionAction(s: AdminSection, path: "unpublish" | "delete") {
    await run(async () => {
      try {
        if (path === "delete") {
          await apiFetch(`/v1/superadmin/landing/sections/${s.id}`, { method: "DELETE" });
          setData((d) => (d ? { ...d, data: d.data.filter((x) => x.id !== s.id) } : d));
          setBlocks((b) => ({ order: b.order.filter((k) => k !== s.key), hidden: b.hidden.filter((k) => k !== s.key) }));
          setEdits((e) => omit(e, s.id));
          setSel({ kind: "list" });
          setConfirm(null);
          toast(`Sección «${s.name}» borrada.`, "success");
        } else {
          const saved = await apiFetch<AdminSection>(`/v1/superadmin/landing/sections/${s.id}/unpublish`, { method: "POST" });
          setData((d) => (d ? { ...d, data: d.data.map((x) => (x.id === s.id ? saved : x)) } : d));
          toast("Sección despublicada: ya no se ve en la landing. Sigue aquí como borrador.", "success");
        }
      } catch (err) {
        toast(firstError(err, "No se pudo completar la acción."), "danger");
      }
    });
  }

  // ---- Panel ----

  function editSection(s: AdminSection, next: { name?: string; draft?: Obj }) {
    setEdits((e) => {
      const cur = e[s.id] ?? { name: s.name, draft: s.draft };
      return { ...e, [s.id]: { name: next.name ?? cur.name, draft: next.draft ?? cur.draft } };
    });
  }

  function setText(key: string, value: string) {
    setTexts((t) => {
      const next = { ...t, [key]: { ...(t[key] ?? { es: "", en: "" }), [lang]: value } };
      if (!next[key].es && !next[key].en) delete next[key];
      return next;
    });
    setTextsDirty(true);
  }

  /** Arrastre con puntero (mouse y dedo): la línea marca dónde quedará el bloque. */
  function startDrag(e: ReactPointerEvent, key: string) {
    e.preventDefault();
    const list = listRef.current;
    if (!list) return;
    setDraggingKey(key);
    let before: string | null = null;
    const place = (y: number) => {
      const r = list.getBoundingClientRect();
      if (y < r.top + 30) list.scrollTop -= 14;
      else if (y > r.bottom - 30) list.scrollTop += 14;
      const items = Array.from(list.querySelectorAll<HTMLElement>("li[data-key]")).filter((li) => li.dataset.key !== key);
      const next = items.find((li) => { const b = li.getBoundingClientRect(); return b.top + b.height / 2 > y; });
      before = next?.dataset.key ?? null;
      setDropAt(before ?? "__end");
    };
    place(e.clientY);
    const move = (ev: PointerEvent) => place(ev.clientY);
    const end = (commit: boolean) => {
      window.removeEventListener("pointermove", move);
      window.removeEventListener("pointerup", up);
      window.removeEventListener("pointercancel", cancel);
      setDraggingKey(null);
      setDropAt(null);
      if (commit && before !== key) {
        setBlocks((b) => ({ ...b, order: moveBefore(b.order, key, before) }));
        setBlocksDirty(true);
      }
    };
    const up = () => end(true);
    const cancel = () => end(false);
    window.addEventListener("pointermove", move);
    window.addEventListener("pointerup", up);
    window.addEventListener("pointercancel", cancel);
  }

  const statusText = dirty ? "Cambios sin guardar" : unpublished ? "Borrador guardado, sin publicar" : "Todo publicado";

  if (error) return <LoadError text="No se pudo cargar la landing." onRetry={() => setReload((n) => n + 1)} />;

  const current = sel.kind === "section" ? byId.get(sel.id) ?? null : null;
  const iframeSrc = "/?preview=1&live=1";

  const panel = (
    <div className="flex h-full min-h-0 flex-col">
      {sel.kind === "list" || (sel.kind === "section" && !current) ? (
        <>
          <div className="flex items-center justify-between gap-2 border-b border-[color:var(--app-border)] px-3.5 py-2.5">
            <b className="text-[13.5px]">Bloques de la landing</b>
            <Btn size="sm" onClick={() => setCreating(true)} disabled={!data || sections.length >= (data?.max ?? 30)}><Plus size={14} /> Nueva sección</Btn>
          </div>
          <p className="app-muted px-3.5 pt-2.5 text-[12.5px]">Arrastra para ordenar (aquí o sobre la página). Pulsa un bloque, o cualquier texto de la página, para editarlo.</p>
          <ul ref={listRef} className="min-h-0 flex-1 overflow-y-auto px-2 py-2" aria-label="Bloques de la landing">
            {blocks.order.map((key, i) => {
              const s = byKey.get(key);
              const isHidden = hidden.has(key);
              return (
                <li key={key} data-key={key}
                  className={`group flex items-center gap-1 rounded-[8px] border-t-2 px-1 py-0.5 ${dropAt === key ? "border-[color:var(--p-accent,#1B8FC9)]" : "border-transparent"} ${dropAt === "__end" && i === blocks.order.length - 1 ? "border-b-2 border-b-[color:var(--p-accent,#1B8FC9)]" : ""} ${draggingKey === key ? "opacity-50" : ""} hover:bg-[var(--app-surface-muted)]`}>
                  <span className="app-muted -my-0.5 cursor-grab touch-none self-stretch px-1 py-2" title="Arrastrar para mover" aria-hidden onPointerDown={(e) => startDrag(e, key)}><GripVertical size={15} /></span>
                  <button type="button" onClick={() => openBlock(key)} className={`min-w-0 flex-1 py-1.5 text-left ${isHidden ? "opacity-55" : ""}`}>
                    <span className="block truncate text-[13.5px] font-medium">{nameOf(key)}</span>
                    <small className="app-muted block truncate text-[11.5px]">
                      {s ? `${MODEL_BY_TYPE[s.type]?.label ?? s.type}${edits[s.id] ? " · sin guardar" : ` · ${STATUS[s.status][0]}`}` : "Bloque fijo"}{isHidden ? " · oculto" : ""}
                    </small>
                  </button>
                  <span className="flex opacity-80 group-hover:opacity-100">
                    <Btn variant="ghost" size="sm" disabled={i === 0} onClick={() => changeOrder({ ...blocks, order: moveBefore(blocks.order, key, blocks.order[i - 1]) })} aria-label={`Subir «${nameOf(key)}»`} title="Subir">↑</Btn>
                    <Btn variant="ghost" size="sm" disabled={i === blocks.order.length - 1} onClick={() => changeOrder({ ...blocks, order: moveBefore(blocks.order, key, blocks.order[i + 2] ?? null) })} aria-label={`Bajar «${nameOf(key)}»`} title="Bajar">↓</Btn>
                    <Btn variant="ghost" size="sm" aria-pressed={!isHidden} onClick={() => changeOrder({ ...blocks, hidden: isHidden ? blocks.hidden.filter((k) => k !== key) : [...blocks.hidden, key] })}
                      aria-label={isHidden ? `Mostrar «${nameOf(key)}»` : `Ocultar «${nameOf(key)}»`} title={isHidden ? "Mostrar" : "Ocultar"}>
                      {isHidden ? <EyeOff size={15} /> : <Eye size={15} />}
                    </Btn>
                  </span>
                </li>
              );
            })}
          </ul>
          <div className="border-t border-[color:var(--app-border)] px-3.5 py-2.5">
            <TextsLink onOpen={(g) => setSel({ kind: "texts", group: g, focus: null })} />
          </div>
        </>
      ) : (
        <>
          <div className="flex items-center gap-2 border-b border-[color:var(--app-border)] px-2 py-2">
            <Btn variant="ghost" size="sm" onClick={() => setSel({ kind: "list" })} aria-label="Volver a los bloques"><ArrowLeft size={15} /> Bloques</Btn>
            <b className="min-w-0 flex-1 truncate text-[13.5px]">
              {current ? (edits[current.id]?.name ?? current.name) : LANDING_TEXT_GROUPS[(sel as { group: string }).group] ?? ""}
            </b>
            <LangSwitch lang={lang} onChange={setLang} />
          </div>
          <div className="min-h-0 flex-1 overflow-y-auto px-3.5 py-3">
            {current ? (
              <div className="grid gap-3.5">
                <div className="flex flex-wrap items-center gap-2 text-[12.5px]">
                  <Badge tone={STATUS[current.status][1]}>{STATUS[current.status][0]}</Badge>
                  <span className="app-muted">{MODEL_BY_TYPE[current.type]?.label}</span>
                  {current.missing_en && <Badge tone="warning">Falta el inglés</Badge>}
                </div>
                {errors[current.id] && Object.keys(errors[current.id]).length > 0 && <Notice tone="warn">Revisa los campos marcados: sin ellos esta sección no se publica.</Notice>}
                <NameAndBackground narrow name={edits[current.id]?.name ?? current.name} onName={(v) => editSection(current, { name: v })}
                  draft={edits[current.id]?.draft ?? current.draft} onDraft={(d) => editSection(current, { draft: d })} />
                <SectionFields type={current.type} draft={edits[current.id]?.draft ?? current.draft} onDraft={(d) => editSection(current, { draft: d })}
                  lang={lang} errors={errors[current.id] ?? {}} icons={data?.icons ?? []} toast={toast} />
                <div className="flex flex-wrap gap-2 border-t border-[color:var(--app-border)] pt-3">
                  {current.status === "DRAFT"
                    ? <Btn variant="danger-ghost" onClick={() => setConfirm({ kind: "delete", section: current })} disabled={busy}><Trash2 size={15} /> Borrar sección</Btn>
                    : <Btn variant="ghost" onClick={() => sectionAction(current, "unpublish")} disabled={busy}><EyeOff size={15} /> Despublicar</Btn>}
                </div>
              </div>
            ) : sel.kind === "texts" ? (
              <TextsGroup group={sel.group} focus={sel.focus} lang={lang} texts={texts} published={data?.texts.published ?? {}} onChange={setText} />
            ) : null}
          </div>
        </>
      )}
    </div>
  );

  return (
    <div className="grid gap-2.5">
      {/* Barra: vista, idioma, tema y acciones */}
      <div className="flex flex-wrap items-center gap-2 rounded-[12px] border border-[color:var(--app-border)] bg-[var(--app-surface)] px-2.5 py-2">
        <div role="group" aria-label="Tamaño de la vista" className="flex rounded-[8px] border border-[color:var(--app-border)] p-0.5">
          {([["desktop", Laptop, "Computadora"], ["tablet", Tablet, "Tablet"], ["mobile", Smartphone, "Celular"]] as const).map(([d, Icon, label]) => (
            <button key={d} type="button" aria-pressed={device === d} title={label} aria-label={label} onClick={() => { setDevice(d); setPane("page"); }}
              className={`grid h-8 w-9 place-items-center rounded-[6px] ${device === d ? "bg-[var(--p-brand-soft)] text-[color:var(--p-brand-text)]" : "app-muted"}`}>
              <Icon size={16} />
            </button>
          ))}
        </div>
        <LangSwitch lang={lang} onChange={setLang} />
        <Btn variant="ghost" size="sm" onClick={() => setTheme((t) => (t === "dark" ? "light" : "dark"))} aria-label={theme === "dark" ? "Ver la página en modo claro" : "Ver la página en modo oscuro"} title="Modo claro u oscuro de la página">
          {theme === "dark" ? <Sun size={15} /> : <Moon size={15} />}
        </Btn>
        <Btn variant="ghost" size="sm" onClick={() => setFull(true)} aria-label="Ver la página completa" title="Ver la página completa">
          <Maximize2 size={15} />
        </Btn>
        <span className={`mr-auto text-[12.5px] ${dirty ? "text-[color:var(--p-warning-text)]" : "app-muted"}`} role="status">{statusText}</span>
        {(dirty || unpublished) && <Btn variant="ghost" size="sm" onClick={() => setConfirm({ kind: "discard" })} disabled={busy}><RotateCcw size={14} /> Descartar</Btn>}
        <Btn variant="secondary" size="sm" onClick={() => run(async () => { await saveAll(); })} disabled={busy || !dirty}><Save size={14} /> Guardar borrador</Btn>
        <Btn size="sm" onClick={publishAll} disabled={busy || (!dirty && !unpublished)}><Send size={14} /> Publicar cambios</Btn>
      </div>

      {/* En pantallas angostas, panel y página se alternan */}
      <div role="tablist" aria-label="Editor" className="flex gap-1 lg:hidden">
        {([["panel", "Panel"], ["page", "Página"]] as const).map(([k, label]) => (
          <button key={k} role="tab" type="button" aria-selected={pane === k} onClick={() => setPane(k)}
            className={`flex-1 rounded-[8px] border px-3 py-1.5 text-[13px] font-medium ${pane === k ? "border-[color:var(--p-accent,#1B8FC9)] bg-[var(--p-brand-soft)] text-[color:var(--p-brand-text)]" : "border-[color:var(--app-border)]"}`}>
            {label}
          </button>
        ))}
      </div>

      <div className="grid h-[calc(100dvh-210px)] min-h-[520px] gap-2.5 lg:grid-cols-[minmax(320px,380px)_1fr]">
        <aside className={`${pane === "panel" ? "block" : "hidden"} min-h-0 overflow-hidden rounded-[12px] border border-[color:var(--app-border)] bg-[var(--app-surface)] lg:block`} aria-label="Panel de edición">
          {data ? panel : <p className="app-muted p-4 text-[13px]">Cargando…</p>}
        </aside>
        {/* El mismo marco pasa a ocupar toda la pantalla: no se recarga ni pierde lo que no se guardó. */}
        <div role={full ? "dialog" : undefined} aria-modal={full || undefined} aria-label={full ? "Página completa" : undefined}
          className={full
            ? "fixed inset-0 z-[120] flex flex-col bg-[var(--app-surface-muted)]"
            : `${pane === "page" ? "flex" : "hidden"} min-h-0 flex-col overflow-hidden rounded-[12px] border border-[color:var(--app-border)] bg-[var(--app-surface-muted)] lg:flex`}>
          {full && (
            <div className="flex flex-wrap items-center gap-2 border-b border-[color:var(--app-border)] bg-[var(--app-surface)] px-3 py-2">
              <div role="group" aria-label="Tamaño de la vista" className="flex rounded-[8px] border border-[color:var(--app-border)] p-0.5">
                {([["desktop", Laptop, "Computadora"], ["tablet", Tablet, "Tablet"], ["mobile", Smartphone, "Celular"]] as const).map(([d, Icon, label]) => (
                  <button key={d} type="button" aria-pressed={device === d} title={label} aria-label={label} onClick={() => setDevice(d)}
                    className={`grid h-8 w-9 place-items-center rounded-[6px] ${device === d ? "bg-[var(--p-brand-soft)] text-[color:var(--p-brand-text)]" : "app-muted"}`}>
                    <Icon size={16} />
                  </button>
                ))}
              </div>
              <LangSwitch lang={lang} onChange={setLang} />
              <span className={`mr-auto text-[12.5px] ${dirty ? "text-[color:var(--p-warning-text)]" : "app-muted"}`}>{statusText}</span>
              <Btn variant="secondary" size="sm" onClick={() => setFull(false)}><Minimize2 size={14} /> Volver al editor</Btn>
            </div>
          )}
          <div className="flex min-h-0 flex-1 justify-center">
            <iframe ref={frame} src={iframeSrc} title="Vista de la landing (en vivo)"
              className="h-full border-0 bg-white transition-[width]" style={{ width: DEVICE_WIDTH[device], maxWidth: "100%" }} />
          </div>
        </div>
      </div>

      {creating && data && (
        <NewSection order={blocks.order} names={names} onClose={() => setCreating(false)} toast={toast}
          onCreated={(s, after) => {
            setCreating(false);
            setData((d) => (d ? { ...d, data: [...d.data, s] } : d));
            // La API ya la ubicó en su orden en borrador; aquí se respeta el orden que se está editando.
            setBlocks((b) => {
              const cta = b.order.indexOf("cta");
              const order = b.order.slice();
              order.splice(after && order.includes(after) ? order.indexOf(after) + 1 : cta >= 0 ? cta : order.length, 0, s.key);
              return { ...b, order };
            });
            setBlocksDirty(true);
            setSel({ kind: "section", id: s.id });
          }} />
      )}
      {confirm?.kind === "delete" && (
        <Modal title="Borrar sección" size="sm" onClose={() => setConfirm(null)}
          footer={<><Btn variant="ghost" onClick={() => setConfirm(null)}>Cancelar</Btn><Btn variant="danger" onClick={() => sectionAction(confirm.section, "delete")} disabled={busy}><Trash2 size={15} /> Borrar</Btn></>}>
          <Notice tone="warn">Se borrará la sección «{confirm.section.name}» con sus textos. No se puede deshacer (queda en la auditoría).</Notice>
        </Modal>
      )}
      {confirm?.kind === "discard" && (
        <Modal title="Descartar cambios" size="sm" onClose={() => setConfirm(null)}
          footer={<><Btn variant="ghost" onClick={() => setConfirm(null)}>Cancelar</Btn><Btn variant="danger" onClick={discardAll} disabled={busy}><RotateCcw size={15} /> Descartar</Btn></>}>
          <Notice tone="warn">El orden, los textos y las secciones vuelven a lo publicado, y se pierde lo que no se publicó (también lo guardado como borrador). Las secciones nunca publicadas siguen como borrador.</Notice>
        </Modal>
      )}
      {toasts}
    </div>
  );
}

function LangSwitch({ lang, onChange }: { lang: Lang; onChange: (l: Lang) => void }) {
  return (
    <div role="group" aria-label="Idioma" className="flex rounded-[8px] border border-[color:var(--app-border)] p-0.5">
      {(["es", "en"] as Lang[]).map((l) => (
        <button key={l} type="button" aria-pressed={lang === l} onClick={() => onChange(l)} title={l === "es" ? "Castellano" : "Inglés"}
          className={`h-7 rounded-[6px] px-2 text-[12px] font-semibold uppercase ${lang === l ? "bg-[var(--p-brand-soft)] text-[color:var(--p-brand-text)]" : "app-muted"}`}>
          {l}
        </button>
      ))}
    </div>
  );
}

/** Acceso a los textos que no están en un bloque ordenable (anuncio, portada y pie). */
function TextsLink({ onOpen }: { onOpen: (group: string) => void }) {
  const loose = Object.entries(LANDING_TEXT_GROUPS).filter(([g]) => !FIXED_NAME[g]);
  return (
    <div className="flex flex-wrap items-center gap-1.5 text-[12.5px]">
      <span className="app-muted">Textos de</span>
      {loose.map(([g, title]) => <Btn key={g} variant="secondary" size="sm" onClick={() => onOpen(g)}>{title}</Btn>)}
    </div>
  );
}

function TextsGroup({ group, focus, lang, texts, published, onChange }: {
  group: string; focus: string | null; lang: Lang; texts: Texts; published: Texts; onChange: (key: string, value: string) => void;
}) {
  const box = useRef<HTMLDivElement>(null);
  useEffect(() => {
    if (!focus) return;
    const el = box.current?.querySelector<HTMLElement>(`[data-key="${focus}"]`);
    el?.scrollIntoView({ block: "center" });
    el?.focus({ preventScroll: true });
  }, [focus, group]);
  return (
    <div ref={box} className="grid gap-3">
      <p className="app-muted text-[12.5px]">Vacío = el texto de siempre (en gris). {group === "hero" ? "Entre asteriscos (*así*) va resaltado. " : ""}{lang === "en" ? "Sin inglés se muestra el castellano." : ""}</p>
      {LANDING_TEXTS.filter((t) => t.group === group).map((t) => {
        const v = texts[t.key] ?? { es: "", en: "" };
        const changed = JSON.stringify(texts[t.key] ?? null) !== JSON.stringify(published[t.key] ?? null);
        const placeholder = lang === "es" ? t.es : v.es || englishDefault(t.es);
        const props = {
          "data-key": t.key, className: t.es.length > 70 ? `${INPUT} min-h-[78px]` : INPUT, maxLength: 600, value: v[lang], placeholder,
          onChange: (e: { target: { value: string } }) => onChange(t.key, e.target.value),
        };
        return (
          <Field key={t.key} label={`${t.label}${changed ? " · sin publicar" : ""}`}>
            {t.es.length > 70 ? <textarea {...props} /> : <input {...props} />}
          </Field>
        );
      })}
    </div>
  );
}

