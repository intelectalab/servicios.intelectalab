"use client";

import { useCallback, useEffect, useState, type FormEvent, type ReactNode } from "react";
import { Brush, Database, HardDrive, LifeBuoy, RefreshCw, RotateCcw, Server } from "lucide-react";
import { ApiError, apiFetch } from "@/lib/api";
import { dateTime } from "@/lib/crm";
import { exportCsv, exportXlsx, type ExportColumn } from "@/lib/export-table";
import { bytes } from "@/components/dashboard/settings/BackupSettings";
import { Badge, Btn, Card, DataTable, ExportButtons, Field, INPUT, Kpi, Kpis, LoadError, Modal, Notice, PageHead, Screen, useToasts, type Column, type Tone } from "@/components/ui/proto";

type ServerBackup = { name: string; label: string; created_at: string; size_bytes: number; database_bytes: number; commit: string };

type TenantBackupRow = {
  id: string;
  tenant_code: string;
  tenant_name: string;
  status: "QUEUED" | "RUNNING" | "READY" | "FAILED" | "EXPIRED";
  requested_by_name: string | null;
  size_bytes: number | null;
  rows_count: number | null;
  files_count: number | null;
  created_at: string;
  finished_at: string | null;
  expires_at: string | null;
  download_count: number;
  last_downloaded_at: string | null;
};

type RestoreRow = {
  id: string;
  tenant_code: string;
  tenant_name: string;
  requested_by_name: string;
  requested_by_email: string;
  target_at: string;
  scope: string;
  reason: string;
  status: "OPEN" | "IN_PROGRESS" | "DONE" | "REJECTED";
  platform_note: string | null;
  handled_by: string | null;
  handled_at: string | null;
  created_at: string;
};

const RESTORE_STATES: Record<RestoreRow["status"], [string, Tone]> = {
  OPEN: ["Nuevo", "info"],
  IN_PROGRESS: ["En curso", "warning"],
  DONE: ["Restaurado", "success"],
  REJECTED: ["Rechazado", "danger"],
};

const RESTORE_EXPORT: ExportColumn<RestoreRow>[] = [
  { label: "Pedido el", value: (row) => dateTime(row.created_at), width: 22, kind: "center" },
  { label: "Empresa", value: (row) => `${row.tenant_name} (${row.tenant_code})`, width: 34 },
  { label: "Pedido por", value: (row) => `${row.requested_by_name} · ${row.requested_by_email}`, width: 40 },
  { label: "Volver al", value: (row) => dateTime(row.target_at), width: 22, kind: "center" },
  { label: "Qué recuperar", value: (row) => row.scope, width: 40 },
  { label: "Qué pasó", value: (row) => row.reason, width: 50 },
  { label: "Estado", value: (row) => RESTORE_STATES[row.status][0], width: 14, kind: "center" },
  { label: "Respuesta", value: (row) => row.platform_note ?? "", width: 50 },
  { label: "Atendido", value: (row) => (row.handled_at ? `${dateTime(row.handled_at)} · ${row.handled_by ?? ""}` : ""), width: 34 },
];

type Data = {
  server: {
    database_size: number;
    database_tables: number;
    postgres: string;
    php: string;
    laravel: string;
    commit: string | null;
    disk_free: number | null;
    disk_total: number | null;
    queue_pending: number;
    queue_failed: number;
    scheduler_last_run: string | null;
  };
  /** null mientras el script de respaldo del servidor no haya dejado su archivo de estado. */
  server_backups: { generated_at: string | null; keep: number | null; items: ServerBackup[] } | null;
  tenant_backups: TenantBackupRow[];
  restore_requests: RestoreRow[];
  settings: { backup_reminder_days: number; backup_retention_hours: number };
};

const STATES: Record<TenantBackupRow["status"], [string, Tone]> = {
  QUEUED: ["En cola", "info"],
  RUNNING: ["Preparando", "info"],
  READY: ["Lista", "success"],
  FAILED: ["Fallida", "danger"],
  EXPIRED: ["Vencida", "muted"],
};

const hoursSince = (value: string | null) => (value ? (Date.now() - new Date(value).getTime()) / 3_600_000 : null);

const TENANT_EXPORT: ExportColumn<TenantBackupRow>[] = [
  { label: "Fecha y hora", value: (row) => dateTime(row.created_at), width: 22, kind: "center" },
  { label: "Empresa", value: (row) => `${row.tenant_name} (${row.tenant_code})`, width: 34 },
  { label: "Pedida por", value: (row) => row.requested_by_name ?? "", width: 26 },
  { label: "Estado", value: (row) => STATES[row.status][0], width: 14, kind: "center" },
  { label: "Registros", value: (row) => row.rows_count ?? 0, width: 14, kind: "number" },
  { label: "Archivos", value: (row) => row.files_count ?? 0, width: 12, kind: "number" },
  { label: "Tamaño", value: (row) => bytes(row.size_bytes), width: 12, kind: "center" },
  { label: "Descargas", value: (row) => row.download_count, width: 12, kind: "number" },
  { label: "Última descarga", value: (row) => (row.last_downloaded_at ? dateTime(row.last_downloaded_at) : ""), width: 22, kind: "center" },
];

function Info({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div className="min-w-0">
      <dt className="app-muted text-[11px] font-semibold uppercase tracking-[.05em]">{label}</dt>
      <dd className="mt-0.5 truncate text-[13px] font-medium">{children}</dd>
    </div>
  );
}

/** Consola → Plataforma → Respaldo y mantenimiento. */
export function PlatformMaintenanceView() {
  const { toast, toasts } = useToasts();
  const [data, setData] = useState<Data | null>(null);
  const [error, setError] = useState("");
  const [refreshing, setRefreshing] = useState(false);
  const [form, setForm] = useState({ backup_reminder_days: "", backup_retention_hours: "" });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);
  const [confirmCache, setConfirmCache] = useState(false);
  const [clearing, setClearing] = useState(false);
  const [attending, setAttending] = useState<RestoreRow | null>(null);
  const [answer, setAnswer] = useState({ status: "IN_PROGRESS" as RestoreRow["status"], note: "" });
  const [answerError, setAnswerError] = useState("");

  const load = useCallback(async () => {
    try {
      const result = await apiFetch<Data>("/v1/superadmin/maintenance");
      setData(result);
      setForm({ backup_reminder_days: String(result.settings.backup_reminder_days), backup_retention_hours: String(result.settings.backup_retention_hours) });
      setError("");
    } catch {
      setError("No se pudo cargar el estado del servidor.");
    } finally {
      setRefreshing(false);
    }
  }, []);

  // eslint-disable-next-line react-hooks/set-state-in-effect -- carga inicial desde la API
  useEffect(() => { void load(); }, [load]);

  async function save(event: FormEvent) {
    event.preventDefault();
    setSaving(true);
    setErrors({});
    try {
      const result = await apiFetch<{ message: string }>("/v1/superadmin/maintenance/settings", {
        method: "PUT",
        body: JSON.stringify({ backup_reminder_days: Number(form.backup_reminder_days), backup_retention_hours: Number(form.backup_retention_hours) }),
      });
      toast(result.message);
      await load();
    } catch (err) {
      if (err instanceof ApiError && err.errors) setErrors(Object.fromEntries(Object.entries(err.errors).map(([key, value]) => [key, value[0]])));
      else toast(err instanceof ApiError ? err.message : "No se pudieron guardar los ajustes.", "danger");
    } finally {
      setSaving(false);
    }
  }

  async function clearCache() {
    setClearing(true);
    try {
      const result = await apiFetch<{ message: string }>("/v1/superadmin/maintenance/clear-cache", { method: "POST" });
      toast(result.message);
      setConfirmCache(false);
    } catch (err) {
      toast(err instanceof ApiError ? err.message : "No se pudo limpiar la caché.", "danger");
    } finally {
      setClearing(false);
    }
  }

  function attend(row: RestoreRow) {
    setAnswer({ status: row.status === "OPEN" ? "IN_PROGRESS" : "DONE", note: row.platform_note ?? "" });
    setAnswerError("");
    setAttending(row);
  }

  async function saveAnswer(event: FormEvent) {
    event.preventDefault();
    if (!attending) return;
    setSaving(true);
    try {
      const result = await apiFetch<{ message: string }>(`/v1/superadmin/maintenance/restore-requests/${attending.id}`, {
        method: "PUT",
        body: JSON.stringify(answer),
      });
      toast(result.message);
      setAttending(null);
      await load();
    } catch (err) {
      if (err instanceof ApiError && err.status === 422) setAnswerError(err.errors?.note?.[0] ?? err.errors?.status?.[0] ?? err.message);
      else {
        toast(err instanceof ApiError ? err.message : "No se pudo actualizar el pedido.", "danger");
        setAttending(null);
        await load();
      }
    } finally {
      setSaving(false);
    }
  }

  function exportRestores(format: "xlsx" | "csv") {
    if (!data) return;
    if (format === "xlsx") void exportXlsx("pedidos-de-restauracion", "Pedidos de restauración", RESTORE_EXPORT, data.restore_requests);
    else exportCsv("pedidos-de-restauracion", RESTORE_EXPORT, data.restore_requests);
  }

  function exportTenant(format: "xlsx" | "csv") {
    if (!data) return;
    if (format === "xlsx") void exportXlsx("copias-empresas", "Copias de datos de las empresas", TENANT_EXPORT, data.tenant_backups);
    else exportCsv("copias-empresas", TENANT_EXPORT, data.tenant_backups);
  }

  if (error) return <Screen><Card><LoadError text={error} onRetry={() => { setError(""); void load(); }} /></Card></Screen>;
  if (!data) return <Screen><div className="h-64 animate-pulse rounded-xl bg-[var(--app-surface-muted)]" aria-busy="true" /></Screen>;

  const { server } = data;
  const serverBackups = data.server_backups?.items ?? [];
  const lastServerBackup = serverBackups[0] ?? null;
  const backupAge = hoursSince(lastServerBackup?.created_at ?? null);
  const schedulerAge = hoursSince(server.scheduler_last_run);
  const diskUsed = server.disk_total && server.disk_free !== null ? 1 - server.disk_free / server.disk_total : null;
  const dirty = form.backup_reminder_days !== String(data.settings.backup_reminder_days) || form.backup_retention_hours !== String(data.settings.backup_retention_hours);

  const serverCols: Column<ServerBackup>[] = [
    { label: "Respaldo", render: (row) => <span className="font-medium">{row.label || row.name}</span> },
    { label: "Fecha y hora", render: (row) => <span className="whitespace-nowrap">{row.created_at ? dateTime(row.created_at) : "—"}</span> },
    { label: "Base de datos", num: true, render: (row) => <span className="tabular-nums">{bytes(row.database_bytes)}</span> },
    { label: "Total", num: true, render: (row) => <span className="tabular-nums">{bytes(row.size_bytes)}</span> },
    { label: "Versión", render: (row) => <code className="text-[12px]">{row.commit || "—"}</code> },
  ];

  const openRestores = data.restore_requests.filter((row) => row.status === "OPEN" || row.status === "IN_PROGRESS").length;
  const restoreCols: Column<RestoreRow>[] = [
    { label: "Pedido el", render: (row) => <span className="whitespace-nowrap">{dateTime(row.created_at)}</span> },
    {
      label: "Empresa",
      render: (row) => (
        <div className="min-w-[150px]">
          <strong className="font-semibold">{row.tenant_name}</strong>
          <small className="app-muted block text-xs">{row.tenant_code} · {row.requested_by_name}</small>
        </div>
      ),
    },
    { label: "Volver al", render: (row) => <span className="whitespace-nowrap font-medium">{dateTime(row.target_at)}</span> },
    {
      label: "Qué recuperar",
      render: (row) => (
        <div className="min-w-[200px] max-w-[360px]">
          <span className="block">{row.scope}</span>
          <small className="app-muted block text-xs">{row.reason}</small>
        </div>
      ),
    },
    { label: "Estado", render: (row) => <Badge tone={RESTORE_STATES[row.status][1]}>{RESTORE_STATES[row.status][0]}</Badge> },
    {
      label: "Acción",
      render: (row) => row.status === "OPEN" || row.status === "IN_PROGRESS" ? (
        <Btn variant="secondary" size="sm" onClick={() => attend(row)}>Atender</Btn>
      ) : (
        <span className="app-muted text-xs" title={row.platform_note ?? undefined}>{row.handled_by ?? "—"}</span>
      ),
    },
  ];

  const tenantCols: Column<TenantBackupRow>[] = [
    { label: "Fecha y hora", render: (row) => <span className="whitespace-nowrap">{dateTime(row.created_at)}</span> },
    {
      label: "Empresa",
      render: (row) => (
        <div className="min-w-[150px]">
          <strong className="font-semibold">{row.tenant_name}</strong>
          <small className="app-muted block text-xs">{row.tenant_code}</small>
        </div>
      ),
    },
    { label: "Pedida por", render: (row) => row.requested_by_name ?? "—" },
    { label: "Estado", render: (row) => <Badge tone={STATES[row.status][1]}>{STATES[row.status][0]}</Badge> },
    { label: "Contenido", render: (row) => (row.rows_count === null ? <span className="app-muted">—</span> : <span className="whitespace-nowrap">{row.rows_count.toLocaleString("es-PE")} registros · {(row.files_count ?? 0).toLocaleString("es-PE")} archivos</span>) },
    { label: "Tamaño", num: true, render: (row) => <span className="whitespace-nowrap tabular-nums">{bytes(row.size_bytes)}</span> },
    {
      label: "Descargas", num: true,
      render: (row) => <span className="tabular-nums" title={row.last_downloaded_at ? `Última: ${dateTime(row.last_downloaded_at)}` : undefined}>{row.download_count}</span>,
    },
  ];

  return (
    <Screen>
      <PageHead
        title="Respaldo y mantenimiento"
        sub="Estado del servidor, respaldos del servidor y copias que piden las empresas."
        actions={
          <>
            <Btn variant="secondary" disabled={refreshing} onClick={() => { setRefreshing(true); void load(); }}>
              <RefreshCw size={16} className={refreshing ? "animate-spin" : undefined} />
              <span>Actualizar</span>
            </Btn>
            <Btn variant="danger-ghost" onClick={() => setConfirmCache(true)}>
              <Brush size={16} />
              <span>Limpiar caché</span>
            </Btn>
          </>
        }
      />

      <Kpis>
        <Kpi label="Base de datos" value={bytes(server.database_size)} sub={`${server.database_tables} tablas`} icon={<Database size={20} />} />
        <Kpi
          label="Disco libre"
          value={bytes(server.disk_free)}
          sub={server.disk_total ? `de ${bytes(server.disk_total)}` : undefined}
          icon={<HardDrive size={20} />}
          tone={diskUsed !== null && diskUsed > 0.85 ? "danger" : "brand"}
        />
        <Kpi
          label="Último respaldo del servidor"
          value={lastServerBackup ? dateTime(lastServerBackup.created_at) : "Ninguno"}
          sub={lastServerBackup ? bytes(lastServerBackup.size_bytes) : "No hay respaldos registrados"}
          icon={<Server size={20} />}
          tone={backupAge === null || backupAge > 24 ? "warning" : "success"}
        />
        <Kpi
          label="Tareas programadas"
          value={server.scheduler_last_run ? dateTime(server.scheduler_last_run) : "Sin registro"}
          sub={schedulerAge === null ? "No han corrido todavía" : schedulerAge > 0.25 ? "No corren hace más de 15 minutos" : "Corriendo"}
          icon={<RefreshCw size={20} />}
          tone={schedulerAge === null || schedulerAge > 0.25 ? "warning" : "success"}
        />
      </Kpis>

      <Card title="Estado del servidor">
        <dl className="grid grid-cols-2 gap-x-4 gap-y-3 md:grid-cols-4">
          <Info label="PostgreSQL">{server.postgres}</Info>
          <Info label="PHP">{server.php}</Info>
          <Info label="Laravel">{server.laravel}</Info>
          <Info label="Versión publicada"><code className="text-[12.5px]">{server.commit ?? "—"}</code></Info>
          <Info label="Tareas en cola">{server.queue_pending}</Info>
          <Info label="Tareas fallidas">
            <span className={server.queue_failed > 0 ? "text-[color:var(--p-danger-text)]" : undefined}>{server.queue_failed}</span>
          </Info>
          <Info label="Disco usado">{diskUsed === null ? "—" : `${Math.round(diskUsed * 100)} %`}</Info>
          <Info label="Copias de empresas">{data.tenant_backups.length}</Info>
        </dl>
      </Card>

      <Card
        title={`Respaldos del servidor (${serverBackups.length})`}
        actions={
          <span title="Restaurar reemplaza los datos de todas las empresas: se hace por el acceso al servidor, siguiendo el LEEME de los respaldos.">
            <Btn variant="secondary" size="sm" disabled>
              <RotateCcw size={14} />
              <span>Restaurar</span>
            </Btn>
          </span>
        }
        flush
      >
        <div className="px-5 pt-3">
          {backupAge === null ? (
            <Notice tone="warn">No hay respaldos del servidor registrados. El script de respaldo los anota al terminar cada copia.</Notice>
          ) : backupAge > 24 ? (
            <Notice tone="warn">El último respaldo del servidor tiene más de un día. Avisa a quien administra el servidor.</Notice>
          ) : null}
          <p className="app-muted mb-3 text-[12px]">
            Desde aquí no se descargan ni se restauran: traen los datos de todas las empresas y la configuración del servidor. Se restauran por el acceso al servidor siguiendo el LEEME de los respaldos.
            {data.server_backups?.keep ? ` El servidor guarda los ${data.server_backups.keep} más recientes.` : ""}
          </p>
        </div>
        {serverBackups.length > 0 && <DataTable cols={serverCols} rows={serverBackups} rowKey={(row) => row.name} />}
      </Card>

      <Card title={<span className="inline-flex items-center gap-2"><LifeBuoy size={16} aria-hidden="true" />Pedidos de restauración ({data.restore_requests.length})</span>} flush>
        <div className="px-5 pt-3">
          {openRestores > 0 && <Notice tone="warn">{openRestores === 1 ? "Hay 1 pedido sin cerrar." : `Hay ${openRestores} pedidos sin cerrar.`} A quien lo pidió le llega cada respuesta por correo.</Notice>}
          <p className="app-muted mb-3 text-[12px]">
            Las empresas no restauran por su cuenta: lo piden desde su Configuración. Se restaura por el acceso al servidor con el respaldo más cercano anterior a la fecha pedida,
            solo los datos de esa empresa, con <code className="text-[11.5px]">restaurar_empresa.sh</code> (primero revisa sin cambiar nada; el procedimiento está en docs/restaurar-una-empresa.md).
          </p>
        </div>
        <DataTable cols={restoreCols} rows={data.restore_requests} rowKey={(row) => row.id} empty="Ninguna empresa ha pedido una restauración." />
        {data.restore_requests.length > 0 && (
          <div className="flex flex-wrap items-center gap-2 border-t border-[color:var(--app-border)] px-5 py-3">
            <ExportButtons total={data.restore_requests.length} busy={false} onExport={exportRestores} />
          </div>
        )}
      </Card>

      <Card title={`Copias de las empresas (${data.tenant_backups.length})`} flush>
        <p className="app-muted px-5 pt-3 text-[12px]">Las piden los administradores de cada empresa desde su Configuración. La consola ve quién y cuándo, nunca el contenido.</p>
        <DataTable cols={tenantCols} rows={data.tenant_backups} rowKey={(row) => row.id} empty="Ninguna empresa ha pedido una copia de sus datos." />
        {data.tenant_backups.length > 0 && (
          <div className="flex flex-wrap items-center gap-2 border-t border-[color:var(--app-border)] px-5 py-3">
            <ExportButtons total={data.tenant_backups.length} busy={false} onExport={exportTenant} />
          </div>
        )}
      </Card>

      <Card title="Ajustes de las copias de las empresas">
        <form onSubmit={save} className="grid gap-3 md:grid-cols-[1fr_1fr_auto] md:items-end">
          <Field label="Recordar descargar una copia cada (días)" error={errors.backup_reminder_days} hint="Entre 1 y 90 días.">
            <input type="number" min={1} max={90} className={INPUT} value={form.backup_reminder_days} onChange={(event) => setForm({ ...form, backup_reminder_days: event.target.value })} />
          </Field>
          <Field label="Cada copia queda disponible (horas)" error={errors.backup_retention_hours} hint="Entre 1 y 168 horas; luego se borra del servidor.">
            <input type="number" min={1} max={168} className={INPUT} value={form.backup_retention_hours} onChange={(event) => setForm({ ...form, backup_retention_hours: event.target.value })} />
          </Field>
          <div className="md:pb-5">
            <Btn type="submit" disabled={saving || !dirty}>{saving ? "Guardando…" : "Guardar"}</Btn>
          </div>
        </form>
      </Card>

      {attending && (
        <Modal
          title={`Pedido de restauración · ${attending.tenant_name}`}
          size="md"
          onClose={() => !saving && setAttending(null)}
          footer={
            <>
              <Btn variant="secondary" disabled={saving} onClick={() => setAttending(null)}>Cancelar</Btn>
              <Btn type="submit" form="restore-answer" disabled={saving}>{saving ? "Guardando…" : "Guardar y avisar"}</Btn>
            </>
          }
        >
          <form id="restore-answer" onSubmit={saveAnswer} className="grid gap-3">
            <dl className="grid grid-cols-2 gap-x-4 gap-y-2.5">
              <Info label="Volver al">{dateTime(attending.target_at)}</Info>
              <Info label="Pedido el">{dateTime(attending.created_at)}</Info>
              <Info label="Pedido por">{attending.requested_by_name}</Info>
              <Info label="Correo">{attending.requested_by_email}</Info>
            </dl>
            <div className="rounded-lg border border-[color:var(--app-border)] p-3 text-[13px]">
              <p className="font-semibold">{attending.scope}</p>
              <p className="app-muted mt-1 whitespace-pre-line">{attending.reason}</p>
            </div>
            <Field label="Estado">
              <select className={INPUT} value={answer.status} onChange={(event) => setAnswer({ ...answer, status: event.target.value as RestoreRow["status"] })}>
                <option value="IN_PROGRESS">En curso</option>
                <option value="DONE">Restaurado</option>
                <option value="REJECTED">Rechazado</option>
              </select>
            </Field>
            <Field label="Respuesta para la empresa" error={answerError} hint={answer.status === "IN_PROGRESS" ? "Opcional mientras está en curso." : "Obligatoria al cerrarlo: qué se restauró o por qué no."}>
              <textarea className={`${INPUT} min-h-20`} maxLength={1000} value={answer.note} onChange={(event) => setAnswer({ ...answer, note: event.target.value })} />
            </Field>
          </form>
        </Modal>
      )}

      {confirmCache && (
        <Modal
          title="Limpiar caché"
          size="sm"
          onClose={() => !clearing && setConfirmCache(false)}
          footer={
            <>
              <Btn variant="secondary" disabled={clearing} onClick={() => setConfirmCache(false)}>Cancelar</Btn>
              <Btn variant="danger" disabled={clearing} onClick={clearCache}>{clearing ? "Limpiando caché…" : "Limpiar caché"}</Btn>
            </>
          }
        >
          <p className="text-[13px]">
            Se borra la caché de configuración, rutas, vistas y eventos, y se vuelven a leer los ajustes de la plataforma. No cierra sesiones, no borra
            códigos de verificación pendientes ni reinicia los contadores de intentos de ingreso. Queda en la auditoría de plataforma.
          </p>
        </Modal>
      )}
      {toasts}
    </Screen>
  );
}
