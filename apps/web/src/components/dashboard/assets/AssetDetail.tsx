"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { useParams } from "next/navigation";
import { ArrowLeft, Ban, CirclePlay, Paperclip, Pencil, Truck, Wrench } from "lucide-react";
import { ApiError, apiFetch } from "@/lib/api";
import { money, shortDate, stateOf } from "@/lib/commercial";
import { dateTime } from "@/lib/crm";
import { useAccess } from "@/lib/access-context";
import { ASSET_STATES, assetHistoryLabel, lifeText, periodLabel, periodShort } from "@/lib/assets";
import { exportCsv, exportXlsx, recordExport, type ExportColumn } from "@/lib/export-table";
import { Badge, Btn, Card, Chip, DataTable, ExportButtons, Kv, LoadError, Notice, PageHead, Screen, StateTrack, Timeline, useToasts, type Column } from "@/components/ui/proto";
import { SortableBoard } from "@/components/ui/sortable-cards";
import { DocumentDetailModal, DocumentStatusBadge, DocumentUploadModal, useRecordDocuments } from "@/components/dashboard/documents/DocumentModals";
import { AssetFormModal, DisposeModal, MaintenanceModal, MoveModal, RepairModal, type Toast } from "@/components/dashboard/assets/AssetModals";
import type { AssetDetail as Detail, CustodyMove, Maintenance, ScheduleRow } from "@/types/assets";

const LINK = "text-[color:var(--p-brand-text)] hover:underline";

const SCHEDULE_EXPORT: ExportColumn<ScheduleRow>[] = [
  { label: "Mes", value: (r) => periodLabel(r.period), width: 16, kind: "center" },
  { label: "Depreciación", value: (r) => r.amount, width: 14, kind: "money", currency: () => "PEN" },
  { label: "Acumulada", value: (r) => r.accumulated, width: 14, kind: "money", currency: () => "PEN" },
  { label: "Valor en libros", value: (r) => r.book_value, width: 14, kind: "money", currency: () => "PEN" },
  { label: "Estado", value: (r) => (r.projected ? "Proyectada" : "Registrada"), width: 12, kind: "status", tone: (r) => (r.projected ? "neutral" : "success") },
];

const MAINTENANCE_EXPORT: ExportColumn<Maintenance>[] = [
  { label: "Fecha", value: (m) => shortDate(m.performed_on), width: 14, kind: "center" },
  { label: "Tipo", value: (m) => m.kind_label, width: 12, kind: "center" },
  { label: "Qué se hizo", value: (m) => m.description, width: 40 },
  { label: "Proveedor", value: (m) => m.supplier?.name ?? "", width: 26 },
  { label: "Costo", value: (m) => m.cost, width: 12, kind: "money", currency: () => "PEN" },
  { label: "Próximo", value: (m) => (m.next_due_on ? shortDate(m.next_due_on) : ""), width: 14, kind: "center" },
  { label: "Registró", value: (m) => m.by ?? "", width: 20 },
];

const CUSTODY_EXPORT: ExportColumn<CustodyMove>[] = [
  { label: "Fecha", value: (m) => shortDate(m.moved_on), width: 14, kind: "center" },
  { label: "De", value: (m) => [m.from_user, m.from_location, m.from_branch].filter(Boolean).join(" · "), width: 34 },
  { label: "A", value: (m) => [m.to_user, m.to_location, m.to_branch].filter(Boolean).join(" · "), width: 34 },
  { label: "Motivo", value: (m) => m.reason ?? "", width: 30 },
  { label: "Registró", value: (m) => m.by ?? "", width: 20 },
];

/** Pie de una tabla de la ficha: exporta sus filas (no se paginan). */
function TableFoot<T>({ file, title, columns, rows, context, toast }: { file: string; title: string; columns: ExportColumn<T>[]; rows: T[]; context: string; toast: Toast }) {
  const [busy, setBusy] = useState(false);
  if (!rows.length) return null;

  async function run(format: "xlsx" | "csv") {
    setBusy(true);
    try {
      await recordExport("assets", format, rows.length, false, context);
      if (format === "xlsx") await exportXlsx(file, title, columns, rows);
      else exportCsv(file, columns, rows);
      toast(`${rows.length} ${rows.length === 1 ? "fila exportada" : "filas exportadas"}`);
    } catch {
      toast("No se pudo exportar la tabla.", "danger");
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="flex flex-wrap items-center gap-2 border-t border-[color:var(--app-border)] px-3.5 py-2.5">
      <ExportButtons permission="assets.export" total={rows.length} busy={busy} onExport={run} />
      <span className="app-muted text-xs">{rows.length} {rows.length === 1 ? "registro" : "registros"}</span>
    </div>
  );
}

const place = (user: string | null, location: string | null, branch: string | null) => [user, location, branch].filter(Boolean).join(" · ") || "—";

/** Ficha del activo: datos, cuadro de depreciación, custodia, mantenimientos, documentos, asientos e historial. */
export default function AssetDetail() {
  const { id } = useParams<{ id: string }>();
  const { toast, toasts } = useToasts();
  const { can } = useAccess();
  const [asset, setAsset] = useState<Detail | null>(null);
  const [error, setError] = useState("");
  const [reload, setReload] = useState(0);
  const [modal, setModal] = useState<"edit" | "move" | "repair" | "dispose" | "maintenance" | "attach" | null>(null);
  const [editingMaintenance, setEditingMaintenance] = useState<Maintenance | null>(null);
  const [openDocument, setOpenDocument] = useState<string | null>(null);
  const [allMonths, setAllMonths] = useState(false);
  const documents = useRecordDocuments("Asset", id, asset?.lock_version);

  useEffect(() => {
    let cancelled = false;
    apiFetch<Detail>(`/v1/assets/${id}`)
      .then((next) => {
        if (cancelled) return;
        setAsset(next);
        setError("");
      })
      .catch((err) => {
        if (!cancelled) setError(err instanceof ApiError && err.status === 404 ? "El activo fijo no existe." : "No se pudo cargar el activo fijo.");
      });
    return () => { cancelled = true; };
  }, [id, reload]);

  const refresh = () => setReload((n) => n + 1);
  const back = (
    <Link href="/assets" className="app-muted mb-3 inline-flex items-center gap-1.5 text-[13px] hover:text-[var(--app-text)]">
      <ArrowLeft size={15} />
      Activos fijos
    </Link>
  );

  if (error || !asset) {
    return (
      <Screen>
        {back}
        <Card>{error ? <LoadError text={error} onRetry={refresh} /> : <div className="h-48 animate-pulse rounded bg-[var(--app-surface-muted)]" aria-busy="true" />}</Card>
        {toasts}
      </Screen>
    );
  }

  const [statusLabel, statusTone] = stateOf(ASSET_STATES, asset.status);
  const disposed = asset.status === "DISPOSED";
  const registered = asset.schedule.filter((row) => !row.projected);
  const projected = asset.schedule.filter((row) => row.projected);
  // Lo registrado y los próximos 12 meses; el resto, a pedido.
  const shownSchedule = allMonths ? asset.schedule : [...registered, ...projected.slice(0, 12)];
  const visited = asset.history.flatMap((entry) => (entry.metadata && typeof entry.metadata.to === "string" ? [entry.metadata.to] : [])).concat("ACTIVE");

  const scheduleCols: Column<ScheduleRow>[] = [
    { label: "Mes", render: (r) => <span className="whitespace-nowrap">{periodShort(r.period)}</span> },
    { label: "Depreciación", num: true, render: (r) => money(r.amount) },
    { label: "Acumulada", num: true, render: (r) => money(r.accumulated) },
    { label: "Valor en libros", num: true, render: (r) => <span className="tabular-nums">{money(r.book_value)}</span> },
    { label: "", render: (r) => (r.projected ? <Chip>Proyectada</Chip> : <Chip tone="success">Registrada</Chip>) },
  ];

  const maintenanceCols: Column<Maintenance>[] = [
    {
      label: "Fecha",
      render: (m) => (
        <div className="whitespace-nowrap">
          {shortDate(m.performed_on)}
          <small className="app-muted block text-xs">{m.kind_label}</small>
        </div>
      ),
    },
    {
      label: "Qué se hizo",
      render: (m) => (
        <div className="min-w-[160px] max-w-[300px]">
          {m.description}
          <small className="app-muted block text-xs">{m.supplier?.name ?? "Hecho por la empresa"}</small>
        </div>
      ),
    },
    { label: "Costo", num: true, render: (m) => (m.cost ? money(m.cost) : <span className="app-muted">—</span>) },
    { label: "Próximo", render: (m) => (m.next_due_on ? <span className="whitespace-nowrap">{shortDate(m.next_due_on)}</span> : <span className="app-muted">—</span>) },
  ];

  const custodyCols: Column<CustodyMove>[] = [
    { label: "Fecha", render: (m) => <span className="whitespace-nowrap">{shortDate(m.moved_on)}</span> },
    {
      label: "Traslado",
      render: (m) => (
        <div className="min-w-[180px] max-w-[340px]">
          {m.from_user || m.from_location || m.from_branch ? <span className="app-muted">{place(m.from_user, m.from_location, m.from_branch)} → </span> : null}
          <span>{place(m.to_user, m.to_location, m.to_branch)}</span>
          {m.reason && <small className="app-muted block text-xs">{m.reason}</small>}
        </div>
      ),
    },
    { label: "Registró", render: (m) => m.by ?? <span className="app-muted">—</span> },
  ];

  return (
    <Screen>
      {back}
      <PageHead
        showTitle
        title={`${asset.code} · ${asset.name}`}
        sub={
          <span className="inline-flex flex-wrap items-center gap-1.5">
            <Badge tone={statusTone}>{statusLabel}</Badge>
            {asset.maintenance_due && <Badge tone="warning">Mantenimiento {shortDate(asset.next_maintenance_on!)}</Badge>}
            <span>{asset.category_label} · {asset.custodian?.name ?? "sin custodio"}</span>
          </span>
        }
        actions={
          <>
            <Btn onClick={() => setModal("edit")} permission="assets.manage" disabled={disposed} title={disposed ? "Un activo dado de baja no se edita" : undefined}>
              <Pencil size={16} />
              <span>Editar</span>
            </Btn>
            <Btn variant="secondary" onClick={() => setModal("move")} permission="assets.manage" disabled={disposed} title={disposed ? "Está dado de baja" : undefined}>
              <Truck size={16} />
              <span>Trasladar</span>
            </Btn>
            <Btn variant="secondary" onClick={() => setModal("repair")} permission="assets.manage" disabled={disposed} title={disposed ? "Está dado de baja" : undefined}>
              {asset.status === "IN_REPAIR" ? <CirclePlay size={16} /> : <Wrench size={16} />}
              <span>{asset.status === "IN_REPAIR" ? "Volver a uso" : "Enviar a reparación"}</span>
            </Btn>
            <Btn variant="danger-ghost" onClick={() => setModal("dispose")} permission="assets.approve" disabled={disposed} title={disposed ? "Ya está dado de baja" : undefined}>
              <Ban size={16} />
              <span>Dar de baja</span>
            </Btn>
          </>
        }
      />

      <SortableBoard
        storageKey="erp.cards.asset-detail"
        className="grid grid-cols-1 gap-x-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]"
        zones={[
          { className: "min-w-0 lg:min-h-24", cards: ["value", "schedule", "maintenances", "custody"] },
          { className: "min-w-0 lg:min-h-24", cards: ["data", "documents", "journal", "history"] },
        ]}
        cards={[
          {
            id: "value",
            node: (
              <Card title="Valor y depreciación">
                <div className="grid gap-3">
                  <div>
                    <div className="mb-1 flex flex-wrap items-baseline justify-between gap-2 text-[12.5px]">
                      <span className="app-muted">Depreciado {asset.depreciated_pct.toLocaleString("es-PE", { maximumFractionDigits: 1 })} %</span>
                      <span>{asset.last_depreciated_period ? `Registrado hasta ${periodLabel(asset.last_depreciated_period)}` : disposed ? "Sin depreciación registrada" : `Empieza en ${periodLabel(asset.depreciation_from)}`}</span>
                    </div>
                    <div className="h-2 w-full overflow-hidden rounded-full bg-[var(--app-surface-muted)]">
                      <div className="h-full rounded-full bg-[var(--p-accent,#1B8FC9)]" style={{ width: `${Math.min(100, asset.depreciated_pct)}%` }} />
                    </div>
                  </div>
                  <Kv
                    rows={[
                      ["Costo sin IGV", money(asset.acquisition_cost)],
                      ["Valor residual", money(asset.salvage_value)],
                      ["Depreciación acumulada", `${money(asset.accumulated_depreciation)}${asset.opening_accumulated ? ` (${money(asset.opening_accumulated)} antes de registrarlo)` : ""}`],
                      ["Valor en libros", <strong key="book" className="font-semibold tabular-nums">{money(asset.book_value)}</strong>],
                      ["Método", `${asset.method_label} · ${lifeText(asset.useful_life_months)} · ${asset.annual_rate.toLocaleString("es-PE")} % al año`],
                      !disposed ? ["Próxima depreciación", asset.next_amount > 0 ? `${money(asset.next_amount)} al mes` : "Ya no deprecia (llegó al residual)"] : null,
                      asset.tax_rate_pct !== null ? ["Tope tributario", `${asset.tax_rate_pct} % al año (${asset.category_label})`] : null,
                    ]}
                  />
                  {asset.tax_warning && <Notice tone="warn">{asset.tax_warning}</Notice>}
                  {asset.disposal && (
                    <Notice>
                      Dado de baja el {shortDate(asset.disposal.on)} por {asset.disposal.type_label.toLowerCase()}
                      {asset.disposal.amount > 0 ? ` (venta ${money(asset.disposal.amount)})` : ""}: {asset.disposal.reason}
                    </Notice>
                  )}
                </div>
              </Card>
            ),
          },
          {
            id: "data",
            node: (
              <Card title="Datos">
                <Kv
                  rows={[
                    ["Tipo de bien", asset.category_label],
                    ["Marca y modelo", [asset.brand, asset.model].filter(Boolean).join(" · ") || "—"],
                    ["N.° de serie", asset.serial_number ?? "—"],
                    ["Compra / en uso", `${shortDate(asset.acquisition_date)} · en uso desde ${shortDate(asset.in_service_date)}`],
                    ["Custodio", asset.custodian?.name ?? "Sin custodio"],
                    ["Ubicación", [asset.location, asset.branch?.name].filter(Boolean).join(" · ") || "—"],
                    ["Centro de costo", asset.cost_center?.name ?? "—"],
                    ["Cuenta contable", asset.account_label],
                    asset.supplier ? ["Proveedor", asset.supplier.name] : null,
                    [
                      "Comprobante",
                      asset.supplier_invoice ? (
                        can("payables.view")
                          ? <Link key="invoice" href={`/supplier-invoices?invoice=${asset.supplier_invoice.id}`} className={LINK}>{asset.supplier_invoice.doc_number}</Link>
                          : asset.supplier_invoice.doc_number
                      ) : "Sin comprobante (registrado a mano o importado)",
                    ],
                    asset.next_maintenance_on ? ["Próximo mantenimiento", shortDate(asset.next_maintenance_on)] : null,
                    asset.status_reason ? ["Motivo de la reparación", asset.status_reason] : null,
                    ["Notas", asset.notes ?? "—"],
                  ]}
                />
                <div className="mt-2">
                  <StateTrack
                    states={ASSET_STATES.filter(([key]) => key !== "IN_REPAIR" || asset.status === "IN_REPAIR" || visited.includes("IN_REPAIR"))}
                    current={asset.status}
                    visited={visited}
                  />
                </div>
              </Card>
            ),
          },
          {
            id: "schedule",
            node: (
              <Card
                title="Cuadro de depreciación"
                flush
                actions={projected.length > 12 ? (
                  <Btn size="sm" variant="ghost" onClick={() => setAllMonths((v) => !v)}>{allMonths ? "Ver próximos 12 meses" : `Ver los ${asset.schedule.length} meses`}</Btn>
                ) : undefined}
              >
                <div className="pt-2">
                  <DataTable dense cols={scheduleCols} rows={shownSchedule} rowKey={(r) => r.period} empty={disposed ? "Se dio de baja sin depreciación registrada." : "Sin depreciación por registrar."} />
                </div>
                <TableFoot file={`depreciacion-${asset.code}`} title={`Cuadro de depreciación de ${asset.code}`} columns={SCHEDULE_EXPORT} rows={asset.schedule} context={`asset=${asset.code}&table=schedule`} toast={toast} />
              </Card>
            ),
          },
          {
            id: "maintenances",
            node: (
              <Card
                title="Mantenimientos"
                flush
                actions={
                  <Btn size="sm" variant="secondary" onClick={() => { setEditingMaintenance(null); setModal("maintenance"); }} permission="assets.manage" disabled={disposed}>
                    <Wrench size={13} />
                    <span>Registrar</span>
                  </Btn>
                }
              >
                <div className="pt-2">
                  <DataTable
                    dense cols={maintenanceCols} rows={asset.maintenances} rowKey={(m) => m.id}
                    onRowClick={can("assets.manage") && !disposed ? (m) => { setEditingMaintenance(m); setModal("maintenance"); } : undefined}
                    empty="Sin mantenimientos registrados."
                  />
                </div>
                <TableFoot file={`mantenimientos-${asset.code}`} title={`Mantenimientos de ${asset.code}`} columns={MAINTENANCE_EXPORT} rows={asset.maintenances} context={`asset=${asset.code}&table=maintenances`} toast={toast} />
              </Card>
            ),
          },
          {
            id: "custody",
            node: (
              <Card title="Custodia y traslados" flush>
                <div className="pt-2">
                  <DataTable dense cols={custodyCols} rows={asset.custody} rowKey={(m) => m.id} empty="Sin custodia registrada." />
                </div>
                <TableFoot file={`custodia-${asset.code}`} title={`Custodia de ${asset.code}`} columns={CUSTODY_EXPORT} rows={asset.custody} context={`asset=${asset.code}&table=custody`} toast={toast} />
              </Card>
            ),
          },
          {
            id: "documents",
            node: (
              <Card
                title="Documentos"
                actions={documents.allowed ? (
                  <Btn size="sm" variant="ghost" onClick={() => setModal("attach")} permission="documents.create">
                    <Paperclip size={13} />
                    <span>Adjuntar</span>
                  </Btn>
                ) : undefined}
              >
                {!documents.allowed ? (
                  <p className="app-muted text-[13px]">Tu rol no ve documentos.</p>
                ) : documents.rows === null ? (
                  <div className="h-10 animate-pulse rounded bg-[var(--app-surface-muted)]" />
                ) : documents.rows.length ? (
                  <ul className="grid gap-1.5">
                    {documents.rows.map((document) => (
                      <li key={document.id} className="flex flex-wrap items-center gap-1.5">
                        <button type="button" onClick={() => setOpenDocument(document.id)} className="cursor-pointer text-left text-[color:var(--p-brand-text)] hover:underline">{document.title}</button>
                        <span className="app-muted text-xs">v{document.version}</span>
                        {document.status !== "ACTIVE" && <DocumentStatusBadge status={document.status} />}
                      </li>
                    ))}
                  </ul>
                ) : (
                  <p className="app-muted text-[13px]">Sin documentos: factura, garantía, tarjeta de propiedad, fotos…</p>
                )}
              </Card>
            ),
          },
          {
            id: "journal",
            node: (
              <Card title="Asientos contables">
                {asset.journal_entries.length ? (
                  <ul className="grid">
                    {asset.journal_entries.map((entry) => (
                      <li key={entry.id} className="flex flex-wrap items-baseline gap-x-2 border-b border-[color:var(--app-border)] py-1.5 last:border-b-0">
                        {can("accounting.view")
                          ? <Link href={`/journal?q=${encodeURIComponent(entry.number)}`} className={`${LINK} tabular-nums`}>{entry.number}</Link>
                          : <span className="tabular-nums">{entry.number}</span>}
                        <Chip>{entry.source}</Chip>
                        {entry.status !== "POSTED" && <Chip tone="muted">Extornado</Chip>}
                        <span className="min-w-0 flex-1 text-[12.5px]">{entry.description}</span>
                        <small className="app-muted text-xs">{shortDate(entry.date)}</small>
                      </li>
                    ))}
                  </ul>
                ) : (
                  <p className="app-muted text-[13px]">Aún sin asientos: la depreciación de cada mes deja el suyo.</p>
                )}
              </Card>
            ),
          },
          {
            id: "history",
            node: (
              <Card title="Historial">
                <Timeline
                  items={asset.history.map((entry, index) => ({
                    key: `${entry.at}-${index}`,
                    head: <span className="font-medium">{assetHistoryLabel(entry.action)}</span>,
                    meta: `${entry.user ?? "Sistema"} · ${dateTime(entry.at)}`,
                    note: (entry.metadata?.note ?? entry.metadata?.reason ?? null) as string | null,
                  }))}
                />
              </Card>
            ),
          },
        ]}
      />

      {modal === "edit" && (
        <AssetFormModal
          asset={asset}
          toast={toast}
          onClose={() => { setModal(null); refresh(); }}
          onSaved={() => { setModal(null); toast("Activo actualizado"); refresh(); }}
        />
      )}
      {modal === "move" && (
        <MoveModal asset={asset} toast={toast} onClose={() => { setModal(null); refresh(); }} onDone={() => { setModal(null); toast("Traslado registrado"); refresh(); }} />
      )}
      {modal === "repair" && (
        <RepairModal asset={asset} toast={toast} onClose={() => { setModal(null); refresh(); }} onDone={(_, message) => { setModal(null); toast(message); refresh(); }} />
      )}
      {modal === "dispose" && (
        <DisposeModal asset={asset} toast={toast} onClose={() => { setModal(null); refresh(); }} onDone={() => { setModal(null); toast("Activo dado de baja", "success", "Su asiento quedó en el libro diario."); refresh(); }} />
      )}
      {modal === "maintenance" && (
        <MaintenanceModal
          asset={asset}
          maintenance={editingMaintenance ?? undefined}
          toast={toast}
          onClose={() => { setModal(null); refresh(); }}
          onDone={() => { setModal(null); toast(editingMaintenance ? "Mantenimiento corregido" : "Mantenimiento registrado"); refresh(); }}
        />
      )}
      {modal === "attach" && (
        <DocumentUploadModal
          fixedLink={{ type: "Asset", id: asset.id, label: `Activo ${asset.code} · ${asset.name}`, customer: false }}
          defaultCategory="Otros"
          toast={toast}
          onClose={() => setModal(null)}
          onUploaded={documents.refresh}
        />
      )}
      {openDocument && (
        <DocumentDetailModal documentId={openDocument} toast={toast} onClose={() => setOpenDocument(null)} onChanged={documents.refresh} />
      )}
      {toasts}
    </Screen>
  );
}
