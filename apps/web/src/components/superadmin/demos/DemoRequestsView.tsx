"use client";

import { useEffect, useMemo, useState } from "react";
import { CalendarCheck2, CheckCircle2, Inbox, Mail, MessageCircle, PhoneCall, Save } from "lucide-react";
import { ApiError, apiFetch } from "@/lib/api";
import { dateTime } from "@/lib/crm";
import type { ExportColumn } from "@/lib/export-table";
import { Badge, Btn, Card, Field, INPUT, Kpi, Kpis, LoadError, Modal, Notice, PageHead, Screen, SearchInput, Tabs, useToasts, type Tone } from "@/components/ui/proto";
import { ClientTable, type ClientColumn } from "@/components/superadmin/ClientTable";

type Status = "NEW" | "CONTACTED" | "SCHEDULED" | "DONE" | "DISCARDED";
interface Demo {
  id: string; contact_name: string; company: string; email: string; phone: string | null; team_size: string | null; interest: string | null;
  modality: "VIDEO" | "PHONE" | "ONSITE"; modality_label: string; preferred_date: string | null; preferred_slot: string | null; preferred_slot_label: string | null;
  message: string | null; status: Status; status_label: string; scheduled_at: string | null; meeting_link: string | null; notes: string | null;
  notice_sent_at: string | null; confirmation_sent_at: string | null; created_at: string; updated_at: string;
}

const STATUS: Record<Status, [string, Tone]> = {
  NEW: ["Nueva", "info"], CONTACTED: ["Contactada", "warning"], SCHEDULED: ["Demo agendada", "accent"], DONE: ["Demo realizada", "success"], DISCARDED: ["Descartada", "muted"],
};
const OPEN: Status[] = ["NEW", "CONTACTED", "SCHEDULED"];

const day = (d: string) => new Date(`${d}T12:00:00-05:00`).toLocaleDateString("es-PE", { weekday: "short", day: "2-digit", month: "2-digit", year: "numeric" });
const lima = (iso: string) => new Intl.DateTimeFormat("es-PE", { timeZone: "America/Lima", weekday: "short", day: "2-digit", month: "2-digit", hour: "2-digit", minute: "2-digit" }).format(new Date(iso));
/** Fecha guardada (UTC) → valor del campo fecha y hora, en hora de Lima. */
function toLocalInput(iso: string | null): string {
  if (!iso) return "";
  const p = Object.fromEntries(new Intl.DateTimeFormat("en-CA", { timeZone: "America/Lima", year: "numeric", month: "2-digit", day: "2-digit", hour: "2-digit", minute: "2-digit", hourCycle: "h23" })
    .formatToParts(new Date(iso)).map((x) => [x.type, x.value]));
  return `${p.year}-${p.month}-${p.day}T${p.hour}:${p.minute}`;
}
/** Teléfono peruano de 9 dígitos (o con 51 delante) → enlace de WhatsApp. */
function whatsapp(phone: string | null): string | null {
  const digits = (phone ?? "").replace(/\D/g, "");
  const n = digits.length === 9 ? `51${digits}` : digits.length === 11 && digits.startsWith("51") ? digits : null;
  return n ? `https://wa.me/${n}` : null;
}
const preference = (r: Demo) => (r.preferred_date ? `${day(r.preferred_date)}${r.preferred_slot_label ? ` · ${r.preferred_slot_label}` : ""}` : "Sin preferencia");

/** Consola → Solicitudes de demo: lo que llega de «Solicitar demo» en la landing, con su seguimiento. */
export function DemoRequestsView() {
  const { toast, toasts } = useToasts();
  const [rows, setRows] = useState<Demo[] | null>(null);
  const [error, setError] = useState(false);
  const [tab, setTab] = useState("OPEN");
  const [search, setSearch] = useState("");
  const [open, setOpen] = useState<Demo | null>(null);
  const [form, setForm] = useState({ status: "NEW" as Status, scheduled_at: "", meeting_link: "", notes: "", send_confirmation: true });
  const [busy, setBusy] = useState(false);
  const [reload, setReload] = useState(0);

  useEffect(() => {
    let cancelled = false;
    async function load() {
      try {
        const res = await apiFetch<{ data: Demo[] }>("/v1/superadmin/demo-requests");
        if (!cancelled) { setRows(res.data); setError(false); }
      } catch {
        if (!cancelled) setError(true);
      }
    }
    void load();
    return () => { cancelled = true; };
  }, [reload]);

  const all = rows ?? [];
  const count = (s: Status) => all.filter((r) => r.status === s).length;
  const filtered = useMemo(() => {
    const q = search.trim().toLowerCase();
    return (rows ?? []).filter((r) => (tab === "ALL" || (tab === "OPEN" ? OPEN.includes(r.status) : r.status === tab))
      && (!q || `${r.contact_name} ${r.company} ${r.email} ${r.phone ?? ""} ${r.interest ?? ""}`.toLowerCase().includes(q)));
  }, [rows, tab, search]);

  function openDemo(r: Demo) {
    setOpen(r);
    setForm({ status: r.status, scheduled_at: toLocalInput(r.scheduled_at), meeting_link: r.meeting_link ?? "", notes: r.notes ?? "", send_confirmation: !r.confirmation_sent_at });
  }

  async function save() {
    if (!open) return;
    setBusy(true);
    try {
      const res = await apiFetch<Demo & { confirmation_sent: boolean | null }>(`/v1/superadmin/demo-requests/${open.id}`, {
        method: "PUT",
        body: JSON.stringify({ ...form, scheduled_at: form.scheduled_at || null, send_confirmation: form.status === "SCHEDULED" && form.send_confirmation, updated_at: open.updated_at }),
      });
      setOpen(res);
      setForm((f) => ({ ...f, send_confirmation: false }));
      toast(
        res.confirmation_sent === false ? "Guardado; la confirmación no salió por correo (avísale por WhatsApp)" : res.confirmation_sent ? "Guardado y confirmación enviada al interesado" : "Seguimiento guardado",
        res.confirmation_sent === false ? "warning" : "success",
      );
      setReload((n) => n + 1);
    } catch (err) {
      toast(err instanceof ApiError ? (err.errors && Object.values(err.errors)[0]?.[0]) || err.message : "No se pudo guardar.", "danger");
    } finally {
      setBusy(false);
    }
  }

  const cols: ClientColumn<Demo>[] = [
    { label: "Recibida", sortValue: (r) => r.created_at, render: (r) => dateTime(r.created_at) },
    { label: "Contacto", sortValue: (r) => r.contact_name, render: (r) => <div className="min-w-[180px]"><strong className="font-semibold">{r.contact_name}</strong><small className="app-muted block text-xs">{r.email}{r.phone ? ` · ${r.phone}` : ""}</small></div> },
    { label: "Empresa", sortValue: (r) => r.company, render: (r) => <span className="block min-w-[160px]">{r.company}</span> },
    { label: "Interés", sortValue: (r) => r.interest ?? "", render: (r) => <div><span>{r.interest ?? "—"}</span>{r.team_size && <small className="app-muted block text-xs">{r.team_size} colaboradores</small>}</div> },
    { label: "Preferencia", sortValue: (r) => r.preferred_date ?? "", render: (r) => <div><span>{r.modality_label}</span><small className="app-muted block text-xs">{preference(r)}</small></div> },
    { label: "Demo", sortValue: (r) => r.scheduled_at ?? "", render: (r) => (r.scheduled_at ? lima(r.scheduled_at) : <span className="app-muted">—</span>) },
    { label: "Estado", sortValue: (r) => OPEN.indexOf(r.status), render: (r) => <Badge tone={STATUS[r.status][1]}>{STATUS[r.status][0]}</Badge> },
  ];
  const exportCols: ExportColumn<Demo>[] = [
    { label: "Recibida", value: (r) => dateTime(r.created_at), width: 18, kind: "center" },
    { label: "Contacto", value: (r) => r.contact_name, width: 30 },
    { label: "Empresa", value: (r) => r.company, width: 34 },
    { label: "Correo", value: (r) => r.email, width: 28 },
    { label: "Teléfono", value: (r) => r.phone ?? "", width: 14 },
    { label: "Colaboradores", value: (r) => r.team_size ?? "", width: 14, kind: "center" },
    { label: "Interés", value: (r) => r.interest ?? "", width: 26 },
    { label: "Modalidad", value: (r) => r.modality_label, width: 18 },
    { label: "Preferencia", value: (r) => preference(r), width: 30 },
    { label: "Demo", value: (r) => (r.scheduled_at ? lima(r.scheduled_at) : ""), width: 20, kind: "center" },
    { label: "Estado", value: (r) => STATUS[r.status][0], width: 16, kind: "center" },
    { label: "Comentarios", value: (r) => r.message ?? "", width: 40 },
    { label: "Notas internas", value: (r) => r.notes ?? "", width: 40 },
  ];

  const wa = open ? whatsapp(open.phone) : null;

  return (
    <Screen>
      <PageHead title="Solicitudes de demo" sub="Lo que llega desde «Solicitar demo» en la web. Contacta al interesado, agenda la demo y envíale la confirmación." />
      <Kpis>
        <Kpi label="Nuevas" value={rows ? String(count("NEW")) : "—"} icon={<Inbox size={22} />} tone="warning" />
        <Kpi label="Contactadas" value={rows ? String(count("CONTACTED")) : "—"} icon={<PhoneCall size={22} />} />
        <Kpi label="Demos agendadas" value={rows ? String(count("SCHEDULED")) : "—"} icon={<CalendarCheck2 size={22} />} />
        <Kpi label="Demos realizadas" value={rows ? String(count("DONE")) : "—"} icon={<CheckCircle2 size={22} />} tone="success" />
      </Kpis>
      <Tabs value={tab} onChange={setTab} tabs={[
        ["OPEN", "En curso", rows ? all.filter((r) => OPEN.includes(r.status)).length : null],
        ["DONE", "Realizadas", rows ? count("DONE") : null],
        ["DISCARDED", "Descartadas", rows ? count("DISCARDED") : null],
        ["ALL", "Todas", rows?.length ?? null],
      ]} />
      {error ? <Card><LoadError text="No se pudieron cargar las solicitudes." onRetry={() => setReload((n) => n + 1)} /></Card> : (
        <>
          <div className="mb-3"><SearchInput value={search} onChange={setSearch} placeholder="Buscar por contacto, empresa, correo, teléfono o interés" /></div>
          <Card flush>
            <ClientTable table="demo_requests" title="Solicitudes de demo" file="solicitudes-de-demo" cols={cols} rows={filtered} rowKey={(r) => r.id}
              exportCols={exportCols} empty="No hay solicitudes en esta pestaña." toast={toast} loading={!rows} onRowClick={openDemo} />
          </Card>
        </>
      )}

      {open && (
        <Modal title={`Demo · ${open.company}`} size="lg" onClose={() => setOpen(null)}
          footer={
            <>
              {wa && <a className="inline-flex" href={wa} target="_blank" rel="noopener noreferrer"><Btn variant="ghost"><MessageCircle size={15} /> WhatsApp</Btn></a>}
              <a className="inline-flex" href={`mailto:${open.email}`}><Btn variant="ghost"><Mail size={15} /> Correo</Btn></a>
              <Btn onClick={save} disabled={busy}><Save size={15} /> Guardar</Btn>
            </>
          }>
          <div className="grid gap-3 text-[13.5px]">
            <div className="grid gap-x-6 gap-y-1 sm:grid-cols-2">
              <p><b>Contacto:</b> {open.contact_name}</p>
              <p><b>Empresa:</b> {open.company}</p>
              <p><b>Correo:</b> {open.email}</p>
              <p><b>Teléfono:</b> {open.phone ?? "—"}</p>
              <p><b>Colaboradores:</b> {open.team_size ?? "—"}</p>
              <p><b>Interés:</b> {open.interest ?? "—"}</p>
              <p><b>Modalidad:</b> {open.modality_label}</p>
              <p><b>Preferencia:</b> {preference(open)}</p>
              <p><b>Recibida:</b> {dateTime(open.created_at)}</p>
            </div>
            {open.message && <div><b>Comentarios</b><p className="whitespace-pre-wrap">{open.message}</p></div>}
            {!open.notice_sent_at && <Notice tone="warn">El aviso de esta solicitud no salió por correo (el correo de la plataforma falló); por eso solo la ves aquí.</Notice>}
            <div className="grid gap-3 sm:grid-cols-2">
              <Field label="Estado">
                <select className={INPUT} value={form.status} onChange={(e) => setForm({ ...form, status: e.target.value as Status })}>
                  {(Object.keys(STATUS) as Status[]).map((s) => <option key={s} value={s}>{STATUS[s][0]}</option>)}
                </select>
              </Field>
              <Field label={form.status === "SCHEDULED" ? "Fecha y hora de la demo (Lima) *" : "Fecha y hora de la demo (Lima)"}>
                <input type="datetime-local" className={INPUT} value={form.scheduled_at} onChange={(e) => setForm({ ...form, scheduled_at: e.target.value })} />
              </Field>
            </div>
            <Field label="Enlace de la reunión" hint={open.modality === "VIDEO" ? "Meet o Teams: va en la confirmación." : undefined}>
              <input type="url" className={INPUT} value={form.meeting_link} onChange={(e) => setForm({ ...form, meeting_link: e.target.value })} placeholder="https://meet.google.com/…" maxLength={500} />
            </Field>
            <Field label="Notas internas" hint="Solo las ve la plataforma.">
              <textarea className={`${INPUT} min-h-[90px]`} value={form.notes} onChange={(e) => setForm({ ...form, notes: e.target.value })} maxLength={5000} />
            </Field>
            {form.status === "SCHEDULED" && (
              <label className="flex items-center gap-2">
                <input type="checkbox" checked={form.send_confirmation} onChange={(e) => setForm({ ...form, send_confirmation: e.target.checked })} />
                <span>Enviar la confirmación (fecha, modalidad y enlace) al correo del interesado{open.confirmation_sent_at ? ` · ya se envió el ${dateTime(open.confirmation_sent_at)}` : ""}</span>
              </label>
            )}
          </div>
        </Modal>
      )}
      {toasts}
    </Screen>
  );
}
