"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import { Bell, BellOff, CalendarClock, CheckCircle2, Copy, EyeOff, Monitor, RotateCcw, Send, Server, TriangleAlert } from "lucide-react";
import { ApiError, apiFetch } from "@/lib/api";
import { dateTime } from "@/lib/crm";
import type { ExportColumn } from "@/lib/export-table";
import { Badge, Btn, Card, Field, Filters, FilterSelect, INPUT, Kpi, Kpis, Kv, LoadError, Modal, PageHead, Screen, SearchInput, Tabs, useToasts, type Tone } from "@/components/ui/proto";
import { ClientTable, type ClientColumn } from "@/components/superadmin/ClientTable";

type Source = "API" | "WEB" | "TASK";
type Status = "OPEN" | "RESOLVED" | "IGNORED";
interface Row {
  id: string; source: Source; status: Status; message: string; route: string; tenant_name: string | null;
  http_status: number | null; occurrences: number; first_seen_at: string; last_seen_at: string;
}
interface Detail extends Row {
  exception_class: string | null; host: string | null; user_agent: string | null; stack: string | null; version: string | null;
  last_notified_at: string | null; resolved_at: string | null; resolved_by_name: string | null; note: string | null;
}
interface Settings { emails: string[]; cooldown_minutes: number }

const SOURCES: Record<Source, string> = { API: "Servidor", WEB: "Pantalla", TASK: "Tarea automática" };
const STATES: Record<Status, [string, Tone]> = { OPEN: ["Abierto", "danger"], RESOLVED: ["Resuelto", "success"], IGNORED: ["Ignorado", "muted"] };

const EXPORT: ExportColumn<Row>[] = [
  { label: "Última vez", value: (r) => dateTime(r.last_seen_at), width: 22, kind: "center" },
  { label: "Primera vez", value: (r) => dateTime(r.first_seen_at), width: 22, kind: "center" },
  { label: "Error", value: (r) => r.message, width: 60 },
  { label: "Dónde", value: (r) => r.route, width: 40 },
  { label: "Origen", value: (r) => SOURCES[r.source], width: 18, kind: "center" },
  { label: "Empresa", value: (r) => r.tenant_name ?? "", width: 30 },
  { label: "Veces", value: (r) => r.occurrences, width: 10, kind: "number" },
  { label: "Estado", value: (r) => STATES[r.status][0], width: 14, kind: "center" },
];

const reason = (err: unknown, fallback: string) => (err instanceof ApiError ? (err.errors && Object.values(err.errors)[0]?.[0]) || err.message : fallback);

/** Texto para pegar en un mensaje a quien lo va a corregir. */
const asText = (e: Detail) => [
  e.message, `Dónde: ${e.route}`, `Origen: ${SOURCES[e.source]}${e.http_status ? ` (${e.http_status})` : ""}`, e.exception_class && `Tipo: ${e.exception_class}`,
  e.tenant_name && `Empresa: ${e.tenant_name}`, `Veces: ${e.occurrences}`, `Última vez: ${dateTime(e.last_seen_at)}`, e.version && `Versión: ${e.version}`, e.stack && `\n${e.stack}`,
].filter(Boolean).join("\n");

/** Consola → Plataforma → Errores del sistema: fallas del servidor, las pantallas y las tareas, agrupadas. */
export function PlatformErrorsView() {
  const { toast, toasts } = useToasts();
  const [rows, setRows] = useState<Row[] | null>(null);
  const [settings, setSettings] = useState<Settings | null>(null);
  const [failed, setFailed] = useState(false);
  const [now, setNow] = useState(0);
  const [tab, setTab] = useState<string>("OPEN");
  const [search, setSearch] = useState("");
  const [source, setSource] = useState("");
  const [tenant, setTenant] = useState("");
  const [open, setOpen] = useState<Detail | null>(null);
  const [note, setNote] = useState("");
  const [busy, setBusy] = useState(false);
  const [alerts, setAlerts] = useState<{ emails: string; cooldown: string } | null>(null);
  const [alertError, setAlertError] = useState("");

  const load = useCallback(async () => {
    try {
      const res = await apiFetch<{ data: Row[]; settings: Settings }>("/v1/superadmin/errors");
      setRows(res.data);
      setSettings(res.settings);
      setNow(Date.now());
      setFailed(false);
    } catch {
      setFailed(true);
    }
  }, []);

  const show = useCallback(async (id: string) => {
    try {
      const detail = await apiFetch<Detail>(`/v1/superadmin/errors/${id}`);
      setNote(detail.note ?? "");
      setOpen(detail);
    } catch (err) {
      toast(reason(err, "No se pudo abrir el error."), "danger");
    }
  }, [toast]);

  useEffect(() => {
    // El enlace del correo abre la ficha de ese error.
    const linked = new URLSearchParams(window.location.search).get("error");
    void (async () => {
      await load();
      if (linked) await show(linked);
    })();
    // Solo al entrar.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const count = (status: Status) => (rows ?? []).filter((r) => r.status === status).length;
  const opened = (rows ?? []).filter((r) => r.status === "OPEN");
  const recent = opened.filter((r) => now - new Date(r.last_seen_at).getTime() < 86_400_000);
  const tenants = useMemo(() => [...new Set((rows ?? []).map((r) => r.tenant_name).filter((n): n is string => Boolean(n)))].sort((a, b) => a.localeCompare(b, "es")), [rows]);
  const filtered = useMemo(() => {
    const q = search.trim().toLowerCase();
    return (rows ?? []).filter((r) => (tab === "ALL" || r.status === tab) && (!source || r.source === source) && (!tenant || r.tenant_name === tenant)
      && (!q || `${r.message} ${r.route} ${r.tenant_name ?? ""}`.toLowerCase().includes(q)));
  }, [rows, tab, search, source, tenant]);

  async function change(status: Status) {
    if (!open) return;
    setBusy(true);
    try {
      await apiFetch(`/v1/superadmin/errors/${open.id}`, { method: "PUT", body: JSON.stringify({ status, note }) });
      toast(status === "RESOLVED" ? "Error marcado como resuelto" : status === "IGNORED" ? "Error ignorado" : "Error reabierto", "success");
      setOpen(null);
      await load();
    } catch (err) {
      toast(reason(err, "No se pudo cambiar el estado."), "danger");
    } finally {
      setBusy(false);
    }
  }

  async function copy() {
    if (!open) return;
    try {
      await navigator.clipboard.writeText(asText(open));
      toast("Detalle copiado", "success");
    } catch {
      toast("El navegador no dejó copiar.", "danger");
    }
  }

  async function saveAlerts() {
    if (!alerts) return;
    setBusy(true);
    setAlertError("");
    try {
      const emails = alerts.emails.split(/[\s,;]+/).filter(Boolean);
      const res = await apiFetch<{ settings: Settings }>("/v1/superadmin/errors/settings", { method: "PUT", body: JSON.stringify({ emails, cooldown_minutes: Number(alerts.cooldown) }) });
      setSettings(res.settings);
      setAlerts(null);
      toast(emails.length ? "Avisos por correo encendidos" : "Avisos por correo apagados", "success");
    } catch (err) {
      setAlertError(reason(err, "No se pudo guardar."));
    } finally {
      setBusy(false);
    }
  }

  async function testMail() {
    setBusy(true);
    try {
      await apiFetch("/v1/superadmin/errors/test-mail", { method: "POST" });
      toast("Correo de prueba enviado", "success");
    } catch (err) {
      toast(reason(err, "El correo de prueba no salió."), "danger");
    } finally {
      setBusy(false);
    }
  }

  const cols: ClientColumn<Row>[] = [
    { label: "Error", sortKey: "message", sortValue: (r) => r.message, render: (r) => <div className="min-w-[220px] max-w-[460px]"><strong className="line-clamp-2 font-semibold [overflow-wrap:anywhere]">{r.message}</strong><small className="app-muted block text-xs [overflow-wrap:anywhere]">{r.route}</small></div> },
    { label: "Origen", sortKey: "source", sortValue: (r) => SOURCES[r.source], render: (r) => SOURCES[r.source] },
    { label: "Empresa", sortKey: "tenant", sortValue: (r) => r.tenant_name, render: (r) => r.tenant_name ?? "—" },
    { label: "Veces", sortKey: "occurrences", sortValue: (r) => r.occurrences, render: (r) => r.occurrences.toLocaleString("es-PE") },
    { label: "Última vez", sortKey: "last", sortValue: (r) => new Date(r.last_seen_at).getTime(), render: (r) => dateTime(r.last_seen_at) },
    { label: "Estado", sortKey: "status", sortValue: (r) => STATES[r.status][0], render: (r) => <Badge tone={STATES[r.status][1]}>{STATES[r.status][0]}</Badge> },
  ];
  const on = (settings?.emails.length ?? 0) > 0;

  return (
    <Screen>
      <PageHead title="Errores del sistema" sub="Fallas del servidor, de las pantallas y de las tareas automáticas. La misma falla se junta en una fila; si vuelve después de resuelta, se reabre."
        actions={settings && <Btn variant="secondary" onClick={() => { setAlertError(""); setAlerts({ emails: settings.emails.join(", "), cooldown: String(settings.cooldown_minutes) }); }}>
          {on ? <Bell size={15} /> : <BellOff size={15} />} Avisos por correo: {on ? "encendidos" : "apagados"}
        </Btn>} />
      <Kpis>
        <Kpi label="Abiertos" value={rows ? String(opened.length) : "—"} icon={<TriangleAlert size={22} />} tone="danger" />
        <Kpi label="Ocurrieron en 24 horas" value={rows ? String(recent.length) : "—"} icon={<CalendarClock size={22} />} tone="warning" />
        <Kpi label="Del servidor y las tareas" value={rows ? String(opened.filter((r) => r.source !== "WEB").length) : "—"} icon={<Server size={22} />} />
        <Kpi label="De las pantallas" value={rows ? String(opened.filter((r) => r.source === "WEB").length) : "—"} icon={<Monitor size={22} />} />
      </Kpis>
      <Tabs value={tab} onChange={setTab} tabs={[["OPEN", "Abiertos", rows && count("OPEN")], ["RESOLVED", "Resueltos", rows && count("RESOLVED")], ["IGNORED", "Ignorados", rows && count("IGNORED")], ["ALL", "Todos", rows?.length ?? null]]} />
      {failed ? <Card><LoadError text="No se pudieron cargar los errores." onRetry={() => void load()} /></Card> : (
        <>
          <Filters>
            <SearchInput value={search} onChange={setSearch} placeholder="Buscar por error, lugar o empresa" />
            <FilterSelect label="Origen" value={source} onChange={setSource} options={Object.entries(SOURCES)} />
            {tenants.length > 0 && <FilterSelect label="Empresa" value={tenant} onChange={setTenant} options={tenants.map((t) => [t, t])} />}
          </Filters>
          <Card flush>
            <ClientTable table="platform_errors" title="Errores del sistema" file="errores-del-sistema" cols={cols} rows={filtered} rowKey={(r) => r.id}
              exportCols={EXPORT} empty={rows?.length ? "No hay errores con estos filtros." : "El sistema no ha registrado errores."} toast={toast} loading={!rows} onRowClick={(r) => void show(r.id)} />
          </Card>
        </>
      )}

      {open && (
        <Modal title="Detalle del error" size="lg" onClose={() => setOpen(null)}
          footer={
            <>
              <Btn variant="ghost" onClick={() => void copy()}><Copy size={15} /> Copiar detalle</Btn>
              {open.status === "OPEN" ? (
                <>
                  <Btn variant="secondary" disabled={busy} onClick={() => void change("IGNORED")}><EyeOff size={15} /> Ignorar</Btn>
                  <Btn disabled={busy} onClick={() => void change("RESOLVED")}><CheckCircle2 size={15} /> Marcar resuelto</Btn>
                </>
              ) : <Btn disabled={busy} onClick={() => void change("OPEN")}><RotateCcw size={15} /> Reabrir</Btn>}
            </>
          }>
          <p className="mb-3 font-semibold [overflow-wrap:anywhere]">{open.message}</p>
          <Kv rows={[
            ["Estado", <span key="s"><Badge tone={STATES[open.status][1]}>{STATES[open.status][0]}</Badge>{open.resolved_at && <span className="app-muted"> {dateTime(open.resolved_at)} · {open.resolved_by_name}</span>}</span>],
            ["Dónde", <code key="r">{open.route}</code>],
            ["Origen", `${SOURCES[open.source]}${open.http_status ? ` (respuesta ${open.http_status})` : ""}`],
            ["Empresa", open.tenant_name ?? "—"],
            ["Veces", open.occurrences.toLocaleString("es-PE")],
            ["Primera y última vez", `${dateTime(open.first_seen_at)} · ${dateTime(open.last_seen_at)}`],
            open.exception_class ? ["Tipo", <code key="c">{open.exception_class}</code>] : null,
            open.version ? ["Versión del sistema", <code key="v">{open.version}</code>] : null,
            open.host ? ["Dirección", open.host] : null,
            open.user_agent ? ["Navegador", open.user_agent] : null,
            open.last_notified_at ? ["Último aviso por correo", dateTime(open.last_notified_at)] : null,
          ]} />
          {open.stack && (
            <details className="mt-3">
              <summary className="cursor-pointer text-[12.5px] font-medium">Rastro técnico</summary>
              <pre className="mt-2 max-h-72 overflow-auto rounded-md border border-[color:var(--app-border)] bg-[var(--app-surface-muted)] p-3 text-[11.5px] leading-relaxed">{open.stack}</pre>
            </details>
          )}
          <div className="mt-3">
            {open.status === "OPEN" ? (
              <Field label="Nota (opcional)" hint="Qué lo causó o en qué versión se corrigió. Un error ignorado sigue contando veces, pero no avisa.">
                <textarea className={`${INPUT} min-h-[72px]`} value={note} onChange={(e) => setNote(e.target.value)} maxLength={500} />
              </Field>
            ) : open.note && <Kv rows={[["Nota", open.note]]} />}
          </div>
        </Modal>
      )}

      {alerts && (
        <Modal title="Avisos por correo" onClose={() => setAlerts(null)}
          footer={
            <>
              {on && <Btn variant="ghost" disabled={busy} onClick={() => void testMail()}><Send size={15} /> Enviar prueba</Btn>}
              <Btn disabled={busy} onClick={() => void saveAlerts()}>Guardar</Btn>
            </>
          }>
          <div className="grid gap-3.5">
            <Field label="Correos que reciben el aviso" hint="Hasta 5, separados por comas. Si lo dejas vacío, no se envía ningún aviso." error={alertError}>
              <textarea className={`${INPUT} min-h-[64px]`} value={alerts.emails} onChange={(e) => setAlerts({ ...alerts, emails: e.target.value })} placeholder="soporte@tuempresa.pe" />
            </Field>
            <Field label="Espera entre avisos del mismo error (minutos)" hint="De 5 a 1440. En total salen como máximo 20 avisos por hora.">
              <input type="number" min={5} max={1440} className={INPUT} value={alerts.cooldown} onChange={(e) => setAlerts({ ...alerts, cooldown: e.target.value })} />
            </Field>
          </div>
        </Modal>
      )}
      {toasts}
    </Screen>
  );
}
