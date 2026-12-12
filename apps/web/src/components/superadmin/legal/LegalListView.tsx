"use client";

import { useEffect, useMemo, useState } from "react";
import { useRouter, useSearchParams } from "next/navigation";
import { BadgeCheck, ExternalLink, FilePlus2, PencilLine, Scale, ShieldCheck, UserCheck, Users } from "lucide-react";
import { ApiError, apiFetch } from "@/lib/api";
import { dateTime } from "@/lib/crm";
import type { ExportColumn } from "@/lib/export-table";
import { Badge, Btn, Card, INPUT, Kpi, Kpis, LoadError, Modal, Notice, PageHead, Screen, SearchInput, Tabs, useToasts } from "@/components/ui/proto";
import { ClientTable, type ClientColumn } from "@/components/superadmin/ClientTable";
import { LEGAL_STATES, LEGAL_TABS, type LegalAcceptance, type LegalList, type LegalPageSlug, type LegalVersionRow } from "@/types/legal";

const day = (iso: string) => new Date(iso).toLocaleDateString("es-PE", { dateStyle: "medium" });

function firstError(err: unknown, fallback: string) {
  if (err instanceof ApiError) return (err.errors && Object.values(err.errors)[0]?.[0]) || err.message || fallback;
  return fallback;
}

/**
 * Consola → Documentos legales: términos, privacidad, cookies y nivel de servicio. La versión
 * vigente, el borrador de la siguiente, el historial (lo publicado no se cambia) y quién aceptó
 * cada versión al registrar su empresa.
 */
export function LegalListView() {
  const router = useRouter();
  const params = useSearchParams();
  const { toast, toasts } = useToasts();
  const initial = (LEGAL_TABS.find(([k]) => k === params.get("doc"))?.[0] ?? "terminos") as LegalPageSlug;
  const [page, setPage] = useState<LegalPageSlug>(initial);
  const [list, setList] = useState<LegalList | null>(null);
  const [error, setError] = useState(false);
  const [busy, setBusy] = useState<string | null>(null);
  const [reload, setReload] = useState(0);
  const [confirmReview, setConfirmReview] = useState<LegalVersionRow | null>(null);
  const [acceptances, setAcceptances] = useState<string | null>(null);

  useEffect(() => {
    let cancelled = false;
    apiFetch<LegalList>(`/v1/superadmin/legal/${page}`)
      .then((r) => { if (!cancelled) { setList(r); setError(false); } })
      .catch(() => { if (!cancelled) setError(true); });
    return () => { cancelled = true; };
  }, [page, reload]);

  function changeTab(next: LegalPageSlug) {
    setList(null);
    setPage(next);
    router.replace(`/superadmin/legal?doc=${next}`);
  }

  async function newVersion() {
    setBusy("new");
    try {
      const v = await apiFetch<{ id: string }>(`/v1/superadmin/legal/${page}/versions`, { method: "POST" });
      router.push(`/superadmin/legal/${v.id}`);
    } catch (err) {
      toast(firstError(err, "No se pudo crear la versión."), "danger");
      setBusy(null);
    }
  }

  async function markReviewed(v: LegalVersionRow) {
    setBusy("review");
    try {
      await apiFetch(`/v1/superadmin/legal/versions/${v.id}/reviewed`, { method: "POST" });
      toast(`Versión ${v.version} marcada como revisada`);
      setConfirmReview(null);
      setReload((n) => n + 1);
    } catch (err) {
      toast(firstError(err, "No se pudo marcar como revisada."), "danger");
    } finally {
      setBusy(null);
    }
  }

  const current = list?.current ?? null;
  const cols: ClientColumn<LegalVersionRow>[] = [
    {
      label: "Versión",
      sortValue: (v) => v.version,
      render: (v) => (
        <div className="min-w-[220px]">
          <strong className="font-semibold">Versión {v.version}</strong>
          <small className="app-muted block max-w-[56ch] truncate text-xs">{v.change_summary || "Sin resumen de cambios"}</small>
        </div>
      ),
    },
    { label: "Estado", sortValue: (v) => v.status, render: (v) => <Badge tone={LEGAL_STATES[v.status][1]}>{LEGAL_STATES[v.status][0]}</Badge> },
    {
      label: "Vigencia",
      sortValue: (v) => v.published_at ?? "",
      render: (v) => (v.published_at ? `${day(v.published_at)} → ${v.replaced_at ? day(v.replaced_at) : "hoy"}` : <span className="app-muted">Sin publicar</span>),
    },
    {
      label: "Revisión legal",
      sortValue: (v) => (v.legal_reviewed ? 1 : 0),
      render: (v) => (v.status === "DRAFT" ? "—" : v.legal_reviewed ? <Badge tone="success">Revisada · {day(v.reviewed_at!)}</Badge> : <Badge tone="warning">Pendiente</Badge>),
    },
    { label: "Publicó", sortValue: (v) => v.published_by_name ?? "", render: (v) => v.published_by_name ?? "—" },
    {
      label: "Aceptaciones",
      sortValue: (v) => v.acceptances,
      render: (v) => (v.status === "DRAFT" || !list?.accepted_on_signup ? "—" : v.acceptances > 0 ? (
        <button type="button" className="font-semibold text-[color:var(--p-brand-text)] hover:underline"
          onClick={(e) => { e.stopPropagation(); setAcceptances(String(v.version)); }}>{v.acceptances}</button>
      ) : "0"),
    },
  ];
  const exportCols: ExportColumn<LegalVersionRow>[] = [
    { label: "Versión", value: (v) => v.version, width: 10, kind: "center" },
    { label: "Resumen de cambios", value: (v) => v.change_summary ?? "", width: 50 },
    { label: "Estado", value: (v) => LEGAL_STATES[v.status][0], width: 14, kind: "center" },
    { label: "Publicada", value: (v) => (v.published_at ? dateTime(v.published_at) : ""), width: 20, kind: "center" },
    { label: "Reemplazada", value: (v) => (v.replaced_at ? dateTime(v.replaced_at) : ""), width: 20, kind: "center" },
    { label: "Revisión legal", value: (v) => (v.status === "DRAFT" ? "" : v.legal_reviewed ? `Revisada (${v.reviewed_by_name ?? ""})` : "Pendiente"), width: 24 },
    { label: "Publicó", value: (v) => v.published_by_name ?? "", width: 22 },
    { label: "Aceptaciones", value: (v) => v.acceptances, width: 14, kind: "center" },
  ];

  return (
    <Screen>
      <PageHead
        title="Documentos legales"
        sub="Lo que se ve en /terminos, /privacidad, /cookies y /nivel-de-servicio. Cada cambio es una versión nueva: lo publicado no se modifica, para saber qué texto aceptó cada empresa."
        actions={list && (list.draft ? (
          <Btn onClick={() => router.push(`/superadmin/legal/${list.draft!.id}`)}><PencilLine size={15} /> Seguir con el borrador</Btn>
        ) : (
          <Btn onClick={newVersion} disabled={busy !== null}><FilePlus2 size={15} /> {busy === "new" ? "Creando…" : "Nueva versión"}</Btn>
        ))}
      />
      <Tabs value={page} onChange={(v) => changeTab(v as LegalPageSlug)} tabs={LEGAL_TABS.map(([k, label]) => [k, label, null])} />

      {error ? (
        <Card><LoadError text="No se pudieron cargar los documentos legales." onRetry={() => { setError(false); setReload((n) => n + 1); }} /></Card>
      ) : (
        <>
          {list && !current && <Notice tone="warn">No hay una versión publicada.{list.accepted_on_signup ? " El registro de empresas no funciona hasta publicar una." : ""}</Notice>}
          {current && !current.legal_reviewed && (
            <Notice tone="warn">
              <span className="flex flex-wrap items-center gap-3">
                <span>La versión {current.version} se ve en la página con el aviso «Borrador pendiente de revisión legal» hasta que el abogado la revise.</span>
                <Btn size="sm" variant="secondary" onClick={() => setConfirmReview(current)}><BadgeCheck size={14} /> Marcar revisada</Btn>
              </span>
            </Notice>
          )}
          <Kpis>
            <Kpi label="Versión vigente" value={list ? (current ? `Versión ${current.version}` : "Ninguna") : "—"} sub={current?.published_at ? `Desde el ${day(current.published_at)}` : undefined} icon={<Scale size={22} />} />
            <Kpi label="Revisión legal" value={list ? (current ? (current.legal_reviewed ? "Revisada" : "Pendiente") : "—") : "—"}
              tone={current && !current.legal_reviewed ? "warning" : "brand"}
              sub={current?.legal_reviewed ? `${day(current.reviewed_at!)}${current.reviewed_by_name ? ` · ${current.reviewed_by_name}` : ""}` : "Con aviso de borrador en la página"} icon={<ShieldCheck size={22} />} />
            {list?.accepted_on_signup !== false && (
              <>
                <Kpi label="Aceptaciones de la vigente" value={list ? String(list.totals.acceptances_current) : "—"} sub="Empresas que la aceptaron al registrarse" icon={<UserCheck size={22} />} />
                <Kpi label="Aceptaciones en total" value={list ? String(list.totals.acceptances) : "—"} sub={list ? `${list.totals.versions} versión(es) publicadas` : undefined} icon={<Users size={22} />} />
              </>
            )}
          </Kpis>
          {list && !list.accepted_on_signup && (
            <Notice>Este documento se publica en la página pero no se acepta al registrarse (se aceptan los términos y la privacidad).</Notice>
          )}
          <div className="mb-3 flex flex-wrap items-center justify-end gap-3">
            {list?.accepted_on_signup && list.totals.acceptances > 0 && (
              <Btn size="sm" variant="secondary" onClick={() => setAcceptances("")}><UserCheck size={14} /> Ver aceptaciones</Btn>
            )}
            {current && (
              <a href={`/${page}`} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1 text-[13px] font-medium text-[color:var(--p-brand-text)] hover:underline">
                Ver en la página <ExternalLink size={13} />
              </a>
            )}
          </div>
          <Card flush>
            <ClientTable
              table="legal_documents" title={`Versiones · ${list?.name ?? ""}`} file={`legal-${page}-versiones`} cols={cols} rows={list?.data ?? []}
              rowKey={(v) => v.id} exportCols={exportCols} empty="Aún no hay versiones." toast={toast} loading={!list}
              onRowClick={(v) => router.push(`/superadmin/legal/${v.id}`)}
            />
          </Card>
        </>
      )}

      {confirmReview && (
        <Modal title={`¿El abogado ya revisó la versión ${confirmReview.version}?`} size="sm" onClose={() => setConfirmReview(null)}
          footer={<><Btn variant="ghost" onClick={() => setConfirmReview(null)}>Cancelar</Btn><Btn onClick={() => markReviewed(confirmReview)} disabled={busy !== null}><BadgeCheck size={15} /> Sí, está revisada</Btn></>}>
          <p>La página deja de mostrar el aviso de borrador. Queda en la auditoría con tu nombre y no se deshace.</p>
        </Modal>
      )}
      {acceptances !== null && list && (
        <AcceptancesModal page={page} name={list.name} versions={list.data.filter((v) => v.status !== "DRAFT").map((v) => v.version)}
          initial={acceptances} toast={toast} onClose={() => setAcceptances(null)} />
      )}
      {toasts}
    </Screen>
  );
}

/** Quién aceptó qué versión al registrar su empresa: correo, empresa, RUC, fecha, IP y navegador. */
function AcceptancesModal({ page, name, versions, initial, toast, onClose }: {
  page: LegalPageSlug; name: string; versions: number[]; initial: string; toast: ReturnType<typeof useToasts>["toast"]; onClose: () => void;
}) {
  const [rows, setRows] = useState<LegalAcceptance[] | null>(null);
  const [error, setError] = useState(false);
  const [version, setVersion] = useState(initial);
  const [search, setSearch] = useState("");
  const [reload, setReload] = useState(0);

  useEffect(() => {
    apiFetch<{ data: LegalAcceptance[] }>(`/v1/superadmin/legal/${page}/acceptances?per_page=5000`)
      .then((r) => setRows(r.data)).catch(() => setError(true));
  }, [page, reload]);

  const filtered = useMemo(() => {
    const q = search.trim().toLowerCase();
    return (rows ?? []).filter((a) => (!version || String(a.version) === version)
      && (!q || `${a.email} ${a.company_name ?? ""} ${a.ruc ?? ""}`.toLowerCase().includes(q)));
  }, [rows, version, search]);

  const cols: ClientColumn<LegalAcceptance>[] = [
    {
      label: "Empresa",
      sortValue: (a) => a.company_name ?? "",
      render: (a) => (
        <div className="min-w-[200px]">
          <strong className="font-semibold">{a.company_name ?? "—"}</strong>
          <small className="app-muted block text-xs">{a.ruc ? `RUC ${a.ruc} · ` : ""}{a.email}</small>
        </div>
      ),
    },
    { label: "Versión", sortValue: (a) => a.version, render: (a) => a.version },
    { label: "Aceptó", sortValue: (a) => a.accepted_at, render: (a) => dateTime(a.accepted_at) },
    {
      label: "Desde",
      sortValue: (a) => a.ip ?? "",
      render: (a) => (
        <div className="max-w-[260px]">
          <span className="font-mono text-xs">{a.ip ?? "—"}</span>
          {a.user_agent && <small className="app-muted block truncate text-xs" title={a.user_agent}>{a.user_agent}</small>}
        </div>
      ),
    },
  ];
  const exportCols: ExportColumn<LegalAcceptance>[] = [
    { label: "Empresa", value: (a) => a.company_name ?? "", width: 34 },
    { label: "RUC", value: (a) => a.ruc ?? "", width: 14, kind: "center" },
    { label: "Correo", value: (a) => a.email, width: 32 },
    { label: "Versión", value: (a) => a.version, width: 10, kind: "center" },
    { label: "Aceptó", value: (a) => dateTime(a.accepted_at), width: 20, kind: "center" },
    { label: "IP", value: (a) => a.ip ?? "", width: 18 },
    { label: "Navegador", value: (a) => a.user_agent ?? "", width: 50 },
  ];

  return (
    <Modal title={`Aceptaciones · ${name}`} size="lg" onClose={onClose} footer={<Btn variant="ghost" onClick={onClose}>Cerrar</Btn>}>
      {error ? <LoadError text="No se pudieron cargar las aceptaciones." onRetry={() => { setError(false); setRows(null); setReload((n) => n + 1); }} /> : (
        <>
          <div className="mb-3 flex flex-wrap items-center gap-2">
            <SearchInput value={search} onChange={setSearch} placeholder="Buscar correo, empresa o RUC" />
            <select className={`${INPUT} w-auto`} value={version} onChange={(e) => setVersion(e.target.value)} aria-label="Versión">
              <option value="">Todas las versiones</option>
              {versions.map((v) => <option key={v} value={String(v)}>Versión {v}</option>)}
            </select>
          </div>
          <Card flush>
            <ClientTable
              table="legal_acceptances" title={`Aceptaciones · ${name}`} file={`legal-${page}-aceptaciones`} cols={cols} rows={filtered}
              rowKey={(a) => a.id} exportCols={exportCols} empty="Nadie aceptó con estos filtros." toast={toast} loading={!rows}
            />
          </Card>
        </>
      )}
    </Modal>
  );
}
