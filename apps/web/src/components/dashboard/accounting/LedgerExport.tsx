"use client";

import { useCallback, useEffect, useState } from "react";
import { Download, FileSpreadsheet, GripVertical, Plus, RotateCcw, X } from "lucide-react";
import { apiFetch } from "@/lib/api";
import { APP_HEADERS } from "@/lib/auth";
import { firstError } from "@/lib/crm";
import {
  Badge, Btn, Card, Field, FormGrid, INPUT, Kpi, Kpis, LoadError, Modal, Notice, PageHead, Screen, TD, TH, useToasts,
} from "@/components/ui/proto";
import { PickSelect } from "@/components/ui/pick-select";
import type { LedgerExportIndex, LedgerExportPreview } from "@/types/finance";

const TABLE = "proto-tbl w-full border-collapse text-[13px]";

const DELIMITERS: [string, string][] = [[";", "Punto y coma  ;"], [",", "Coma  ,"], ["|", "Barra vertical  |"]];
const SEPARATORS: [string, string][] = [[".", "Punto  1234.56"], [",", "Coma  1234,56"]];
const CURRENCIES: [string, string][] = [["iso", "PEN / USD"], ["concar", "MN / US  (CONCAR)"], ["numeric", "1 / 2  (tabla de SUNAT)"]];

/** El mes anterior completo: el que se le manda al contador, porque el actual no está cerrado. */
function lastMonth(): [string, string] {
  const now = new Date();
  const start = new Date(now.getFullYear(), now.getMonth() - 1, 1);
  const end = new Date(now.getFullYear(), now.getMonth(), 0);
  const iso = (date: Date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, "0")}-${String(date.getDate()).padStart(2, "0")}`;
  return [iso(start), iso(end)];
}

/**
 * Armado del formato propio de la empresa: qué columnas lleva el archivo, en qué orden, y cómo se
 * escriben las fechas y las cifras.
 *
 * Existe porque el layout que importa CONCAR (o CONTASIS, o SISCONT) cambia entre versiones y
 * entre estudios contables. Cuando el contador de un cliente pide otro orden, se ajusta acá y no
 * hace falta tocar el sistema.
 */
function FormatModal({ index, preset, onClose, onSaved }: {
  index: LedgerExportIndex;
  preset: string;
  onClose: () => void;
  onSaved: (message: string) => void;
}) {
  const format = index.formats.find((item) => item.key === preset);
  const [columns, setColumns] = useState<string[]>(format?.columns.map((column) => column.key) ?? []);
  const [delimiter, setDelimiter] = useState(";");
  const [separator, setSeparator] = useState(".");
  const [currency, setCurrency] = useState("iso");
  const [date, setDate] = useState("d/m/Y");
  const [decimals, setDecimals] = useState("2");
  const [headers, setHeaders] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  const label = (key: string) => index.fields.find((field) => field.key === key)?.label ?? key;
  const available = index.fields.filter((field) => !columns.includes(field.key));

  async function save(reset: boolean) {
    setBusy(true);
    setError("");
    try {
      await apiFetch(`/v1/ledger-export/formats/${preset}`, {
        method: "PUT",
        body: JSON.stringify(reset
          ? { reset: true }
          : { columns, delimiter, decimal_separator: separator, currency, date, decimals: Number(decimals), headers }),
      });
      onSaved(reset
        ? "Formato devuelto al de fábrica."
        : "Formato guardado. Manda una exportación al contador para que la confirme antes de usarla en serio.");
    } catch (err) {
      setError(firstError(err, "No se pudo guardar el formato."));
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal title={`Formato de ${format?.label ?? preset}`} size="lg" onClose={onClose}>
      {error && <Notice tone="warn">{error}</Notice>}
      <Notice>
        Pregúntale al contador del cliente en qué orden quiere las columnas y con qué separador. Lo que
        se guarde acá manda sobre el formato de fábrica, solo para esta empresa.
      </Notice>

      <FormGrid>
        <Field label="Separador de columnas">
          <PickSelect className={INPUT} value={delimiter} onChange={setDelimiter} options={DELIMITERS} />
        </Field>
        <Field label="Separador de decimales">
          <PickSelect className={INPUT} value={separator} onChange={setSeparator} options={SEPARATORS} />
        </Field>
        <Field label="Decimales">
          <PickSelect className={INPUT} value={decimals} onChange={setDecimals} options={[["0", "0"], ["2", "2"], ["3", "3"], ["4", "4"]]} />
        </Field>
        <Field label="Formato de fecha">
          <PickSelect className={INPUT} value={date} onChange={setDate} options={index.date_formats.map(([key, sample]) => [key, `${key}   ${sample}`] as [string, string])} />
        </Field>
        <Field label="Moneda">
          <PickSelect className={INPUT} value={currency} onChange={setCurrency} options={CURRENCIES} />
        </Field>
        <Field label="Primera fila con los nombres">
          <PickSelect className={INPUT} value={headers ? "1" : "0"} onChange={(value) => setHeaders(value === "1")} options={[["1", "Sí"], ["0", "No"]]} />
        </Field>
      </FormGrid>

      <div className="mt-4 grid gap-3 md:grid-cols-2">
        <div>
          <h3 className="mb-1.5 text-[13px] font-semibold">Columnas del archivo, en orden</h3>
          {columns.length === 0 ? (
            <p className="app-muted text-[12.5px]">Agrega al menos una columna de la lista de la derecha.</p>
          ) : (
            <ol className="grid gap-1">
              {columns.map((key, position) => (
                <li key={key} className="app-surface flex items-center gap-2 rounded-lg border border-[color:var(--p-field-border)] px-2 py-1.5 text-[12.5px]">
                  <GripVertical size={13} className="app-muted shrink-0" aria-hidden="true" />
                  <span className="app-muted w-5 shrink-0 tabular-nums">{position + 1}</span>
                  <span className="min-w-0 flex-1 truncate">{label(key)}</span>
                  <button
                    type="button" className="app-muted shrink-0" title="Subir" aria-label={`Subir ${label(key)}`}
                    disabled={position === 0}
                    onClick={() => setColumns((current) => {
                      const next = [...current];
                      [next[position - 1], next[position]] = [next[position], next[position - 1]];
                      return next;
                    })}
                  >↑</button>
                  <button
                    type="button" className="app-muted shrink-0" title="Bajar" aria-label={`Bajar ${label(key)}`}
                    disabled={position === columns.length - 1}
                    onClick={() => setColumns((current) => {
                      const next = [...current];
                      [next[position + 1], next[position]] = [next[position], next[position + 1]];
                      return next;
                    })}
                  >↓</button>
                  <button
                    type="button" className="shrink-0 text-[color:var(--p-danger-text)]" title="Quitar" aria-label={`Quitar ${label(key)}`}
                    onClick={() => setColumns((current) => current.filter((item) => item !== key))}
                  ><X size={13} /></button>
                </li>
              ))}
            </ol>
          )}
        </div>
        <div>
          <h3 className="mb-1.5 text-[13px] font-semibold">Datos disponibles</h3>
          <ul className="grid max-h-[320px] gap-1 overflow-auto pr-1">
            {available.map((field) => (
              <li key={field.key}>
                <button
                  type="button"
                  className="app-surface flex w-full items-center gap-2 rounded-lg border border-[color:var(--p-field-border)] px-2 py-1.5 text-left text-[12.5px]"
                  onClick={() => setColumns((current) => [...current, field.key])}
                >
                  <Plus size={13} className="app-muted shrink-0" aria-hidden="true" />
                  <span className="min-w-0 flex-1 truncate">{field.label}</span>
                </button>
              </li>
            ))}
            {available.length === 0 && <li className="app-muted text-[12.5px]">Ya están todas en el archivo.</li>}
          </ul>
        </div>
      </div>

      <div className="mt-5 flex flex-wrap justify-end gap-2">
        <Btn variant="ghost" disabled={busy} onClick={() => save(true)} permission="accounting.manage">
          <RotateCcw size={15} /><span>Volver al de fábrica</span>
        </Btn>
        <Btn variant="ghost" onClick={onClose}>Cancelar</Btn>
        <Btn disabled={busy || columns.length === 0} onClick={() => save(false)} permission="accounting.manage">Guardar formato</Btn>
      </div>
    </Modal>
  );
}

export default function LedgerExport() {
  const { toast, toasts } = useToasts();
  const [index, setIndex] = useState<LedgerExportIndex | null>(null);
  const [preview, setPreview] = useState<LedgerExportPreview | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [reload, setReload] = useState(0);
  const [preset, setPreset] = useState("generico");
  const [[from, to], setRange] = useState<[string, string]>(lastMonth);
  const [editing, setEditing] = useState(false);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    let cancelled = false;
    apiFetch<LedgerExportIndex>("/v1/ledger-export")
      .then((response) => { if (!cancelled) { setIndex(response); setError(""); } })
      .catch(() => { if (!cancelled) setError("No se pudieron cargar los formatos de exportación."); });
    return () => { cancelled = true; };
  }, [reload]);

  // El estado se toca solo en la continuación de la promesa, nunca de forma sincrónica dentro del
  // efecto: hacerlo ahí encadena renders.
  const load = useCallback(async () => {
    try {
      const response = await apiFetch<LedgerExportPreview>(`/v1/ledger-export/preview?format=${preset}&from=${from}&to=${to}`);
      setPreview(response);
      setLoading(false);
    } catch (err) {
      setLoading(false);
      toast(firstError(err, "No se pudo armar la vista previa."), "danger");
    }
  }, [preset, from, to, toast]);

  useEffect(() => {
    let cancelled = false;
    // Un cambio de formato o de periodo deja la vista previa anterior en pantalla hasta que llega
    // la nueva, con el aviso de que se está armando: así la tabla no parpadea.
    void Promise.resolve().then(() => { if (!cancelled) { setLoading(true); void load(); } });
    return () => { cancelled = true; };
  }, [load]);

  /**
   * Baja el archivo. No pasa por apiFetch porque eso espera JSON y acá viene texto plano; la
   * sesión viaja en la cookie, así que basta con `credentials: "include"`.
   */
  async function download() {
    setBusy(true);
    try {
      // NEXT_PUBLIC_API_URL ya termina en /api (antes se repetía: /api/api/v1/… daba 404).
      const response = await fetch(`${process.env.NEXT_PUBLIC_API_URL ?? ""}/v1/ledger-export/download?format=${preset}&from=${from}&to=${to}`, {
        credentials: "include",
        headers: { ...APP_HEADERS, Accept: "text/plain" },
      });
      if (!response.ok) {
        toast(response.status === 403 ? "Te falta el permiso de exportar contabilidad." : "No se pudo generar el archivo.", "danger");
        return;
      }
      const blob = await response.blob();
      const url = URL.createObjectURL(blob);
      const link = document.createElement("a");
      link.href = url;
      link.setAttribute("download", `asientos-${preset}-${from}-${to}.${preset === "contasis" ? "txt" : "csv"}`);
      document.body.appendChild(link);
      link.click();
      document.body.removeChild(link);
      URL.revokeObjectURL(url);
      toast("Archivo generado. Queda anotado en la auditoría.");
    } catch {
      toast("No se pudo generar el archivo.", "danger");
    } finally {
      setBusy(false);
    }
  }

  const current = index?.formats.find((item) => item.key === preset);

  return (
    <Screen>
      {toasts}
      <PageHead
        title="Exportar al sistema contable"
        sub="Los asientos del periodo en el formato que importa el programa del estudio contable del cliente. El contador no necesita el Excel de ventas: necesita los asientos armados."
        actions={
          <>
            <Btn variant="ghost" disabled={!index} onClick={() => setEditing(true)} permission="accounting.manage">
              Ajustar el formato
            </Btn>
            <Btn disabled={busy || !preview || preview.totals.lines === 0} onClick={download} permission="accounting.export">
              <Download size={15} /><span>Descargar archivo</span>
            </Btn>
          </>
        }
      />

      {error ? (
        <Card><LoadError text={error} onRetry={() => setReload((n) => n + 1)} /></Card>
      ) : !index ? (
        <Card><p className="app-muted">Cargando formatos…</p></Card>
      ) : (
        <>
          <Card>
            <FormGrid>
              <Field label="Sistema contable del cliente" hint={current?.customized ? "Esta empresa tiene un formato propio guardado." : undefined}>
                <PickSelect
                  className={INPUT}
                  value={preset}
                  onChange={setPreset}
                  options={index.formats.map((format) => [format.key, format.label + (format.customized ? "  (ajustado)" : "")] as [string, string])}
                />
              </Field>
              <Field label="Desde">
                <input className={INPUT} type="date" value={from} onChange={(event) => setRange(([, end]) => [event.target.value, end])} />
              </Field>
              <Field label="Hasta">
                <input className={INPUT} type="date" value={to} onChange={(event) => setRange(([start]) => [start, event.target.value])} />
              </Field>
            </FormGrid>
            {current?.note && <div className="mt-3"><Notice tone="warn">{current.note}</Notice></div>}
          </Card>

          {preview && (
            <>
              <Kpis>
                <Kpi label="Asientos" value={preview.totals.entries.toLocaleString("es-PE")} icon={<FileSpreadsheet size={20} />} />
                <Kpi label="Líneas" value={preview.totals.lines.toLocaleString("es-PE")} />
                <Kpi
                  label="Debe" tone={preview.balanced ? "success" : "danger"}
                  value={preview.totals.debit.toLocaleString("es-PE", { minimumFractionDigits: 2 })}
                  sub={preview.balanced ? "Cuadra con el haber" : "No cuadra con el haber"}
                />
                <Kpi
                  label="Haber" tone={preview.balanced ? "success" : "danger"}
                  value={preview.totals.credit.toLocaleString("es-PE", { minimumFractionDigits: 2 })}
                  sub="Crúzalo con las cifras del contador"
                />
              </Kpis>

              {preview.totals.lines === 0 ? (
                <Card>
                  <p className="app-muted text-[13px]">
                    No hay asientos contabilizados en ese periodo. Revisa las fechas, o si el periodo todavía no tiene movimiento.
                  </p>
                </Card>
              ) : (
                <Card>
                  <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
                    <h2 className="text-[14px] font-semibold">Primeras filas del archivo</h2>
                    <Badge tone="neutral">{`${Math.min(25, preview.rows.length)} de ${preview.totals.lines.toLocaleString("es-PE")} líneas`}</Badge>
                  </div>
                  <p className="app-muted mb-2.5 text-[12.5px]">
                    Mándale esta exportación al contador para que la revise antes de importarla. Si pide otro
                    orden de columnas u otro separador, se ajusta en «Ajustar el formato».
                  </p>
                  <div className="overflow-x-auto">
                    <table className={TABLE}>
                      <thead>
                        <tr>{preview.columns.map((column) => <th key={column.key} className={TH}>{column.label}</th>)}</tr>
                      </thead>
                      <tbody>
                        {preview.rows.map((row, position) => (
                          <tr key={position}>
                            {row.map((cell, cellPosition) => (
                              <td key={cellPosition} className={TD} data-label={preview.columns[cellPosition]?.label}>
                                {cell === "" ? <span className="app-muted">—</span> : cell}
                              </td>
                            ))}
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                </Card>
              )}
            </>
          )}
          {loading && <Card><p className="app-muted">Armando la vista previa…</p></Card>}
        </>
      )}

      {editing && index && (
        <FormatModal
          index={index}
          preset={preset}
          onClose={() => setEditing(false)}
          onSaved={(message) => { setEditing(false); toast(message); setReload((n) => n + 1); setLoading(true); void load(); }}
        />
      )}
    </Screen>
  );
}
