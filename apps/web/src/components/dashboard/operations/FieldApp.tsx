"use client";

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { Camera, Clock, Image as ImageIcon, MapPin, Navigation, Package, RefreshCw, ScanBarcode, Trash2, Upload, Wifi, WifiOff } from "lucide-react";
import { apiFetch } from "@/lib/api";
import { stateOf } from "@/lib/commercial";
import { dateTime, firstError } from "@/lib/crm";
import { WORK_ORDER_STATES } from "@/lib/operations";
import {
  applyOp, dropOp, effectiveStatus, enqueueOp, isNetworkError, newOp, offlineMode, queuedOps, savedRoute, saveRoute, setOfflineMode, syncLog, syncQueue,
  type FieldOp, type FieldOpKind, type SyncEntry,
} from "@/lib/field-queue";
import { Badge, Btn, Card, Chip, Field, Filters, FormGrid, INPUT, LoadError, Modal, PageHead, Screen, useToasts } from "@/components/ui/proto";
import { PickSelect } from "@/components/ui/pick-select";
import { FieldMap } from "@/components/dashboard/operations/FieldMap";
import { FieldAppFrame } from "@/components/dashboard/operations/FieldAppFrame";
import { useFieldMode } from "@/lib/field-mode";
import { ReasonModal } from "@/components/dashboard/crm/CrmModals";
import { TimeEntryFormModal } from "@/components/dashboard/operations/ProjectModals";
import { EvidencePreviewModal, type EvidencePhotoItem } from "@/components/dashboard/operations/WorkOrderModals";
import type { FieldMaterial, FieldOrder, FieldRoute, FieldStockItem, TimeEntryOptions } from "@/types/operations";

const BLUE = "#1B8FC9";
const DONE_TEXT: Record<FieldOpKind, string> = {
  start: "Visita iniciada", unblock: "Visita reanudada", block: "Visita bloqueada", complete: "Visita completada",
  check: "Checklist actualizado", evidence: "Evidencia adjunta", evidence_remove: "Evidencia retirada",
  material: "Material registrado",
};

/** Enlace para abrir la navegación del teléfono hacia la visita. */
function directions(order: FieldOrder): string | null {
  const target = order.latitude !== null && order.longitude !== null ? `${order.latitude},${order.longitude}` : order.location;
  return target ? `https://www.google.com/maps/dir/?api=1&destination=${encodeURIComponent(target)}` : null;
}

/** Mapa esquemático (sin internet): las visitas ubicadas, numeradas en el orden sugerido y unidas por la ruta. */
function RouteMap({ orders, statusOf }: { orders: FieldOrder[]; statusOf: (order: FieldOrder) => string }) {
  const points = orders.map((order, index) => ({ order, index })).filter(({ order }) => order.latitude !== null && order.longitude !== null);
  if (!points.length) {
    return <p className="app-muted px-4 py-7 text-center text-[12.5px]">Sin ubicaciones para mostrar. Indica las coordenadas en la orden de trabajo.</p>;
  }

  const W = 320, H = 190, pad = 0.012;
  const lats = points.map(({ order }) => order.latitude as number), lngs = points.map(({ order }) => order.longitude as number);
  const minLat = Math.min(...lats) - pad, maxLat = Math.max(...lats) + pad, minLng = Math.min(...lngs) - pad, maxLng = Math.max(...lngs) + pad;
  const xy = (order: FieldOrder): [number, number] => [
    (((order.longitude as number) - minLng) / (maxLng - minLng || 1)) * (W - 30) + 15,
    (1 - ((order.latitude as number) - minLat) / (maxLat - minLat || 1)) * (H - 30) + 15,
  ];
  const path = points.map(({ order }, index) => `${index ? "L" : "M"}${xy(order).map((n) => n.toFixed(1)).join(" ")}`).join(" ");

  return (
    <div className="px-3 pt-2.5">
      <svg viewBox={`0 0 ${W} ${H}`} role="img" aria-label="Mapa de visitas del día" className="block h-auto w-full rounded-lg">
        <rect width={W} height={H} fill="var(--app-surface-muted)" />
        {[40, 95, 150].map((y) => <path key={`h${y}`} d={`M0 ${y} C 80 ${y - 18}, 160 ${y + 22}, ${W} ${y - 6}`} fill="none" stroke="var(--app-surface)" strokeWidth={6} />)}
        {[70, 170, 260].map((x) => <path key={`v${x}`} d={`M${x} 0 C ${x - 15} 60, ${x + 20} 120, ${x - 5} ${H}`} fill="none" stroke="var(--app-surface)" strokeWidth={6} />)}
        <path d={path} fill="none" stroke={BLUE} strokeWidth={3} strokeDasharray="6 5" />
        {points.map(({ order, index }) => {
          const [x, y] = xy(order);
          return (
            <g key={order.id}>
              <circle cx={x} cy={y} r={11} fill={statusOf(order) === "IN_PROGRESS" ? "var(--p-warning-text)" : BLUE} stroke="var(--app-surface)" strokeWidth={2.5} />
              <text x={x} y={y + 4} textAnchor="middle" fill="#fff" fontSize={11} fontWeight={700}>{index + 1}</text>
            </g>
          );
        })}
      </svg>
    </div>
  );
}

export default function FieldApp() {
  const { toast, toasts } = useToasts();
  // Al técnico se le abre como app del teléfono (sin el ERP alrededor); quien supervisa ve «Ver como».
  const { fullScreen } = useFieldMode();
  const [technicianId, setTechnicianId] = useState("");
  const [route, setRoute] = useState<FieldRoute | null>(null);
  const [error, setError] = useState("");
  const [offline, setOffline] = useState(false);
  const [queue, setQueue] = useState<FieldOp[]>([]);
  const [log, setLog] = useState<SyncEntry[]>([]);
  const [busy, setBusy] = useState(false);
  const [now, setNow] = useState("");
  const [blocking, setBlocking] = useState<FieldOrder | null>(null);
  const [logging, setLogging] = useState<FieldOrder | null>(null);
  const [timeOptions, setTimeOptions] = useState<TimeEntryOptions | null>(null);

  const viewerId = route?.viewer_id ?? "";

  const refreshQueue = useCallback(async (userId: string) => {
    if (!userId) return;
    setQueue(await queuedOps(userId).catch(() => []));
    setLog(syncLog(userId));
  }, []);

  /** Carga la ruta; sin señal, muestra la última que esta sesión vio. Devuelve si hubo respuesta. */
  const load = useCallback(async (technician: string, keepOffline = false): Promise<boolean> => {
    try {
      const next = await apiFetch<FieldRoute>(`/v1/field/route${technician ? `?user=${technician}` : ""}`);
      saveRoute(next);
      setRoute(next);
      setError("");
      if (!keepOffline) setOffline(false);
      await refreshQueue(next.viewer_id);
      return true;
    } catch (err) {
      if (!isNetworkError(err)) {
        setError(firstError(err, "No se pudo cargar la ruta."));
        return true;
      }
      const saved = savedRoute(technician || undefined);
      if (saved) {
        setRoute(saved);
        setError("");
        await refreshQueue(saved.viewer_id);
      } else {
        setError("Sin conexión, y este teléfono aún no tiene guardada tu ruta. Vuelve a intentarlo con señal.");
      }
      setOffline(true);
      return false;
    }
  }, [refreshQueue]);

  useEffect(() => {
    // Guarda la pantalla en el teléfono para poder abrirla después sin señal (public/sw.js). Solo en producción:
    // en desarrollo los archivos cambian a cada rato.
    if (process.env.NODE_ENV === "production" && "serviceWorker" in navigator) {
      navigator.serviceWorker.register("/sw.js", { scope: "/", updateViaCache: "none" }).catch(() => undefined);
    }
  }, []);

  useEffect(() => {
    // Si la persona eligió trabajar sin conexión, se respeta al volver a abrir la app.
    const manual = offlineMode();
    const saved = manual ? savedRoute(technicianId || undefined) : null;
    const start = async () => {
      if (saved) {
        setRoute(saved);
        setOffline(true);
        await refreshQueue(saved.viewer_id);
      } else {
        await load(technicianId);
      }
    };
    start();
  }, [technicianId, load, refreshQueue]);

  useEffect(() => {
    const tick = () => setNow(new Date().toLocaleTimeString("es-PE", { hour: "2-digit", minute: "2-digit", hour12: false }));
    tick();
    const timer = window.setInterval(tick, 30_000);
    // El teléfono avisa cuando pierde la red.
    const down = () => setOffline(true);
    window.addEventListener("offline", down);
    return () => {
      window.clearInterval(timer);
      window.removeEventListener("offline", down);
    };
  }, []);

  /** Ejecuta un cambio: con señal va a la API; sin ella (o si se cae) queda guardado en el teléfono. */
  async function perform(order: FieldOrder, kind: FieldOpKind, extra: Partial<FieldOp> = {}): Promise<boolean> {
    if (!viewerId) return false;
    const label = `${DONE_TEXT[kind]}${extra.fileName ? ` · ${extra.fileName}` : ""} · ${order.code}`;
    const op = newOp({ userId: viewerId, workOrderId: order.id, kind, label, ...extra });
    const keep = async () => {
      await enqueueOp(op);
      await refreshQueue(viewerId);
      toast("Guardado en el teléfono", "warning", "Se sincronizará al recuperar la conexión");
    };

    setBusy(true);
    try {
      if (offline) {
        await keep();
        return true;
      }
      await applyOp(op);
      toast(DONE_TEXT[kind]);
      await load(technicianId);
      return true;
    } catch (err) {
      if (isNetworkError(err)) {
        setOffline(true);
        await keep();
        return true;
      }
      toast(firstError(err, "No se pudo completar la acción."), "danger");
      await load(technicianId);
      return false;
    } finally {
      setBusy(false);
    }
  }

  async function toggleNetwork() {
    if (!offline) {
      setOfflineMode(true);
      setOffline(true);
      toast("Modo sin conexión: los cambios se guardan en el teléfono", "warning");
      return;
    }
    setBusy(true);
    setOfflineMode(false);
    const reached = await load(technicianId);
    setBusy(false);
    if (reached) toast("Conexión recuperada", "success", queue.length ? `Pulsa Sincronizar para enviar ${queue.length} cambio(s)` : undefined);
    else toast("Aún no hay conexión con el servidor.", "danger");
  }

  async function sync() {
    setBusy(true);
    try {
      const results = await syncQueue(viewerId);
      const bad = results.filter((entry) => !entry.ok);
      const left = (await queuedOps(viewerId).catch(() => [])).length;
      toast(
        `${results.length - bad.length} cambio(s) sincronizados`,
        bad.length || left ? "warning" : "success",
        bad.length ? `${bad.length} rechazado(s): ${bad[0].message}` : left ? `${left} siguen en el teléfono: se cortó la conexión` : undefined,
      );
      await load(technicianId);
    } finally {
      setBusy(false);
    }
  }

  function openLogging(order: FieldOrder) {
    setLogging(order);
    if (!timeOptions) apiFetch<TimeEntryOptions>("/v1/time-entries/options").then(setTimeOptions).catch(() => setTimeOptions({ projects: [], work_orders: [] }));
  }

  if (error && !route && fullScreen) {
    return (
      <FieldAppFrame now={now} offline={offline} busy={busy} pending={null} queued={queue.length} onToggleNetwork={toggleNetwork}>
        <div className="p-3"><Card><LoadError text={error} onRetry={() => load(technicianId)} /></Card></div>
        {toasts}
      </FieldAppFrame>
    );
  }

  if (error && !route) {
    return (
      <Screen>
        <PageHead title="App del técnico" />
        <Card><LoadError text={error} onRetry={() => load(technicianId)} /></Card>
        {toasts}
      </Screen>
    );
  }

  const pendingFor = (order: FieldOrder) => queue.filter((op) => op.workOrderId === order.id);
  const statusOf = (order: FieldOrder) => effectiveStatus(order.status, pendingFor(order));
  // Lo que el técnico ya cerró sin conexión deja de estar pendiente, aunque aún no se haya enviado.
  const orders = (route?.orders ?? []).filter((order) => statusOf(order) !== "COMPLETED");
  const technicians = route?.technicians ?? [];
  const viewingOther = Boolean(route && route.technician.id !== route.viewer_id);

  const appBody = (
    <>
      {queue.length > 0 && (
        <div className="flex flex-wrap items-center gap-x-2.5 gap-y-1.5 border-b border-[color:var(--p-notice-line)] bg-[var(--p-notice-bg)] px-3.5 py-2.5 text-[13px] text-[color:var(--p-notice-text)]">
          <RefreshCw size={17} aria-hidden="true" />
          <span><strong className="font-semibold">{queue.length}</strong> cambio(s) guardados en el teléfono</span>
          {offline ? (
            <small className="w-full text-xs">Se enviarán al recuperar la señal</small>
          ) : (
            <span className="ml-auto"><Btn size="sm" onClick={sync} disabled={busy}>Sincronizar</Btn></span>
          )}
        </div>
      )}

      <FieldMap
        offline={offline}
        points={orders.flatMap((order, index) => (order.latitude !== null && order.longitude !== null
          ? [{ id: order.id, number: index + 1, latitude: order.latitude, longitude: order.longitude, title: order.title, active: statusOf(order) === "IN_PROGRESS" }]
          : []))}
        fallback={<RouteMap orders={orders} statusOf={statusOf} />}
      />

      <div className="grid gap-2.5 px-3 pb-4 pt-2.5">
        {!route ? (
          <div className="h-28 animate-pulse rounded-lg bg-[var(--app-surface)]" aria-busy="true" />
        ) : orders.length ? (
          orders.map((order, index) => (
            <VisitCard
              key={order.id}
              order={order}
              number={index + 1}
              pending={pendingFor(order)}
              offline={offline}
              busy={busy}
              toast={toast}
              mobileWarehouse={route.mobile_warehouse ?? null}
              stockItems={route.stock_items ?? []}
              onAct={(kind, extra) => perform(order, kind, extra)}
              onDropOp={async (opId) => {
                await dropOp(opId);
                await refreshQueue(viewerId);
              }}
              onBlock={() => setBlocking(order)}
              onHours={() => openLogging(order)}
            />
          ))
        ) : (
          <p className="app-muted px-4 py-5 text-center">Sin visitas pendientes. ¡Buen trabajo!</p>
        )}
      </div>
    </>
  );
  const syncList = log.length ? (
    <ul className="grid gap-2">
      {log.slice(0, 8).map((entry, index) => (
        <li key={`${entry.at}-${index}`} className="text-[13px]">
          <Chip tone={entry.ok ? "success" : "danger"}>{entry.ok ? "OK" : "Rechazado"}</Chip> <span>{entry.label}</span>
          <small className="app-muted block text-xs">{entry.message} · {dateTime(entry.at)}</small>
        </li>
      ))}
    </ul>
  ) : (
    <p className="app-muted text-[12.5px]">Aún no hay sincronizaciones.</p>
  );
  const howItWorks = (
    <ol className="list-decimal space-y-1 pl-5 text-[12.5px]">
      <li>Si el teléfono pierde la señal, la app pasa sola a «Sin conexión». También puedes activarlo con «Trabajar sin conexión».</li>
      <li>Inicia una visita, marca ítems del checklist o adjunta fotos: se guardan en el teléfono.</li>
      <li>Vuelve a conectar y pulsa Sincronizar: cada cambio se envía en orden.</li>
      <li>Si algo cambió mientras tanto (por ejemplo, la orden fue cancelada), ese cambio se rechaza y se informa, sin perder los demás.</li>
    </ol>
  );
  const modals = (
    <>
      {blocking && (
        <ReasonModal
          title="Marcar como bloqueada"
          text="Indica qué impide continuar (por ejemplo, el cliente no habilitó el acceso)."
          label="Motivo del bloqueo"
          confirmLabel="Bloquear"
          busy={busy}
          onClose={() => setBlocking(null)}
          onConfirm={async (reason) => {
            if (await perform(blocking, "block", { reason })) setBlocking(null);
          }}
        />
      )}
      {logging && (
        <TimeEntryFormModal
          options={timeOptions}
          workOrderId={logging.id}
          toast={toast}
          onClose={() => setLogging(null)}
          onSaved={() => setLogging(null)}
        />
      )}
      {toasts}
    </>
  );

  if (fullScreen) {
    return (
      <FieldAppFrame name={route?.technician.name ?? undefined} now={now} offline={offline} busy={busy} pending={route ? orders.length : null} queued={queue.length} onToggleNetwork={toggleNetwork}>
        {appBody}
        {log.length > 0 && (
          <section className="px-3 pb-3" aria-label="Últimas sincronizaciones">
            <h2 className="app-muted px-1 pb-1.5 text-[12px] font-semibold">Últimas sincronizaciones</h2>
            <div className="app-surface rounded-lg p-3 shadow-[0_1px_3px_rgba(8,25,55,.08)]">{syncList}</div>
          </section>
        )}
        <details className="app-muted mx-3 mb-5 rounded-lg px-1 text-[12.5px]">
          <summary className="cursor-pointer py-2 font-medium">Cómo funciona el modo sin conexión</summary>
          {howItWorks}
        </details>
        {modals}
      </FieldAppFrame>
    );
  }

  return (
    <Screen>
      <PageHead title="App del técnico" />

      {technicians.length > 0 && (
        <Filters>
          <div className="flex-[1_1_200px] sm:w-[280px] sm:flex-none">
            <PickSelect
              className="app-surface app-text flex h-10 w-full cursor-pointer items-center justify-between gap-2 rounded-md border border-[color:var(--app-border)] px-2.5 text-left text-[13px] outline-none focus:border-[color:var(--p-accent)]"
              ariaLabel="Técnico" searchable value={technicianId || route?.technician.id || ""} onChange={setTechnicianId} disabled={offline}
              options={technicians.map((item): [string, string] => [item.id, `Ver como ${item.name}`])}
            />
          </div>
          <span className="app-muted flex-[1_1_240px] text-[12.5px]">
            Ves la app de cualquier técnico a tu alcance. Las acciones que hagas se registran con tu usuario.
          </span>
        </Filters>
      )}

      <div className="grid grid-cols-1 items-start gap-5 min-[900px]:grid-cols-[minmax(300px,400px)_1fr]">
        <div className="-mx-4 overflow-hidden bg-[var(--app-bg,var(--app-surface-muted))] min-[900px]:mx-0 min-[900px]:max-w-[400px] min-[900px]:rounded-[34px] min-[900px]:border-[10px] min-[900px]:border-[color:var(--app-border)] min-[900px]:shadow-[0_18px_40px_rgba(8,25,55,.18)]">
          <div className="app-surface flex items-center justify-between px-[18px] pb-1 pt-2 text-xs font-semibold">
            <span className="tabular-nums">{now}</span>
            <span className={`inline-flex items-center gap-1 rounded-full px-2 py-px text-[11px] ${offline ? "bg-[var(--p-danger-soft)] text-[color:var(--p-danger-text)]" : "bg-[var(--p-success-soft)] text-[color:var(--p-success-text)]"}`}>
              {offline ? <WifiOff size={11} aria-hidden="true" /> : <Wifi size={11} aria-hidden="true" />}
              {offline ? "Sin conexión" : "En línea"}
            </span>
          </div>

          <div className="flex items-center justify-between gap-2.5 bg-[var(--p-accent)] px-4 pb-3 pt-2.5 text-[#fff]">
            <div className="min-w-0">
              <strong className="block truncate text-[15px] font-semibold">{route?.technician.name ?? "—"}</strong>
              <small className="text-xs opacity-80">{orders.length} visita(s) pendientes</small>
            </div>
            <button
              type="button" onClick={toggleNetwork} disabled={busy}
              className={`h-9 shrink-0 cursor-pointer whitespace-nowrap rounded-md border px-3 text-[12.5px] font-medium disabled:cursor-wait disabled:opacity-60 ${
                offline ? "border-[#fff] bg-[#fff] text-[color:var(--p-brand-text)]" : "border-[rgba(255,255,255,.35)] bg-[rgba(255,255,255,.14)] text-[#fff]"
              }`}
            >
              {offline ? "Volver a conectar" : "Trabajar sin conexión"}
            </button>
          </div>

          {appBody}
        </div>

        <div className="grid min-w-0 gap-0">
          {viewingOther && (
            <p className="app-muted mb-3 text-[12.5px]">Estás viendo la app de {route?.technician.name}.</p>
          )}
          <Card title="Cómo funciona el modo sin conexión">
            {howItWorks}
          </Card>
          <Card title="Últimas sincronizaciones">
            {syncList}
          </Card>
          <Card title="Ruta sugerida">
            {orders.length ? (
              <>
                <ol className="list-decimal space-y-1 pl-5 text-[12.5px]">
                  {orders.map((order) => (
                    <li key={order.id}>{order.customer ?? order.title} · {order.scheduled_start ? dateTime(order.scheduled_start) : "sin hora"}</li>
                  ))}
                </ol>
                <p className="app-muted mt-2 text-xs">
                  Desde la primera visita programada, siempre la más cercana. La ruta va en línea recta, sin calles ni tráfico: usa «Cómo llegar» para abrir la navegación del teléfono.
                </p>
              </>
            ) : (
              <p className="app-muted text-[12.5px]">—</p>
            )}
          </Card>
        </div>
      </div>

      {modals}
    </Screen>
  );
}

/** Tarjeta de una visita: sus datos, su checklist mientras está en ejecución y sus acciones. */
function VisitCard({
  order, number, pending, offline, busy, toast, onAct, onDropOp, onBlock, onHours, mobileWarehouse, stockItems,
}: {
  order: FieldOrder;
  number: number;
  pending: FieldOp[];
  offline: boolean;
  busy: boolean;
  toast: (text: string, tone?: "success" | "danger" | "warning", detail?: string) => void;
  onAct: (kind: FieldOpKind, extra?: Partial<FieldOp>) => Promise<boolean> | void;
  onDropOp: (opId: string) => Promise<void>;
  onBlock: () => void;
  onHours: () => void;
  mobileWarehouse: { id: string; code: string; name: string; kind?: string } | null;
  stockItems: FieldStockItem[];
}) {
  const [preview, setPreview] = useState<{ itemId: string; itemLabel: string; index: number } | null>(null);
  const [consuming, setConsuming] = useState(false);
  const status = effectiveStatus(order.status, pending);
  const [label, tone] = stateOf(WORK_ORDER_STATES, status);

  const serverMaterials = order.materials ?? [];
  const pendingMaterials = pending.filter((op) => op.kind === "material");
  const totalMaterials = serverMaterials.length + pendingMaterials.length;

  // El checklist tal como quedará al sincronizar: lo marcado y las fotos tomadas sin conexión.
  const items = order.checklist_items.map((item) => {
    const mine = pending.filter((op) => op.itemId === item.id);
    const removedDocs = new Set(mine.filter((op) => op.kind === "evidence_remove" && op.documentId).map((op) => op.documentId as string));
    const rawServer = item.evidences?.length
      ? item.evidences
      : item.evidence
        ? [item.evidence]
        : [];
    const serverEntries: EvidencePhotoItem[] = rawServer
      .filter((ev) => !ev.document_id || !removedDocs.has(ev.document_id))
      .map((ev) => {
        const replacement = [...mine].reverse().find((op) => op.kind === "evidence" && op.documentId && op.documentId === ev.document_id && op.fileName);
        if (replacement) {
          return {
            document_id: ev.document_id,
            file_name: replacement.fileName as string,
            size_bytes: replacement.file?.size,
            version: (ev.version ?? 1) + 1,
            opId: replacement.id,
            blob: replacement.file,
            pendingSync: true,
          };
        }
        return {
          document_id: ev.document_id,
          file_name: ev.file_name,
          size_bytes: ev.size_bytes,
          version: ev.version,
        };
      });
    const pendingEntries: EvidencePhotoItem[] = mine
      .filter((op) => op.kind === "evidence" && !op.documentId && op.fileName)
      .map((op) => ({
        file_name: op.fileName as string,
        size_bytes: op.file?.size,
        opId: op.id,
        blob: op.file,
        pendingSync: true,
      }));
    const photoEntries: EvidencePhotoItem[] = [...serverEntries, ...pendingEntries];
    const lastCheck = [...mine].reverse().find((op) => op.kind === "check" || op.kind === "evidence" || op.kind === "evidence_remove");
    const isDone = lastCheck
      ? lastCheck.kind === "evidence"
        ? true
        : lastCheck.kind === "evidence_remove"
          ? (photoEntries.length > 0 ? item.done : !item.evidence_required && item.done)
          : Boolean(lastCheck.done)
      : item.done;
    return {
      ...item,
      done: isDone,
      photo: photoEntries[photoEntries.length - 1]?.file_name ?? null,
      photoEntries,
      waiting: mine.length > 0,
    };
  });
  const requiredLeft = items.filter((item) => item.required && !item.done).length;
  const doneCount = items.filter((item) => item.done).length;
  const approved = order.checklist_status === "APPROVED";
  const way = directions(order);
  // El botón general del prototipo: adjunta al ítem que pide foto obligatoria, luego al que la menciona (o al primero).
  const evidenceItem = items.find((item) => item.evidence_required && !item.photo)
    ?? items.find((item) => /fotogr|foto|evid/i.test(item.label)) ?? items[0];

  const uploadFiles = async (itemId: string, files: File[]) => {
    for (const file of files) {
      await onAct("evidence", { itemId, file, fileName: file.name });
    }
  };

  // Los campos de archivo van ocultos (sr-only) dentro de su etiqueta, que debe ser `relative`:
  // si no, quedan colocados respecto de la página y le añaden un desplazamiento vacío al final.
  const pickPhoto = (itemId: string) => async (event: React.ChangeEvent<HTMLInputElement>) => {
    const files = Array.from(event.target.files ?? []);
    event.target.value = "";
    await uploadFiles(itemId, files);
  };

  const previewTarget = preview ? items.find((item) => item.id === preview.itemId) : null;

  return (
    <article className={`app-surface rounded-lg border-l-4 p-3 shadow-[0_1px_3px_rgba(8,25,55,.08)] ${status === "IN_PROGRESS" ? "border-l-[color:var(--p-warning-text)] outline outline-2 outline-[color:var(--p-accent)]" : "border-l-[color:var(--p-accent)]"}`}>
      <div className="grid grid-cols-[auto_1fr_auto] items-start gap-2.5">
        <span className="grid h-[26px] w-[26px] place-items-center rounded-full bg-[var(--p-accent)] text-xs font-bold text-[#fff]">{number}</span>
        <div className="min-w-0">
          <strong className="block text-sm font-semibold leading-snug [overflow-wrap:anywhere]">{order.title}</strong>
          <small className="app-muted block text-xs [overflow-wrap:anywhere]">{[order.customer, order.location].filter(Boolean).join(" · ") || "—"}</small>
          <small className="app-muted block text-xs">{order.scheduled_start ? dateTime(order.scheduled_start) : "Sin hora"} · <span className="whitespace-nowrap">{order.code}</span></small>
        </div>
        <Badge tone={tone}>{label}</Badge>
      </div>

      {status === "BLOCKED" && order.blocked_reason && <p className="mt-2 text-xs text-[color:var(--p-warning-text)]">{order.blocked_reason}</p>}
      {pending.length > 0 && (
        <p className="mt-2 flex items-center gap-1.5 text-xs text-[color:var(--p-warning-text)]">
          <Clock size={14} aria-hidden="true" />
          {pending.length} cambio(s) sin sincronizar
        </p>
      )}
      {items.length > 0 && (
        <p className="app-muted mt-2 text-xs">Checklist {doneCount} de {items.length}{approved ? " · aprobado" : ""}</p>
      )}

      {totalMaterials > 0 && (
        <div className="mt-2.5 rounded-lg border border-[color:var(--app-border)] bg-[var(--app-surface-muted)] p-2.5 text-xs">
          <div className="flex items-center justify-between gap-2 mb-1.5 font-semibold text-[color:var(--app-foreground)]">
            <span className="flex items-center gap-1.5 text-[color:var(--p-brand-text)]">
              <Package size={14} className="text-[color:var(--p-brand-text)]" />
              Materiales / Repuestos utilizados ({totalMaterials})
            </span>
          </div>
          <ul className="grid divide-y divide-[color:var(--app-border)]">
            {serverMaterials.map((m) => (
              <li key={m.id} className="flex items-start justify-between gap-3 py-1.5 text-[12.5px] leading-snug text-[color:var(--app-foreground)]">
                <span className="min-w-0 [overflow-wrap:anywhere]">
                  <span className="block font-medium">{m.name}</span>
                  <span className="app-muted block text-[11.5px]">{m.code}{m.reason ? ` · ${m.reason}` : ""}</span>
                </span>
                <span className="shrink-0 whitespace-nowrap font-semibold tabular-nums">{m.quantity} {m.unit}</span>
              </li>
            ))}
            {pendingMaterials.map((op) => (
              <li key={op.id} className="flex items-center justify-between gap-3 rounded bg-[var(--p-warning-soft)] px-2 py-1.5 text-[12.5px] text-[color:var(--p-warning-text)]">
                <span className="flex items-center gap-1.5 font-medium">
                  <Clock size={12} className="shrink-0" />
                  {op.quantity} · {op.label.replace(/^Material:\s*/, "").split(" · ")[0]}
                </span>
                <div className="flex items-center gap-2">
                  <span className="rounded bg-[var(--app-surface)] px-1 py-0.5 text-[12px] font-bold text-[color:var(--p-warning-text)]">
                    en teléfono
                  </span>
                  <button
                    type="button"
                    onClick={async () => {
                      await onDropOp(op.id);
                      toast("Material descartado de la cola");
                    }}
                    title="Descartar de la cola sin conexión"
                    className="cursor-pointer text-[color:var(--p-danger-text)] hover:opacity-80"
                  >
                    <Trash2 size={13} />
                  </button>
                </div>
              </li>
            ))}
          </ul>
        </div>
      )}

      {status === "IN_PROGRESS" && items.length > 0 && (
        <>
          <ul className="mt-1.5 grid gap-1.5">
            {items.map((item) => (
              <li
                key={item.id}
                className={`grid gap-1.5 rounded-lg bg-[var(--app-surface-muted)] px-2.5 py-2 ${item.waiting ? "outline outline-1 outline-[color:var(--p-notice-line)]" : ""}`}
              >
                <div className="flex items-start gap-2">
                  <label className="flex min-h-8 flex-1 cursor-pointer items-start gap-2 pt-0.5 text-[13px]">
                    <input
                      type="checkbox" checked={item.done}
                      // Con foto obligatoria, se marca al tomarla (botón de la cámara).
                      disabled={busy || approved || (item.evidence_required && !item.photo && !item.done)}
                      onChange={(event) => onAct("check", { itemId: item.id, done: event.target.checked })}
                      className="mt-0.5 h-[18px] w-[18px] shrink-0 cursor-pointer accent-[var(--p-accent)] disabled:cursor-not-allowed"
                    />
                    <span className="min-w-0 [overflow-wrap:anywhere]">
                      {item.label}{item.required && <em className="not-italic text-[color:var(--p-danger-text)]" title="Obligatorio">{"\u00a0"}*</em>}
                      {item.photoEntries.length === 0 && item.evidence_required && (
                        <small className="block text-xs text-[color:var(--p-warning-text)]">Foto obligatoria: tómala con la cámara para marcarlo</small>
                      )}
                    </span>
                  </label>
                  <label
                    title="Tomar o subir foto(s) de evidencia"
                    className={`relative grid h-9 w-9 shrink-0 cursor-pointer place-items-center rounded-lg border border-[color:var(--app-border)] bg-[var(--app-surface)] text-[color:var(--p-brand-text)] hover:bg-[var(--p-brand-soft)] ${busy || approved ? "pointer-events-none opacity-50" : ""}`}
                  >
                    <Camera size={17} aria-hidden="true" />
                    <span className="sr-only">Tomar foto de evidencia de {item.label}</span>
                    <input type="file" accept="image/*" multiple capture="environment" className="sr-only" disabled={busy || approved} onChange={pickPhoto(item.id)} />
                  </label>
                </div>
                {item.photoEntries.length > 0 && (
                  <div className="flex flex-wrap items-center gap-1.5 pl-6">
                    {item.photoEntries.map((entry, idx) => (
                      <button
                        key={`${entry.document_id ?? idx}-${entry.file_name}-${idx}`}
                        type="button"
                        onClick={() => setPreview({ itemId: item.id, itemLabel: item.label, index: idx })}
                        title="Previsualizar foto de evidencia"
                        className="inline-flex max-w-full cursor-pointer items-center gap-1.5 rounded-md border border-[color:var(--app-border)] bg-[var(--app-surface)] px-2 py-1 text-xs font-medium text-[color:var(--p-brand-text)] transition-colors hover:border-[color:var(--p-accent)] hover:bg-[var(--p-brand-soft)]"
                      >
                        <ImageIcon size={13} className="shrink-0 text-[color:var(--p-brand-text)]" />
                        <span className="max-w-[180px] truncate">
                          {item.photoEntries.length > 1 ? `Foto ${idx + 1}: ${entry.file_name}` : entry.file_name}
                        </span>
                        {entry.pendingSync && (
                          <span className="rounded bg-[var(--p-warning-soft)] px-1 py-px text-[10px] text-[color:var(--p-warning-text)]">
                            en teléfono
                          </span>
                        )}
                      </button>
                    ))}
                  </div>
                )}
              </li>
            ))}
          </ul>
          {evidenceItem && (
            <label className={`relative mt-2 flex cursor-pointer items-center gap-2 rounded-lg border border-dashed border-[color:var(--p-accent)] p-2 text-[13px] text-[color:var(--p-brand-text)] ${busy || approved ? "pointer-events-none opacity-50" : ""}`}>
              <Upload size={16} aria-hidden="true" />
              <span>Adjuntar foto(s) de evidencia</span>
              <input type="file" accept="image/*" multiple className="sr-only" disabled={busy || approved} onChange={pickPhoto(evidenceItem.id)} />
            </label>
          )}
        </>
      )}

      <div className="mt-2.5 flex flex-wrap items-center gap-1.5">
        {status === "ASSIGNED" && <Btn onClick={() => onAct("start")} permission="work_orders.manage" disabled={busy}>Iniciar visita</Btn>}
        {status === "IN_PROGRESS" && (
          <>
            <Btn
              onClick={() => onAct("complete")} permission="work_orders.manage" disabled={busy || requiredLeft > 0}
              title={requiredLeft ? "Completa los ítems obligatorios" : undefined}
            >
              Completar
            </Btn>
            <Btn variant="ghost" onClick={onBlock} permission="work_orders.manage" disabled={busy}>Bloqueada</Btn>
          </>
        )}
        {status === "BLOCKED" && <Btn variant="secondary" onClick={() => onAct("unblock")} permission="work_orders.manage" disabled={busy}>Reanudar</Btn>}
        {status === "IN_PROGRESS" && (
          <Btn
            variant="ghost"
            onClick={() => setConsuming(true)}
            permission="work_orders.manage"
            disabled={busy}
            title="Consumir repuesto o material del almacén móvil"
          >
            <Package size={15} />
            <span>Repuesto</span>
          </Btn>
        )}
        <Btn variant="ghost" onClick={onHours} permission="time_entries.create" disabled={busy || offline} title={offline ? "Registrar horas necesita conexión" : undefined}>
          <Clock size={15} />
          <span>Horas</span>
        </Btn>
        {way && (
          <a href={way} target="_blank" rel="noopener noreferrer" className="inline-flex h-10 items-center gap-1.5 rounded-md px-2.5 text-[13px] font-medium text-[color:var(--p-brand-text)] hover:bg-[var(--p-brand-soft)]">
            <Navigation size={15} aria-hidden="true" />
            Cómo llegar
          </a>
        )}
        <Link href={`/work-orders/${order.id}`} className="inline-flex h-10 items-center gap-1.5 rounded-md px-2.5 text-[13px] font-medium text-[color:var(--p-brand-text)] hover:bg-[var(--p-brand-soft)]">
          <MapPin size={15} aria-hidden="true" />
          Detalle
        </Link>
      </div>
      {status === "IN_PROGRESS" && requiredLeft > 0 && (
        <p className="app-muted mt-1.5 text-xs">Faltan {requiredLeft} ítem(s) obligatorio(s) para completar.</p>
      )}
      {preview && previewTarget && previewTarget.photoEntries.length > 0 && (
        <EvidencePreviewModal
          workOrderId={order.id}
          orderCode={order.code}
          itemId={previewTarget.id}
          itemLabel={previewTarget.label}
          photos={previewTarget.photoEntries}
          initialIndex={preview.index}
          canUpload={!approved}
          busy={busy}
          onUpload={(files) => { void uploadFiles(previewTarget.id, files); }}
          onReplace={async (photo, file) => {
            if (photo.opId) {
              await onDropOp(photo.opId);
            }
            await onAct("evidence", {
              itemId: previewTarget.id,
              documentId: photo.document_id,
              file,
              fileName: file.name,
            });
          }}
          onRemove={async (photo) => {
            if (photo.opId && !photo.document_id) {
              await onDropOp(photo.opId);
              toast("Foto descartada del teléfono");
              return;
            }
            if (photo.opId) {
              await onDropOp(photo.opId);
            }
            await onAct("evidence_remove", {
              itemId: previewTarget.id,
              documentId: photo.document_id,
              fileName: photo.file_name,
            });
          }}
          onClose={() => setPreview(null)}
          toast={toast}
        />
      )}
      {consuming && (
        <FieldMaterialModal
          order={order}
          mobileWarehouse={mobileWarehouse}
          stockItems={stockItems}
          offline={offline}
          busy={busy}
          toast={toast}
          onClose={() => setConsuming(false)}
          onSave={async (item, quantity, reason) => {
            const ok = await onAct("material", {
              itemId: item.id,
              warehouseId: mobileWarehouse?.id,
              quantity,
              reason,
              label: `Material: ${quantity} ${item.unit} ${item.code} · ${order.code}`,
            });
            if (ok) setConsuming(false);
          }}
        />
      )}
    </article>
  );
}

/** Modal para registrar el consumo de un material o repuesto en la orden de trabajo (HU-INV-FIELD). */
function FieldMaterialModal({
  order, mobileWarehouse, stockItems, offline, busy, toast, onClose, onSave,
}: {
  order: FieldOrder;
  mobileWarehouse: { id: string; code: string; name: string; kind?: string } | null;
  stockItems: FieldStockItem[];
  offline: boolean;
  busy: boolean;
  toast: (text: string, tone?: "success" | "danger" | "warning", detail?: string) => void;
  onClose: () => void;
  onSave: (item: FieldStockItem, quantity: number, reason?: string) => Promise<void>;
}) {
  const [search, setSearch] = useState("");
  const [selectedId, setSelectedId] = useState("");
  const [quantity, setQuantity] = useState("1");
  const [reason, setReason] = useState("");
  const [barcodeQuery, setBarcodeQuery] = useState("");

  const selectedItem = stockItems.find((i) => i.id === selectedId) ?? null;

  const filteredItems = (function () {
    const q = search.trim().toLowerCase();
    if (!q) return stockItems.slice(0, 50);
    return stockItems.filter((i) => i.code.toLowerCase().includes(q) || i.name.toLowerCase().includes(q) || (i.barcode && i.barcode.toLowerCase().includes(q))).slice(0, 50);
  })();

  const handleBarcode = (code: string) => {
    const trimmed = code.trim();
    if (!trimmed) return;
    const match = stockItems.find((i) => i.barcode === trimmed || i.code.toLowerCase() === trimmed.toLowerCase());
    if (match) {
      setSelectedId(match.id);
      toast(`Seleccionado: ${match.code} - ${match.name}`);
    } else {
      toast(`No se encontró artículo con código "${trimmed}"`, "warning");
    }
    setBarcodeQuery("");
  };

  const submit = async () => {
    if (!selectedItem) {
      toast("Elige un artículo", "warning");
      return;
    }
    const qtyNum = Number(quantity);
    if (!qtyNum || qtyNum <= 0) {
      toast("Indica una cantidad válida mayor que cero", "warning");
      return;
    }
    await onSave(selectedItem, qtyNum, reason.trim() || undefined);
  };

  return (
    <Modal
      title={`Consumir repuesto / material · ${order.code}`}
      onClose={onClose}
      footer={
        <>
          <Btn variant="ghost" onClick={onClose} disabled={busy}>Cancelar</Btn>
          <Btn onClick={submit} disabled={busy || !selectedItem} permission="work_orders.manage">
            {busy ? "Guardando…" : offline ? "Guardar en teléfono" : "Registrar consumo"}
          </Btn>
        </>
      }
    >
      <div className="grid gap-4">
        {mobileWarehouse ? (
          <div className="flex items-center justify-between rounded-lg bg-[var(--app-surface-muted)] px-3 py-2 text-xs">
            <span className="app-muted">Almacén de origen:</span>
            <span className="font-semibold text-[color:var(--app-foreground)]">{mobileWarehouse.code} · {mobileWarehouse.name}</span>
          </div>
        ) : (
          <div className="rounded-lg bg-[var(--p-warning-soft)] p-2.5 text-xs text-[color:var(--p-warning-text)]">
            Aviso: No tienes un almacén móvil asignado como custodio. Se usará el almacén accesible predeterminado.
          </div>
        )}

        {/* Lector / Entrada de código de barras */}
        <div className="relative">
          <ScanBarcode size={16} className="app-muted pointer-events-none absolute left-2.5 top-1/2 -translate-y-1/2" />
          <input
            className={`${INPUT} pl-8 text-xs`}
            value={barcodeQuery}
            onChange={(e) => setBarcodeQuery(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === "Enter") {
                e.preventDefault();
                handleBarcode(barcodeQuery);
              }
            }}
            placeholder="Escanear o escribir código de barras y presionar Enter…"
            aria-label="Código de barras"
          />
        </div>

        {/* Selector de artículo */}
        <div className="grid gap-1.5">
          <label className="text-xs font-semibold text-[color:var(--app-foreground)]">
            Artículo / Repuesto <span className="text-[color:var(--p-danger-text)]">*</span>
          </label>
          <input
            type="text"
            className={`${INPUT} text-xs`}
            placeholder="Buscar por nombre o código…"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
          />
          <div className="max-h-40 overflow-y-auto rounded-lg border border-[color:var(--app-border)] bg-[var(--app-surface)] divide-y divide-[color:var(--app-border)]">
            {filteredItems.length === 0 ? (
              <p className="app-muted p-3 text-center text-xs">No se encontraron artículos disponibles.</p>
            ) : (
              filteredItems.map((item) => (
                <button
                  key={item.id}
                  type="button"
                  onClick={() => setSelectedId(item.id)}
                  className={`w-full text-left px-3 py-2 text-xs transition-colors flex items-center justify-between ${selectedId === item.id ? "bg-[var(--p-brand-soft)] text-[color:var(--p-brand-text)] font-semibold" : "hover:bg-[var(--app-surface-muted)] text-[color:var(--app-foreground)]"}`}
                >
                  <div className="min-w-0 pr-2">
                    <span className="font-semibold block truncate">{item.code} · {item.name}</span>
                    <span className="app-muted text-[11px] block">{item.barcode ? `CB: ${item.barcode} · ` : ""}Unidad: {item.unit}</span>
                  </div>
                  <span className="shrink-0 text-right tabular-nums text-[11px] font-medium">
                    {item.available} {item.unit} disp.
                  </span>
                </button>
              ))
            )}
          </div>
        </div>

        {selectedItem && (
          <div className="grid grid-cols-2 gap-3">
            <div>
              <label className="text-xs font-semibold text-[color:var(--app-foreground)] block mb-1">
                Cantidad ({selectedItem.unit}) <span className="text-[color:var(--p-danger-text)]">*</span>
              </label>
              <input
                type="number"
                min="0.001"
                step="any"
                className={INPUT}
                value={quantity}
                onChange={(e) => setQuantity(e.target.value)}
              />
              <small className="app-muted text-[11px] block mt-0.5">
                Disponible: {selectedItem.available} {selectedItem.unit}
              </small>
            </div>
            <div>
              <label className="text-xs font-semibold text-[color:var(--app-foreground)] block mb-1">
                Motivo / Nota (opcional)
              </label>
              <input
                type="text"
                className={INPUT}
                placeholder="Ej. Cambio preventivo"
                value={reason}
                onChange={(e) => setReason(e.target.value)}
              />
            </div>
          </div>
        )}

        {offline && (
          <p className="rounded bg-[var(--p-warning-soft)] p-2 text-center text-xs text-[color:var(--p-warning-text)]">
            Estás trabajando sin conexión. El consumo se guardará en tu teléfono y descontará el stock al sincronizar.
          </p>
        )}
      </div>
    </Modal>
  );
}
