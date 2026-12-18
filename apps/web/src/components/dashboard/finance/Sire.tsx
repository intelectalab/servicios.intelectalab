"use client";

import { useCallback, useEffect, useState } from "react";
import { CircleCheck, Download, TriangleAlert } from "lucide-react";
import { apiFetch } from "@/lib/api";
import { APP_HEADERS } from "@/lib/auth";
import { dateTime, firstError } from "@/lib/crm";
import {
  Badge, Btn, Card, Field, FormGrid, INPUT, Kpi, Kpis, LoadError, Notice, PageHead, Screen, TD, TH, Tabs, useToasts,
} from "@/components/ui/proto";
import { PickSelect } from "@/components/ui/pick-select";
import type { SireIndex, SirePreview } from "@/types/finance";

const TABLE = "proto-tbl w-full border-collapse text-[13px]";

/** El mes anterior en AAAAMM: el periodo que se presenta. */
function lastPeriod(): string {
  const now = new Date();
  const date = new Date(now.getFullYear(), now.getMonth() - 1, 1);
  return `${date.getFullYear()}${String(date.getMonth() + 1).padStart(2, "0")}`;
}

/** Los últimos 24 periodos, para no escribir AAAAMM a mano. */
function periodOptions(): [string, string][] {
  const months = ["enero", "febrero", "marzo", "abril", "mayo", "junio", "julio", "agosto", "setiembre", "octubre", "noviembre", "diciembre"];
  const now = new Date();
  return Array.from({ length: 24 }, (_, index) => {
    const date = new Date(now.getFullYear(), now.getMonth() - 1 - index, 1);
    const key = `${date.getFullYear()}${String(date.getMonth() + 1).padStart(2, "0")}`;
    return [key, `${months[date.getMonth()]} ${date.getFullYear()}`] as [string, string];
  });
}

export default function Sire() {
  const { toast, toasts } = useToasts();
  const [index, setIndex] = useState<SireIndex | null>(null);
  const [preview, setPreview] = useState<SirePreview | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [reload, setReload] = useState(0);
  const [book, setBook] = useState<"RVIE" | "RCE">("RVIE");
  const [period, setPeriod] = useState(lastPeriod);
  const [opportunity, setOpportunity] = useState("02");
  const [busy, setBusy] = useState(false);
  const [showLayout, setShowLayout] = useState(false);

  useEffect(() => {
    let cancelled = false;
    apiFetch<SireIndex>("/v1/sire")
      .then((response) => { if (!cancelled) { setIndex(response); setError(""); } })
      .catch(() => { if (!cancelled) setError("No se pudo cargar el SIRE."); });
    return () => { cancelled = true; };
  }, [reload]);

  const load = useCallback(async () => {
    try {
      setPreview(await apiFetch<SirePreview>(`/v1/sire/preview?book=${book}&period=${period}&opportunity=${opportunity}`));
      setLoading(false);
    } catch (err) {
      setPreview(null);
      setLoading(false);
      toast(firstError(err, "No se pudo armar el registro."), "danger");
    }
  }, [book, period, opportunity, toast]);

  useEffect(() => {
    let cancelled = false;
    void Promise.resolve().then(() => { if (!cancelled) { setLoading(true); void load(); } });
    return () => { cancelled = true; };
  }, [load]);

  async function download() {
    setBusy(true);
    try {
      // NEXT_PUBLIC_API_URL ya termina en /api (antes se repetía: /api/api/v1/… daba 404).
      const response = await fetch(`${process.env.NEXT_PUBLIC_API_URL ?? ""}/v1/sire/download?book=${book}&period=${period}&opportunity=${opportunity}`, {
        credentials: "include",
        headers: { ...APP_HEADERS, Accept: "application/zip" },
      });
      if (!response.ok) {
        toast("No se pudo generar el archivo.", "danger");
        return;
      }
      const blob = await response.blob();
      const url = URL.createObjectURL(blob);
      const link = document.createElement("a");
      link.href = url;
      // El nombre lo da la API: el ZIP con el TXT adentro, y «POR-VALIDAR_» mientras el formato no esté cotejado.
      const fromServer = /filename="?([^";]+)"?/.exec(response.headers.get("content-disposition") ?? "")?.[1];
      link.setAttribute("download", fromServer ?? `${(preview?.file_name ?? `sire-${book}-${period}.TXT`).replace(/\.TXT$/, "")}.zip`);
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

  async function confirmLayout(confirmed: boolean) {
    setBusy(true);
    try {
      await apiFetch(`/v1/sire/confirm/${book}`, { method: "POST", body: JSON.stringify({ confirmed }) });
      toast(confirmed
        ? "Layout cotejado. El archivo ya sale sin la marca de «por validar»."
        : "Se retiró el cotejo: el archivo vuelve a salir marcado.");
      setReload((n) => n + 1);
      void load();
    } catch (err) {
      toast(firstError(err, "No se pudo registrar el cotejo."), "danger");
    } finally {
      setBusy(false);
    }
  }

  const current = index?.books.find((item) => item.key === book);
  const confirmation = index?.confirmed[book] ?? null;

  return (
    <Screen>
      {toasts}
      <PageHead
        title="SIRE"
        sub="El Registro de Ventas e Ingresos y el Registro de Compras en el archivo plano del módulo de la SUNAT. Sirve para comparar con la propuesta que la SUNAT ya armó, y para reemplazarla cuando no coinciden."
        actions={
          <Btn disabled={busy || !preview} onClick={download} permission="fiscal.view">
            <Download size={15} /><span>Descargar archivo</span>
          </Btn>
        }
      />

      {error ? (
        <Card><LoadError text={error} onRetry={() => setReload((n) => n + 1)} /></Card>
      ) : !index ? (
        <Card><p className="app-muted">Cargando…</p></Card>
      ) : (
        <>
          <Tabs
            tabs={index.books.map((item) => [item.key, item.label, null] as [string, string, number | null])}
            value={book}
            onChange={(value) => setBook(value as "RVIE" | "RCE")}
          />

          {!confirmation && current && (
            <Notice tone="warn">
              <strong>Antes de presentar este archivo conviene cotejar su formato una vez.</strong> Las {current.fields} posiciones
              del {book} se cotejaron contra dos fuentes que coinciden, pero {current.contrasted} de ellas se apoyan solo en la
              segunda, y nadie abrió todavía la plantilla oficial. Ábrela ({book === "RCE" ? "Anexo N.º 11" : "Anexo N.º 3"}, en
              cpe.sunat.gob.pe/estructura-de-archivos), compárala con la lista de «Ver el formato campo por campo» y corrige lo
              que esté movido. Mientras no esté hecho, el archivo se descarga marcado como «POR-VALIDAR».
            </Notice>
          )}
          {confirmation && (
            <Notice>
              Formato del {book} cotejado{confirmation.by ? ` por ${confirmation.by}` : ""} el {dateTime(confirmation.at)}.
              Si la SUNAT publica una estructura nueva, conviene volver a revisarlo.
            </Notice>
          )}

          <Card>
            <FormGrid>
              <Field label="Periodo">
                <PickSelect className={INPUT} value={period} onChange={setPeriod} options={periodOptions()} />
              </Field>
              <Field label="Oportunidad de presentación">
                <PickSelect
                  className={INPUT} value={opportunity} onChange={setOpportunity}
                  options={index.opportunities.map((item) => [item.key, item.label] as [string, string])}
                />
              </Field>
              <Field
                label="RUC del emisor"
                hint={!index.issuer.ruc ? "Complétalo en Facturación electrónica." : /^\d{11}$/.test(index.issuer.ruc) ? undefined : `Tiene ${index.issuer.ruc.replace(/\D/g, "").length} dígitos y debe tener 11: corrígelo en Facturación electrónica.`}
              >
                <input className={INPUT} value={index.issuer.ruc || "—"} readOnly />
              </Field>
            </FormGrid>
            {preview && (
              <p className="app-muted mt-3 text-[12.5px]">
                Nombre del archivo: <code className="font-mono">{preview.file_name}</code>, comprimido en{" "}
                <code className="font-mono">{preview.file_name.replace(/\.TXT$/, "")}.zip</code>: ese ZIP es el que se sube al SIRE.
              </p>
            )}
          </Card>

          {preview && (
            <>
              <Kpis>
                <Kpi label="Comprobantes" value={preview.totals.rows.toLocaleString("es-PE")} />
                <Kpi label="Base imponible" value={preview.totals.base.toLocaleString("es-PE", { minimumFractionDigits: 2 })} />
                <Kpi label="IGV" value={preview.totals.igv.toLocaleString("es-PE", { minimumFractionDigits: 2 })} />
                <Kpi
                  label="Total" value={preview.totals.total.toLocaleString("es-PE", { minimumFractionDigits: 2 })}
                  sub="Crúzalo con la propuesta de la SUNAT"
                />
              </Kpis>

              {preview.warnings.length > 0 && (
                <Notice tone="warn">
                  <ul className="grid gap-1">
                    {preview.warnings.map((warning) => (
                      <li key={warning} className="flex items-start gap-1.5">
                        <TriangleAlert size={14} className="mt-0.5 shrink-0" aria-hidden="true" />
                        <span>{warning}</span>
                      </li>
                    ))}
                  </ul>
                </Notice>
              )}

              <Card>
                <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
                  <h2 className="text-[14px] font-semibold">Primeras líneas del archivo</h2>
                  <div className="flex items-center gap-2">
                    <Badge tone="neutral">{`${Math.min(15, preview.rows.length)} de ${preview.totals.rows.toLocaleString("es-PE")}`}</Badge>
                    <Btn variant="ghost" size="sm" onClick={() => setShowLayout((value) => !value)}>
                      {showLayout ? "Ocultar el formato" : "Ver el formato campo por campo"}
                    </Btn>
                  </div>
                </div>
                {preview.rows.length === 0 ? (
                  <p className="app-muted text-[13px]">No hay comprobantes en ese periodo.</p>
                ) : (
                  <pre className="app-surface overflow-x-auto rounded-lg border border-[color:var(--p-field-border)] p-2.5 text-[11.5px] leading-relaxed">
                    {preview.rows.join("\n")}
                  </pre>
                )}
              </Card>

              {showLayout && (
                <Card>
                  <h2 className="mb-1.5 text-[14px] font-semibold">Formato del {book}, posición por posición</h2>
                  <p className="app-muted mb-2.5 text-[12.5px]">
                    Compara esta lista con la plantilla oficial. «Del anexo» es el orden que confirman las dos fuentes;
                    «Por contraste» es el que se apoya solo en la segunda y conviene confirmar.
                  </p>
                  <div className="overflow-x-auto">
                    <table className={TABLE}>
                      <thead>
                        <tr>
                          <th className={TH}>Pos.</th>
                          <th className={TH}>Dato</th>
                          <th className={TH}>Origen del orden</th>
                        </tr>
                      </thead>
                      <tbody>
                        {preview.layout.map((field) => (
                          <tr key={field.position}>
                            <td className={TD} data-label="Pos.">{field.position}</td>
                            <td className={TD} data-label="Dato">{field.note}</td>
                            <td className={TD} data-label="Origen del orden">
                              {field.confidence === "anexo"
                                ? <Badge tone="success">Del anexo</Badge>
                                : <Badge tone="warning">Por contraste</Badge>}
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                  <div className="mt-3.5 flex flex-wrap justify-end gap-2">
                    {confirmation ? (
                      <Btn variant="ghost" disabled={busy} onClick={() => confirmLayout(false)} permission="fiscal.manage">
                        Retirar el cotejo
                      </Btn>
                    ) : (
                      <Btn disabled={busy} onClick={() => confirmLayout(true)} permission="fiscal.manage">
                        <CircleCheck size={15} /><span>Ya lo cotejé con la plantilla oficial</span>
                      </Btn>
                    )}
                  </div>
                </Card>
              )}
            </>
          )}
          {loading && <Card><p className="app-muted">Armando el registro…</p></Card>}
        </>
      )}
    </Screen>
  );
}
