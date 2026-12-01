"use client";

import { useEffect, useMemo, useState } from "react";
import { AlarmClock, CheckCircle2, Download, Inbox, Mail, Send, TriangleAlert } from "lucide-react";
import { ApiError, apiFetch } from "@/lib/api";
import { dateTime } from "@/lib/crm";
import type { ExportColumn } from "@/lib/export-table";
import { downloadComplaintPdf, type ComplaintSheet } from "@/lib/complaint-pdf";
import { Badge, Btn, Card, Field, INPUT, Kpi, Kpis, LoadError, Modal, Notice, PageHead, Screen, SearchInput, Tabs, useToasts } from "@/components/ui/proto";
import { ClientTable, type ClientColumn } from "@/components/superadmin/ClientTable";

interface Row {
  id: string; code: string; number: number; consumer_name: string; consumer_email: string; item_type: string;
  kind: "RECLAMO" | "QUEJA"; status: "PENDING" | "ANSWERED"; due_date: string; created_at: string; responded_at: string | null;
  copy_sent_at: string | null; response_sent_at: string | null; overdue: boolean;
}
type Detail = ComplaintSheet & { id: string; copy_sent_at: string | null; response_sent_at: string | null };

const day = (d: string) => new Date(`${d}T12:00:00-05:00`).toLocaleDateString("es-PE");
/** Días hábiles aproximados que faltan (sin feriados: lo exacto es la fecha límite). */
const daysLeft = (due: string, today: string) => Math.round((new Date(`${due}T12:00:00`).getTime() - new Date(`${today}T12:00:00`).getTime()) / 86_400_000);

/** Consola → Libro de Reclamaciones: hojas registradas desde la landing, con su plazo legal y la respuesta. */
export function ComplaintsView() {
  const { toast, toasts } = useToasts();
  const [rows, setRows] = useState<Row[] | null>(null);
  const [today, setToday] = useState("");
  const [error, setError] = useState(false);
  const [tab, setTab] = useState("PENDING");
  const [search, setSearch] = useState("");
  const [open, setOpen] = useState<Detail | null>(null);
  const [answer, setAnswer] = useState("");
  const [busy, setBusy] = useState(false);
  const [reload, setReload] = useState(0);

  useEffect(() => {
    let cancelled = false;
    async function load() {
      try {
        const res = await apiFetch<{ data: Row[]; today: string }>("/v1/superadmin/complaints");
        if (!cancelled) { setRows(res.data); setToday(res.today); setError(false); }
      } catch {
        if (!cancelled) setError(true);
      }
    }
    void load();
    return () => { cancelled = true; };
  }, [reload]);

  const pending = (rows ?? []).filter((r) => r.status === "PENDING");
  const soon = pending.filter((r) => !r.overdue && daysLeft(r.due_date, today) <= 3);
  const filtered = useMemo(() => {
    const q = search.trim().toLowerCase();
    return (rows ?? []).filter((r) => (tab === "ALL" || r.status === tab) && (!q || `${r.code} ${r.consumer_name} ${r.consumer_email} ${r.item_type}`.toLowerCase().includes(q)));
  }, [rows, tab, search]);

  async function openSheet(row: Row) {
    try {
      setAnswer("");
      setOpen(await apiFetch<Detail>(`/v1/superadmin/complaints/${row.id}`));
    } catch {
      toast("No se pudo abrir la hoja.", "danger");
    }
  }

  async function respond() {
    if (!open) return;
    setBusy(true);
    try {
      const res = await apiFetch<Detail & { response_sent: boolean }>(`/v1/superadmin/complaints/${open.id}/respond`, { method: "POST", body: JSON.stringify({ response: answer }) });
      setOpen({ ...open, ...res });
      toast(res.response_sent ? "Respuesta registrada y enviada al consumidor" : "Respuesta registrada; el correo no salió (reenvíala cuando funcione)", res.response_sent ? "success" : "warning");
      setReload((n) => n + 1);
    } catch (err) {
      toast(err instanceof ApiError ? (err.errors && Object.values(err.errors)[0]?.[0]) || err.message : "No se pudo registrar la respuesta.", "danger");
    } finally {
      setBusy(false);
    }
  }

  async function resend() {
    if (!open) return;
    setBusy(true);
    try {
      const res = await apiFetch<{ sent: boolean }>(`/v1/superadmin/complaints/${open.id}/resend`, { method: "POST" });
      toast(res.sent ? "Correo reenviado" : "El correo sigue sin salir", res.sent ? "success" : "danger");
      setReload((n) => n + 1);
    } finally {
      setBusy(false);
    }
  }

  const cols: ClientColumn<Row>[] = [
    { label: "Hoja", sortValue: (r) => r.number, render: (r) => <strong className="font-semibold">{r.code}</strong> },
    { label: "Consumidor", sortValue: (r) => r.consumer_name, render: (r) => <div className="min-w-[180px]"><span>{r.consumer_name}</span><small className="app-muted block text-xs">{r.consumer_email}</small></div> },
    { label: "Tipo", sortValue: (r) => r.kind, render: (r) => (r.kind === "RECLAMO" ? "Reclamo" : "Queja") },
    { label: "Servicio", sortValue: (r) => r.item_type, render: (r) => r.item_type },
    { label: "Registrada", sortValue: (r) => r.created_at, render: (r) => dateTime(r.created_at) },
    {
      label: "Responder hasta", sortValue: (r) => r.due_date,
      render: (r) => (r.status === "ANSWERED" ? <span className="app-muted">{day(r.due_date)}</span> : (
        <span className="inline-flex items-center gap-1.5">{day(r.due_date)}{r.overdue ? <Badge tone="danger">Vencida</Badge> : daysLeft(r.due_date, today) <= 3 ? <Badge tone="warning">Por vencer</Badge> : null}</span>
      )),
    },
    { label: "Estado", sortValue: (r) => r.status, render: (r) => (r.status === "ANSWERED" ? <Badge tone="success">Respondida</Badge> : <Badge tone="info">Pendiente</Badge>) },
  ];
  const exportCols: ExportColumn<Row>[] = [
    { label: "Hoja", value: (r) => r.code, width: 18, kind: "center" },
    { label: "Consumidor", value: (r) => r.consumer_name, width: 30 },
    { label: "Correo", value: (r) => r.consumer_email, width: 30 },
    { label: "Tipo", value: (r) => (r.kind === "RECLAMO" ? "Reclamo" : "Queja"), width: 12, kind: "center" },
    { label: "Servicio", value: (r) => r.item_type, width: 28 },
    { label: "Registrada", value: (r) => dateTime(r.created_at), width: 18, kind: "center" },
    { label: "Responder hasta", value: (r) => day(r.due_date), width: 16, kind: "center" },
    { label: "Estado", value: (r) => (r.status === "ANSWERED" ? "Respondida" : r.overdue ? "Vencida" : "Pendiente"), width: 14, kind: "center" },
    { label: "Respondida", value: (r) => (r.responded_at ? dateTime(r.responded_at) : ""), width: 18, kind: "center" },
  ];

  return (
    <Screen>
      <PageHead title="Libro de Reclamaciones" sub="Hojas registradas desde la web (Ley N° 29571). Se responden en 15 días hábiles; la respuesta llega al correo del consumidor y a su consulta con el código." />
      <Kpis>
        <Kpi label="Pendientes" value={rows ? String(pending.length) : "—"} icon={<Inbox size={22} />} />
        <Kpi label="Vencen en 3 días o menos" value={rows ? String(soon.length) : "—"} icon={<AlarmClock size={22} />} tone="warning" />
        <Kpi label="Vencidas" value={rows ? String(pending.filter((r) => r.overdue).length) : "—"} icon={<TriangleAlert size={22} />} tone="danger" />
        <Kpi label="Respondidas" value={rows ? String((rows ?? []).filter((r) => r.status === "ANSWERED").length) : "—"} icon={<CheckCircle2 size={22} />} tone="success" />
      </Kpis>
      <Tabs value={tab} onChange={setTab} tabs={[["PENDING", "Pendientes", pending.length], ["ANSWERED", "Respondidas", (rows ?? []).length - pending.length], ["ALL", "Todas", rows?.length ?? null]]} />
      {error ? <Card><LoadError text="No se pudo cargar el libro." onRetry={() => setReload((n) => n + 1)} /></Card> : (
        <>
          <div className="mb-3"><SearchInput value={search} onChange={setSearch} placeholder="Buscar por código, consumidor, correo o servicio" /></div>
          <Card flush>
            <ClientTable table="complaint_sheets" title="Libro de Reclamaciones" file="libro-de-reclamaciones" cols={cols} rows={filtered} rowKey={(r) => r.id}
              exportCols={exportCols} empty="No hay hojas en esta pestaña." toast={toast} loading={!rows} onRowClick={openSheet} />
          </Card>
        </>
      )}

      {open && (
        <Modal title={`Hoja ${open.code}`} size="lg" onClose={() => setOpen(null)}
          footer={
            <>
              <Btn variant="ghost" onClick={() => downloadComplaintPdf(open)}><Download size={15} /> Constancia (PDF)</Btn>
              <Btn variant="ghost" onClick={resend} disabled={busy}><Mail size={15} /> {open.status === "ANSWERED" ? "Reenviar respuesta" : "Reenviar copia"}</Btn>
              {open.status === "PENDING" && <Btn onClick={respond} disabled={busy || answer.trim().length < 10}><Send size={15} /> Responder y enviar</Btn>}
            </>
          }>
          <div className="grid gap-3 text-[13.5px]">
            <div className="grid gap-x-6 gap-y-1 sm:grid-cols-2">
              <p><b>Consumidor:</b> {open.consumer.name} ({open.consumer.document})</p>
              <p><b>Correo y teléfono:</b> {open.consumer.email} · {open.consumer.phone}</p>
              {open.consumer.address && <p><b>Domicilio:</b> {open.consumer.address}</p>}
              {open.consumer.guardian && <p><b>Apoderado:</b> {open.consumer.guardian}</p>}
              <p><b>Servicio:</b> {open.item.type}{open.item.amount !== null ? ` · S/ ${open.item.amount.toFixed(2)}` : ""}</p>
              {open.item.description && <p><b>Descripción:</b> {open.item.description}</p>}
              <p><b>Tipo:</b> {open.kind_label}</p>
              <p><b>Registrada:</b> {dateTime(open.created_at)} · responder hasta el {day(open.due_date)}</p>
            </div>
            <div><b>Detalle</b><p className="whitespace-pre-wrap">{open.detail}</p></div>
            <div><b>Pedido del consumidor</b><p className="whitespace-pre-wrap">{open.request}</p></div>
            {!open.copy_sent_at && <Notice tone="warn">La copia de la hoja no llegó al correo del consumidor (el correo de la plataforma falló). Reenvíala cuando funcione; el consumidor descargó su constancia al registrarla.</Notice>}
            {open.status === "ANSWERED" ? (
              <div><b>Respuesta</b> <span className="app-muted">({open.responded_at ? dateTime(open.responded_at) : ""}{open.response_sent_at ? " · enviada por correo" : " · el correo no salió"})</span><p className="whitespace-pre-wrap">{open.response}</p></div>
            ) : (
              <Field label="Respuesta al consumidor" hint="Se guarda en la hoja (no se puede cambiar después) y se envía a su correo. Indica las acciones adoptadas.">
                <textarea className={`${INPUT} min-h-[140px]`} value={answer} onChange={(e) => setAnswer(e.target.value)} maxLength={8000} />
              </Field>
            )}
          </div>
        </Modal>
      )}
      {toasts}
    </Screen>
  );
}
