"use client";

import { useEffect, useState } from "react";
import { Eye, EyeOff, Plus, Save, Trash2 } from "lucide-react";
import { ApiError, apiFetch } from "@/lib/api";
import { dateTime } from "@/lib/crm";
import type { ExportColumn } from "@/lib/export-table";
import { Badge, Btn, Card, Field, INPUT, Kpi, Kpis, LoadError, Modal, Notice, PageHead, Screen, useToasts } from "@/components/ui/proto";
import { ClientTable, type ClientColumn } from "@/components/superadmin/ClientTable";

interface Metric { value: string; label: string }
interface LandingCase {
  id: string; author_name: string; author_detail: string; quote: string; metrics: Metric[]; initials: string;
  position: number; published: boolean; consent_confirmed: boolean; updated_at: string;
}
type Draft = Omit<LandingCase, "id" | "initials" | "updated_at"> & { id: string | null };

const EMPTY: Draft = { id: null, author_name: "", author_detail: "", quote: "", metrics: [], position: 1, published: false, consent_confirmed: false };

/** Consola → Casos: los testimonios de clientes del bloque «Casos» de la landing. */
export function LandingCasesView() {
  const { toast, toasts } = useToasts();
  const [rows, setRows] = useState<LandingCase[] | null>(null);
  const [shown, setShown] = useState(3);
  const [error, setError] = useState(false);
  const [draft, setDraft] = useState<Draft | null>(null);
  const [confirmDelete, setConfirmDelete] = useState<LandingCase | null>(null);
  const [busy, setBusy] = useState(false);
  const [reload, setReload] = useState(0);

  useEffect(() => {
    let cancelled = false;
    async function load() {
      try {
        const res = await apiFetch<{ data: LandingCase[]; shown: number }>("/v1/superadmin/landing-cases");
        if (!cancelled) { setRows(res.data); setShown(res.shown); setError(false); }
      } catch {
        if (!cancelled) setError(true);
      }
    }
    void load();
    return () => { cancelled = true; };
  }, [reload]);

  const published = (rows ?? []).filter((r) => r.published);
  const onLanding = new Set(published.slice(0, shown).map((r) => r.id));

  function newCase() {
    setDraft({ ...EMPTY, position: Math.max(0, ...(rows ?? []).map((r) => r.position)) + 1 });
  }

  async function save() {
    if (!draft) return;
    setBusy(true);
    try {
      const { id, ...body } = draft;
      await apiFetch(id ? `/v1/superadmin/landing-cases/${id}` : "/v1/superadmin/landing-cases", { method: id ? "PUT" : "POST", body: JSON.stringify(body) });
      toast(draft.published ? "Caso guardado y publicado en la landing" : "Caso guardado como borrador", "success");
      setDraft(null);
      setReload((n) => n + 1);
    } catch (err) {
      toast(err instanceof ApiError ? (err.errors && Object.values(err.errors)[0]?.[0]) || err.message : "No se pudo guardar el caso.", "danger");
    } finally {
      setBusy(false);
    }
  }

  async function remove() {
    if (!confirmDelete) return;
    setBusy(true);
    try {
      await apiFetch(`/v1/superadmin/landing-cases/${confirmDelete.id}`, { method: "DELETE" });
      toast("Caso borrado", "success");
      setConfirmDelete(null);
      setReload((n) => n + 1);
    } catch {
      toast("No se pudo borrar el caso.", "danger");
    } finally {
      setBusy(false);
    }
  }

  const setMetric = (i: number, key: keyof Metric, value: string) =>
    draft && setDraft({ ...draft, metrics: draft.metrics.map((m, j) => (j === i ? { ...m, [key]: value } : m)) });

  const cols: ClientColumn<LandingCase>[] = [
    { label: "Orden", sortValue: (r) => r.position, render: (r) => r.position },
    { label: "Quién lo dice", sortValue: (r) => r.author_name, render: (r) => <div className="min-w-[170px]"><strong className="font-semibold">{r.author_name}</strong><small className="app-muted block text-xs">{r.author_detail}</small></div> },
    { label: "Testimonio", sortValue: (r) => r.quote, render: (r) => <span className="line-clamp-2 block min-w-[260px] max-w-[460px]">{r.quote}</span> },
    { label: "Cifras", sortValue: (r) => r.metrics.length, render: (r) => (r.metrics.length ? r.metrics.map((m) => `${m.value} ${m.label}`).join(" · ") : <span className="app-muted">—</span>) },
    {
      label: "Estado", sortValue: (r) => (onLanding.has(r.id) ? 0 : r.published ? 1 : 2),
      render: (r) => (onLanding.has(r.id) ? <Badge tone="success">En la landing</Badge> : r.published ? <Badge tone="warning">Publicado, fuera de los {shown} primeros</Badge> : <Badge tone="muted">Borrador</Badge>),
    },
    { label: "Actualizado", sortValue: (r) => r.updated_at, render: (r) => dateTime(r.updated_at) },
  ];
  const exportCols: ExportColumn<LandingCase>[] = [
    { label: "Orden", value: (r) => r.position, width: 8, kind: "center" },
    { label: "Quién lo dice", value: (r) => r.author_name, width: 26 },
    { label: "Rubro y ciudad", value: (r) => r.author_detail, width: 28 },
    { label: "Testimonio", value: (r) => r.quote, width: 60 },
    { label: "Cifras", value: (r) => r.metrics.map((m) => `${m.value} ${m.label}`).join(" · "), width: 30 },
    { label: "Estado", value: (r) => (onLanding.has(r.id) ? "En la landing" : r.published ? "Publicado" : "Borrador"), width: 16, kind: "center" },
    { label: "Autorización del cliente", value: (r) => (r.consent_confirmed ? "Sí" : "No"), width: 14, kind: "center" },
  ];

  return (
    <Screen>
      <PageHead title="Casos" sub={`Testimonios de clientes del bloque «Casos» de la landing: se muestran los ${shown} primeros publicados por orden (el primero, destacado). Sin casos publicados, el bloque no aparece.`}
        actions={<Btn onClick={newCase}><Plus size={15} /> Nuevo caso</Btn>} />
      <Kpis>
        <Kpi label="En la landing" value={rows ? String(onLanding.size) : "—"} icon={<Eye size={22} />} tone="success" />
        <Kpi label="Publicados" value={rows ? String(published.length) : "—"} icon={<Eye size={22} />} />
        <Kpi label="Borradores" value={rows ? String((rows ?? []).length - published.length) : "—"} icon={<EyeOff size={22} />} tone="warning" />
      </Kpis>
      {error ? <Card><LoadError text="No se pudieron cargar los casos." onRetry={() => setReload((n) => n + 1)} /></Card> : (
        <Card flush>
          <ClientTable table="landing_cases" title="Casos de la landing" file="casos-landing" cols={cols} rows={rows ?? []} rowKey={(r) => r.id}
            exportCols={exportCols} empty="Aún no hay casos. Agrega el primero con «Nuevo caso»." toast={toast} loading={!rows}
            onRowClick={(r) => setDraft({ id: r.id, author_name: r.author_name, author_detail: r.author_detail, quote: r.quote, metrics: r.metrics, position: r.position, published: r.published, consent_confirmed: r.consent_confirmed })} />
        </Card>
      )}

      {draft && (
        <Modal title={draft.id ? "Editar caso" : "Nuevo caso"} size="lg" onClose={() => setDraft(null)}
          footer={
            <>
              {draft.id && <Btn variant="danger" onClick={() => { const r = (rows ?? []).find((x) => x.id === draft.id); if (r) { setDraft(null); setConfirmDelete(r); } }}><Trash2 size={15} /> Borrar</Btn>}
              <Btn onClick={save} disabled={busy || !draft.author_name.trim() || !draft.author_detail.trim() || !draft.quote.trim() || (draft.published && !draft.consent_confirmed)}><Save size={15} /> Guardar</Btn>
            </>
          }>
          <div className="grid gap-3">
            <div className="grid gap-3 sm:grid-cols-2">
              <Field label="Quién lo dice *" hint="Nombre o cargo: «Gerente general».">
                <input className={INPUT} value={draft.author_name} maxLength={120} onChange={(e) => setDraft({ ...draft, author_name: e.target.value })} />
              </Field>
              <Field label="Rubro y ciudad, o empresa *" hint="«Integrador de TI · Lima».">
                <input className={INPUT} value={draft.author_detail} maxLength={160} onChange={(e) => setDraft({ ...draft, author_detail: e.target.value })} />
              </Field>
            </div>
            <Field label="Testimonio *" hint={`${draft.quote.length} / 600`}>
              <textarea className={`${INPUT} min-h-[110px]`} value={draft.quote} maxLength={600} onChange={(e) => setDraft({ ...draft, quote: e.target.value })} />
            </Field>
            <div>
              <div className="mb-1.5 flex items-center justify-between"><b className="text-[13px]">Cifras (hasta 2)</b>
                {draft.metrics.length < 2 && <Btn variant="ghost" onClick={() => setDraft({ ...draft, metrics: [...draft.metrics, { value: "", label: "" }] })}><Plus size={14} /> Agregar cifra</Btn>}
              </div>
              {draft.metrics.map((m, i) => (
                <div key={i} className="mb-2 grid grid-cols-[120px_1fr_auto] gap-2">
                  <input className={INPUT} placeholder="48→26" value={m.value} maxLength={20} onChange={(e) => setMetric(i, "value", e.target.value)} aria-label={`Valor de la cifra ${i + 1}`} />
                  <input className={INPUT} placeholder="días de cobro" value={m.label} maxLength={40} onChange={(e) => setMetric(i, "label", e.target.value)} aria-label={`Descripción de la cifra ${i + 1}`} />
                  <Btn variant="ghost" onClick={() => setDraft({ ...draft, metrics: draft.metrics.filter((_, j) => j !== i) })} aria-label="Quitar cifra"><Trash2 size={14} /></Btn>
                </div>
              ))}
            </div>
            <div className="grid gap-3 sm:grid-cols-2">
              <Field label="Orden" hint="El menor va primero y destacado.">
                <input type="number" min={0} max={999} className={INPUT} value={draft.position} onChange={(e) => setDraft({ ...draft, position: Number(e.target.value) || 0 })} />
              </Field>
            </div>
            <label className="flex items-start gap-2 text-[13.5px]">
              <input type="checkbox" className="mt-0.5" checked={draft.consent_confirmed} onChange={(e) => setDraft({ ...draft, consent_confirmed: e.target.checked, published: e.target.checked && draft.published })} />
              <span>El cliente autorizó publicar este testimonio y sus cifras.</span>
            </label>
            <label className="flex items-start gap-2 text-[13.5px]">
              <input type="checkbox" className="mt-0.5" checked={draft.published} disabled={!draft.consent_confirmed} onChange={(e) => setDraft({ ...draft, published: e.target.checked })} />
              <span>Publicar en la landing{!draft.consent_confirmed ? " (requiere la autorización del cliente)" : ""}</span>
            </label>
          </div>
        </Modal>
      )}

      {confirmDelete && (
        <Modal title="Borrar caso" size="sm" onClose={() => setConfirmDelete(null)}
          footer={<><Btn variant="ghost" onClick={() => setConfirmDelete(null)}>Cancelar</Btn><Btn variant="danger" onClick={remove} disabled={busy}><Trash2 size={15} /> Borrar</Btn></>}>
          <Notice tone="warn">Se borrará el caso de «{confirmDelete.author_name}»{confirmDelete.published ? " y dejará de verse en la landing" : ""}. No se puede deshacer.</Notice>
        </Modal>
      )}
      {toasts}
    </Screen>
  );
}
