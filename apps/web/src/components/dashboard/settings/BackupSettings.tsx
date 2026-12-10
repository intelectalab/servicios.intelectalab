"use client";

import { useCallback, useEffect, useState, type FormEvent, type ReactNode } from "react";
import Link from "next/link";
import { ArrowUpRight, ClipboardList, Coins, Copy, Database, Download, FolderKanban, HardDriveDownload, History, LifeBuoy, Lock, RefreshCw, RotateCcw, Wrench } from "lucide-react";
import { ApiError, apiFetch } from "@/lib/api";
import { APP_HEADERS } from "@/lib/auth";
import { useAccess } from "@/lib/access-context";
import { useHelpTopic } from "@/lib/help/current";
import { exportCsv, exportXlsx, type ExportColumn } from "@/lib/export-table";
import { dateTime } from "@/lib/crm";
import type { ReportKey } from "@/lib/reports";
import { quickExportReport } from "@/components/dashboard/reports/ReportsView";
import { Badge, Btn, Card, DataTable, ExportButtons, Field, INPUT, LoadError, Modal, Notice, deniedText, type Column, type Tone } from "@/components/ui/proto";

type Backup = {
  id: string;
  status: "QUEUED" | "RUNNING" | "READY" | "FAILED" | "EXPIRED";
  created_at: string;
  finished_at: string | null;
  expires_at: string | null;
  size_bytes: number | null;
  rows_count: number | null;
  tables_count: number | null;
  files_count: number | null;
  files_missing: number;
  download_count: number;
  last_downloaded_at: string | null;
  last_downloaded_by_name: string | null;
  requested_by_name: string | null;
  error: string | null;
  sha256: string | null;
  downloadable: boolean;
};

type RestoreRequest = {
  id: string;
  requested_by_name: string;
  target_at: string;
  scope: string;
  reason: string;
  status: "OPEN" | "IN_PROGRESS" | "DONE" | "REJECTED";
  platform_note: string | null;
  handled_by: string | null;
  handled_at: string | null;
  created_at: string;
};

type Maintenance = {
  stats: { tables: number; rows: number; files: number; files_bytes: number };
  can_backup: boolean;
  reminder_days: number;
  retention_hours: number;
  daily_limit: number;
  used_today: number;
  pending: boolean;
  last_download: { at: string; by: string | null; days: number } | null;
  backups: Backup[];
  restore_requests: RestoreRequest[];
  restore_open: boolean;
};

const RESTORE_STATES: Record<RestoreRequest["status"], [string, Tone]> = {
  OPEN: ["Enviado", "info"],
  IN_PROGRESS: ["En curso", "warning"],
  DONE: ["Restaurado", "success"],
  REJECTED: ["No se restauró", "danger"],
};

const RESTORE_EXPORT: ExportColumn<RestoreRequest>[] = [
  { label: "Pedido el", value: (row) => dateTime(row.created_at), width: 22, kind: "center" },
  { label: "Pedido por", value: (row) => row.requested_by_name, width: 26 },
  { label: "Volver al", value: (row) => dateTime(row.target_at), width: 22, kind: "center" },
  { label: "Qué recuperar", value: (row) => row.scope, width: 40 },
  { label: "Qué pasó", value: (row) => row.reason, width: 50 },
  { label: "Estado", value: (row) => RESTORE_STATES[row.status][0], width: 16, kind: "center" },
  { label: "Respuesta de soporte", value: (row) => row.platform_note ?? "", width: 50 },
  { label: "Atendido", value: (row) => (row.handled_at ? `${dateTime(row.handled_at)} · ${row.handled_by ?? ""}` : ""), width: 34 },
];

/** Valor de un <input type="datetime-local"> (hora del equipo). */
const localInput = (date: Date) => {
  const pad = (n: number) => String(n).padStart(2, "0");
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
};

const STATES: Record<Backup["status"], [string, Tone]> = {
  QUEUED: ["En cola", "info"],
  RUNNING: ["Preparando", "info"],
  READY: ["Lista", "success"],
  FAILED: ["Fallida", "danger"],
  EXPIRED: ["Vencida", "muted"],
};

const QUICK: { report: ReportKey; title: string; sub: string; permission: string; icon: ReactNode; tone: string }[] = [
  { report: "ventas", title: "Cotizaciones", sub: "Ventas · Excel", permission: "quotations.view", icon: <ClipboardList size={17} />, tone: "bg-[var(--p-accent,#1B8FC9)]" },
  { report: "cobranza", title: "Cuentas por cobrar", sub: "Cobranza · Excel", permission: "receivables.view", icon: <Coins size={17} />, tone: "bg-[#15803d]" },
  { report: "operaciones", title: "Órdenes de trabajo", sub: "Operaciones · Excel", permission: "work_orders.view", icon: <Wrench size={17} />, tone: "bg-[#c2770e]" },
  { report: "rentabilidad", title: "Proyectos", sub: "Rentabilidad · Excel", permission: "projects.view", icon: <FolderKanban size={17} />, tone: "bg-[#6d4fd8]" },
];

const QUICK_TONES: Record<ReportKey, string> = {
  ventas: "border-[color:var(--p-brand-line)] bg-[var(--p-brand-soft)]",
  cobranza: "border-[#15803d]/30 bg-[#15803d]/[0.07]",
  operaciones: "border-[#c2770e]/30 bg-[#c2770e]/[0.07]",
  rentabilidad: "border-[#6d4fd8]/30 bg-[#6d4fd8]/[0.07]",
  pipeline: "", sla: "", renovaciones: "",
};

export function bytes(value: number | null | undefined): string {
  if (value === null || value === undefined) return "—";
  if (value < 1024) return `${value} B`;
  const units = ["KB", "MB", "GB", "TB"];
  let size = value / 1024;
  let unit = 0;
  while (size >= 1024 && unit < units.length - 1) {
    size /= 1024;
    unit++;
  }
  return `${size.toLocaleString("es-PE", { maximumFractionDigits: size < 10 ? 1 : 0 })} ${units[unit]}`;
}

const number = (value: number | null | undefined) => (value ?? 0).toLocaleString("es-PE");
const daysText = (days: number) => (days === 0 ? "hoy" : days === 1 ? "hace 1 día" : `hace ${days} días`);

/** Descarga el ZIP de una copia con la sesión (cookie) y el nombre que da la API. */
async function downloadBackup(id: string) {
  const response = await fetch(`${process.env.NEXT_PUBLIC_API_URL ?? ""}/v1/tenant/backups/${id}/download`, {
    headers: { ...APP_HEADERS, Accept: "application/zip, application/json" },
    credentials: "include",
  });
  if (!response.ok) {
    const data = await response.json().catch(() => null);
    throw new ApiError(data?.message ?? "No se pudo descargar la copia.", response.status, undefined, data);
  }
  const name = /filename="?([^";]+)"?/.exec(response.headers.get("content-disposition") ?? "")?.[1] ?? "copia-de-datos.zip";
  const url = URL.createObjectURL(await response.blob());
  const link = document.createElement("a");
  link.href = url;
  link.download = name;
  document.body.appendChild(link);
  link.click();
  link.remove();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

const HISTORY_EXPORT: ExportColumn<Backup>[] = [
  { label: "Fecha y hora", value: (row) => dateTime(row.created_at), width: 22, kind: "center" },
  { label: "Pedida por", value: (row) => row.requested_by_name ?? "", width: 26 },
  { label: "Estado", value: (row) => STATES[row.status][0], width: 14, kind: "center" },
  { label: "Tablas con datos", value: (row) => row.tables_count ?? 0, width: 14, kind: "number" },
  { label: "Registros", value: (row) => row.rows_count ?? 0, width: 14, kind: "number" },
  { label: "Archivos", value: (row) => row.files_count ?? 0, width: 12, kind: "number" },
  { label: "Tamaño", value: (row) => bytes(row.size_bytes), width: 12, kind: "center" },
  { label: "Vence", value: (row) => (row.expires_at ? dateTime(row.expires_at) : ""), width: 22, kind: "center" },
  { label: "Descargas", value: (row) => row.download_count, width: 12, kind: "number" },
  { label: "Última descarga", value: (row) => (row.last_downloaded_at ? `${dateTime(row.last_downloaded_at)} · ${row.last_downloaded_by_name ?? ""}` : ""), width: 34 },
  { label: "Huella SHA-256", value: (row) => row.sha256 ?? "", width: 68 },
];

/** Configuración → Respaldo y mantenimiento. */
export function BackupSettings({ toast }: { toast: (text: string, tone?: "success" | "danger" | "warning") => void }) {
  useHelpTopic("respaldo-y-mantenimiento");
  const { can, loading: accessLoading } = useAccess();
  const [data, setData] = useState<Maintenance | null>(null);
  const [error, setError] = useState("");
  const [reload, setReload] = useState(0);
  const [refreshing, setRefreshing] = useState(false);
  const [asking, setAsking] = useState(false);
  const [password, setPassword] = useState("");
  const [passwordError, setPasswordError] = useState("");
  const [sending, setSending] = useState(false);
  const [downloading, setDownloading] = useState<string | null>(null);
  const [exporting, setExporting] = useState<string | null>(null);
  const [restoring, setRestoring] = useState(false);
  const [restore, setRestore] = useState({ target_at: "", scope: "", reason: "", password: "" });
  const [restoreRange, setRestoreRange] = useState({ min: "", max: "" });
  const [restoreErrors, setRestoreErrors] = useState<Record<string, string>>({});

  const load = useCallback(async () => {
    try {
      setData(await apiFetch<Maintenance>("/v1/tenant/maintenance"));
      setError("");
    } catch {
      setError("No se pudo cargar el respaldo de la empresa.");
    } finally {
      setRefreshing(false);
    }
  }, []);

  // eslint-disable-next-line react-hooks/set-state-in-effect -- carga desde la API (y al pulsar Reintentar)
  useEffect(() => { void load(); }, [load, reload]);

  // Mientras se prepara una copia, se mira cada 5 segundos si ya está lista.
  useEffect(() => {
    if (!data?.pending) return;
    const timer = setInterval(() => { void load(); }, 5000);
    return () => clearInterval(timer);
  }, [data?.pending, load]);

  async function requestBackup(event: FormEvent) {
    event.preventDefault();
    if (!password) {
      setPasswordError("Escribe tu contraseña para confirmar.");
      return;
    }
    setSending(true);
    try {
      const result = await apiFetch<{ message: string }>("/v1/tenant/backups", { method: "POST", body: JSON.stringify({ password }) });
      setAsking(false);
      setPassword("");
      setPasswordError("");
      toast(result.message);
      await load();
    } catch (err) {
      if (err instanceof ApiError && err.status === 422) setPasswordError(err.errors?.password?.[0] ?? err.message);
      else {
        setAsking(false);
        toast(err instanceof ApiError ? err.message : "No se pudo pedir la copia.", "danger");
        await load();
      }
    } finally {
      setSending(false);
    }
  }

  function openRestore() {
    const now = Date.now();
    setRestore({ target_at: localInput(new Date(now - 60 * 60 * 1000)), scope: "", reason: "", password: "" });
    setRestoreRange({ min: localInput(new Date(now - 30 * 24 * 60 * 60 * 1000)), max: localInput(new Date(now)) });
    setRestoreErrors({});
    setRestoring(true);
  }

  async function requestRestore(event: FormEvent) {
    event.preventDefault();
    setSending(true);
    try {
      const result = await apiFetch<{ message: string }>("/v1/tenant/restore-requests", {
        method: "POST",
        body: JSON.stringify({ ...restore, target_at: restore.target_at.replace("T", " ") }),
      });
      setRestoring(false);
      toast(result.message);
      await load();
    } catch (err) {
      if (err instanceof ApiError && err.status === 422) {
        setRestoreErrors(Object.fromEntries(Object.entries(err.errors ?? {}).map(([key, list]) => [key, list[0]])));
      } else {
        setRestoring(false);
        toast(err instanceof ApiError ? err.message : "No se pudo enviar el pedido.", "danger");
        await load();
      }
    } finally {
      setSending(false);
    }
  }

  async function copyHash(hash: string) {
    try {
      await navigator.clipboard.writeText(hash);
      toast("Huella copiada.");
    } catch {
      toast("No se pudo copiar la huella.", "danger");
    }
  }

  async function download(row: Backup) {
    setDownloading(row.id);
    try {
      await downloadBackup(row.id);
      toast("Copia descargada. Guárdala en un lugar seguro: contiene todos los datos de tu empresa.");
      await load();
    } catch (err) {
      toast(err instanceof ApiError ? err.message : "No se pudo descargar la copia.", "danger");
      await load();
    } finally {
      setDownloading(null);
    }
  }

  async function quickExport(report: ReportKey, title: string) {
    setExporting(report);
    try {
      const rows = await quickExportReport(report, title);
      toast(`${rows} ${rows === 1 ? "fila exportada" : "filas exportadas"}`);
    } catch {
      toast(`No se pudo exportar el reporte de ${title.toLowerCase()}.`, "danger");
    } finally {
      setExporting(null);
    }
  }

  function exportHistory(format: "xlsx" | "csv") {
    if (!data) return;
    if (format === "xlsx") void exportXlsx("historial-copias", "Historial de copias de datos", HISTORY_EXPORT, data.backups);
    else exportCsv("historial-copias", HISTORY_EXPORT, data.backups);
  }

  function exportRestores(format: "xlsx" | "csv") {
    if (!data) return;
    if (format === "xlsx") void exportXlsx("pedidos-de-restauracion", "Pedidos de restauración", RESTORE_EXPORT, data.restore_requests);
    else exportCsv("pedidos-de-restauracion", RESTORE_EXPORT, data.restore_requests);
  }

  if (error) return <Card><LoadError text={error} onRetry={() => setReload((n) => n + 1)} /></Card>;
  if (!data) return <div className="h-64 animate-pulse rounded-xl bg-[var(--app-surface-muted)]" aria-busy="true" />;

  const canBackup = !accessLoading && data.can_backup;
  const limitReached = data.used_today >= data.daily_limit;
  const lastReady = data.backups.find((row) => row.status === "READY");
  const stale = !data.last_download || data.last_download.days >= data.reminder_days;
  const canExport = can("reports.export");

  const backupTitle = !canBackup
    ? deniedText("tenant.backup")
    : data.pending
    ? "Ya hay una copia en preparación"
    : limitReached
    ? "Tu empresa ya generó su copia de hoy: descárgala del historial o pide otra mañana"
    : "Todos los datos de la empresa en Excel y los archivos subidos, en un ZIP";

  const cols: Column<Backup>[] = [
    { label: "Fecha y hora", render: (row) => <span className="whitespace-nowrap">{dateTime(row.created_at)}</span> },
    { label: "Pedida por", render: (row) => row.requested_by_name ?? "—" },
    {
      label: "Estado",
      render: (row) => (
        <span title={row.status === "FAILED" ? row.error ?? undefined : undefined}>
          <Badge tone={STATES[row.status][1]}>{STATES[row.status][0]}</Badge>
        </span>
      ),
    },
    {
      label: "Contenido",
      render: (row) => row.rows_count === null ? <span className="app-muted">—</span> : (
        <span className="whitespace-nowrap">
          {number(row.rows_count)} registros · {number(row.files_count)} archivos
          {row.files_missing > 0 && <span className="ml-1 text-[color:var(--p-warning-text)]" title="Archivos que no se pudieron leer del almacenamiento">({row.files_missing} sin leer)</span>}
        </span>
      ),
    },
    { label: "Tamaño", num: true, render: (row) => <span className="whitespace-nowrap tabular-nums">{bytes(row.size_bytes)}</span> },
    {
      label: "Huella",
      render: (row) => row.sha256 ? (
        <button type="button" onClick={() => copyHash(row.sha256 as string)} title={`SHA-256: ${row.sha256}. Pulsa para copiarla y compárala con la del archivo descargado.`}
          className="app-muted inline-flex cursor-pointer items-center gap-1 font-mono text-[11.5px] hover:text-[color:var(--p-brand-text)]">
          {row.sha256.slice(0, 10)}… <Copy size={12} aria-hidden="true" />
        </button>
      ) : <span className="app-muted">—</span>,
    },
    {
      label: "Vence",
      render: (row) => row.status === "READY" && row.expires_at ? <span className="whitespace-nowrap">{dateTime(row.expires_at)}</span> : <span className="app-muted">—</span>,
    },
    {
      label: "Descargas", num: true,
      render: (row) => (
        <span className="tabular-nums" title={row.last_downloaded_at ? `Última: ${dateTime(row.last_downloaded_at)} · ${row.last_downloaded_by_name ?? ""}` : undefined}>
          {row.download_count}
        </span>
      ),
    },
    {
      label: "Acción",
      render: (row) => row.downloadable ? (
        <Btn variant="secondary" size="sm" permission="tenant.backup" disabled={downloading !== null} onClick={() => download(row)}>
          <Download size={14} />
          <span>{downloading === row.id ? "Descargando…" : "Descargar"}</span>
        </Btn>
      ) : <span className="app-muted">—</span>,
    },
  ];

  return (
    <>
      <Card>
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div className="min-w-0">
            <h2 className="text-[15px] font-semibold">Respaldo y mantenimiento</h2>
            <p className="app-muted mt-0.5 text-[12.5px]">
              Última copia descargada:{" "}
              {data.last_download ? (
                <strong className="app-text font-semibold">{dateTime(data.last_download.at)}</strong>
              ) : (
                <strong className="app-text font-semibold">ninguna</strong>
              )}
              {data.last_download && ` (${daysText(data.last_download.days)}${data.last_download.by ? `, por ${data.last_download.by}` : ""})`}
            </p>
          </div>
          <div className="app-muted flex flex-wrap items-center gap-x-1.5 gap-y-0.5 text-[12.5px]">
            <Database size={15} aria-hidden="true" />
            <span>Datos: <strong className="app-text font-semibold">{number(data.stats.rows)}</strong> registros · {number(data.stats.tables)} tablas</span>
            <span aria-hidden="true">·</span>
            <span>Archivos: <strong className="app-text font-semibold">{number(data.stats.files)}</strong> ({bytes(data.stats.files_bytes)})</span>
          </div>
        </div>

        <div className="mt-4 flex flex-wrap gap-2">
          <span title={backupTitle}>
            <Btn permission="tenant.backup" disabled={data.pending || limitReached} onClick={() => { setPassword(""); setPasswordError(""); setAsking(true); }}>
              <HardDriveDownload size={16} className={data.pending ? "animate-pulse" : undefined} />
              <span>{data.pending ? "Preparando la copia…" : "Copia completa a este equipo"}</span>
            </Btn>
          </span>
          {lastReady?.downloadable && (
            <Btn variant="secondary" permission="tenant.backup" disabled={downloading !== null} onClick={() => download(lastReady)}>
              <Download size={16} />
              <span>{downloading === lastReady.id ? "Descargando…" : "Descargar la última copia"}</span>
            </Btn>
          )}
          <span title={!canBackup ? deniedText("tenant.backup") : data.restore_open ? "Tu empresa ya tiene un pedido de restauración abierto: soporte te escribirá por correo" : "Pide a soporte volver los datos a una fecha y hora anterior"}>
            <Btn variant="secondary" permission="tenant.backup" disabled={data.restore_open} onClick={openRestore}>
              <RotateCcw size={16} />
              <span>{data.restore_open ? "Restauración pedida" : "Pedir una restauración"}</span>
            </Btn>
          </span>
        </div>

        <div className="mt-4">
          {canBackup ? (
            <Notice tone={stale ? "warn" : "info"}>
              {data.last_download ? (
                stale && <>La última copia se descargó {daysText(data.last_download.days)}: conviene descargar una nueva.</>
              ) : (
                <>Todavía no se ha descargado ninguna copia completa. Descarga una a tu equipo con regularidad.</>
              )}{" "}
              La copia trae todos los datos de tu empresa en Excel y los archivos subidos, en un ZIP. Queda disponible {data.retention_hours} horas y luego se borra del servidor.
            </Notice>
          ) : (
            <Notice>
              Generar o descargar la copia completa no está disponible para tu rol, porque contiene todos los datos de la empresa. Pídesela al administrador.
            </Notice>
          )}
          <p className="app-muted -mt-1.5 text-[12px]">
            Tu empresa no restaura por su cuenta: si necesitas volver los datos a una fecha anterior, pide una restauración y el equipo de soporte la hará con el respaldo del servidor, avisándote por correo.
          </p>
        </div>

        <div className="mt-5">
          <div className="mb-2.5 flex items-center justify-between gap-2">
            <p className="app-muted text-[10.5px] font-semibold uppercase tracking-[.08em]">Exportar datos rápidos</p>
            <Link href="/reports" className="inline-flex items-center gap-1 text-[12.5px] font-medium text-[color:var(--p-brand-text)] hover:underline">
              Módulo de reportes <ArrowUpRight size={14} aria-hidden="true" />
            </Link>
          </div>
          <div className="grid gap-2.5 sm:grid-cols-2 xl:grid-cols-4">
            {QUICK.map((item) => {
              const allowed = can(item.permission) && canExport;
              const reason = !can(item.permission) ? deniedText(item.permission) : !canExport ? deniedText("reports.export") : `Descargar el reporte completo de ${item.title.toLowerCase()} en Excel`;
              return (
                <button
                  key={item.report}
                  type="button"
                  title={reason}
                  disabled={!allowed || exporting !== null}
                  onClick={() => quickExport(item.report, item.title)}
                  className={`flex cursor-pointer items-center gap-3 rounded-xl border px-3.5 py-3 text-left transition hover:shadow-[0_6px_16px_rgba(8,25,55,.10)] disabled:cursor-not-allowed disabled:opacity-55 disabled:hover:shadow-none ${QUICK_TONES[item.report]}`}
                >
                  <span className={`grid h-9 w-9 shrink-0 place-items-center rounded-lg text-white ${item.tone}`}>{item.icon}</span>
                  <span className="grid min-w-0">
                    <strong className="truncate text-[13px] font-semibold">{exporting === item.report ? "Exportando…" : item.title}</strong>
                    <small className="app-muted truncate text-[11.5px]">{allowed ? item.sub : "Sin permiso"}</small>
                  </span>
                  {!allowed && <Lock size={13} className="app-muted ml-auto shrink-0" aria-hidden="true" />}
                </button>
              );
            })}
          </div>
        </div>
      </Card>

      <Card
        title={<span className="inline-flex items-center gap-2"><History size={16} aria-hidden="true" />Historial de copias ({data.backups.length})</span>}
        actions={
          <Btn variant="ghost" size="sm" disabled={refreshing} onClick={() => { setRefreshing(true); void load(); }}>
            <RefreshCw size={14} className={refreshing ? "animate-spin" : undefined} />
            <span>Actualizar lista</span>
          </Btn>
        }
        flush
      >
        <DataTable cols={cols} rows={data.backups} rowKey={(row) => row.id} empty="Todavía no se ha generado ninguna copia." refreshing={refreshing} />
        {data.backups.length > 0 && (
          <div className="flex flex-wrap items-center gap-2 border-t border-[color:var(--app-border)] px-5 py-3">
            <ExportButtons total={data.backups.length} busy={false} onExport={exportHistory} />
            <span className="app-muted text-[12px]">Últimas {data.backups.length} copias</span>
          </div>
        )}
      </Card>

      {data.restore_requests.length > 0 && (
        <Card title={<span className="inline-flex items-center gap-2"><LifeBuoy size={16} aria-hidden="true" />Pedidos de restauración ({data.restore_requests.length})</span>} flush>
          <DataTable
            cols={[
              { label: "Pedido el", render: (row: RestoreRequest) => <span className="whitespace-nowrap">{dateTime(row.created_at)}</span> },
              { label: "Pedido por", render: (row: RestoreRequest) => row.requested_by_name },
              { label: "Volver al", render: (row: RestoreRequest) => <span className="whitespace-nowrap">{dateTime(row.target_at)}</span> },
              { label: "Qué recuperar", render: (row: RestoreRequest) => <span title={row.reason}>{row.scope}</span> },
              { label: "Estado", render: (row: RestoreRequest) => <Badge tone={RESTORE_STATES[row.status][1]}>{RESTORE_STATES[row.status][0]}</Badge> },
              {
                label: "Respuesta de soporte",
                render: (row: RestoreRequest) => row.platform_note
                  ? <span title={row.handled_at ? `${dateTime(row.handled_at)} · ${row.handled_by ?? ""}` : undefined}>{row.platform_note}</span>
                  : <span className="app-muted">—</span>,
              },
            ]}
            rows={data.restore_requests}
            rowKey={(row) => row.id}
            empty=""
          />
          <div className="flex flex-wrap items-center gap-2 border-t border-[color:var(--app-border)] px-5 py-3">
            <ExportButtons total={data.restore_requests.length} busy={false} onExport={exportRestores} />
            <span className="app-muted text-[12px]">Últimos {data.restore_requests.length} pedidos</span>
          </div>
        </Card>
      )}

      {restoring && (
        <Modal
          title="Pedir una restauración"
          size="md"
          onClose={() => !sending && setRestoring(false)}
          footer={
            <>
              <Btn variant="secondary" disabled={sending} onClick={() => setRestoring(false)}>Cancelar</Btn>
              <Btn type="submit" form="restore-request" disabled={sending || !restore.password}>
                <RotateCcw size={16} />
                <span>{sending ? "Enviando…" : "Enviar pedido"}</span>
              </Btn>
            </>
          }
        >
          <form id="restore-request" onSubmit={requestRestore} className="grid gap-3">
            <p className="text-[13px]">
              Soporte volverá los datos de tu empresa al respaldo del servidor más cercano a la fecha que indiques, hasta 30 días atrás.
              Lo que se haya registrado después de esa fecha se pierde, así que descarga antes una copia completa si la necesitas.
              Te responderán por correo y los demás administradores recibirán un aviso.
            </p>
            <Field label="Volver al (fecha y hora)" error={restoreErrors.target_at}>
              <input
                type="datetime-local" className={INPUT} value={restore.target_at}
                min={restoreRange.min} max={restoreRange.max}
                onChange={(event) => setRestore({ ...restore, target_at: event.target.value })}
              />
            </Field>
            <Field label="Qué necesitas recuperar" error={restoreErrors.scope}>
              <input className={INPUT} maxLength={300} value={restore.scope} placeholder="Por ejemplo: las cotizaciones borradas ayer"
                onChange={(event) => setRestore({ ...restore, scope: event.target.value })} />
            </Field>
            <Field label="Qué pasó" error={restoreErrors.reason}>
              <textarea className={`${INPUT} min-h-20`} maxLength={1000} value={restore.reason} placeholder="Cuéntanos qué ocurrió y cuándo lo notaste"
                onChange={(event) => setRestore({ ...restore, reason: event.target.value })} />
            </Field>
            <Field label="Tu contraseña" error={restoreErrors.password}>
              <input type="password" autoComplete="current-password" className={INPUT} value={restore.password}
                onChange={(event) => setRestore({ ...restore, password: event.target.value })} />
            </Field>
          </form>
        </Modal>
      )}

      {asking && (
        <Modal
          title="Copia completa de los datos"
          size="sm"
          onClose={() => !sending && setAsking(false)}
          footer={
            <>
              <Btn variant="secondary" disabled={sending} onClick={() => setAsking(false)}>Cancelar</Btn>
              <Btn type="submit" form="backup-confirm" disabled={sending || !password}>
                <HardDriveDownload size={16} />
                <span>{sending ? "Enviando…" : "Generar copia"}</span>
              </Btn>
            </>
          }
        >
          <form id="backup-confirm" onSubmit={requestBackup} className="grid gap-3">
            <p className="text-[13px]">
              La copia trae todos los datos de tu empresa y sus archivos. Los demás administradores recibirán un aviso y quedará en la auditoría.
              Cuando esté lista te avisaremos y podrás descargarla durante {data.retention_hours} horas.
            </p>
            <Field label="Tu contraseña" error={passwordError}>
              <input
                type="password" autoComplete="current-password" autoFocus className={INPUT} value={password}
                onChange={(event) => { setPassword(event.target.value); setPasswordError(""); }}
              />
            </Field>
          </form>
        </Modal>
      )}
    </>
  );
}
