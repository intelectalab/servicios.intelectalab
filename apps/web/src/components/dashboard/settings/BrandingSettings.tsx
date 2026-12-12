"use client";

import { useEffect, useRef, useState, useSyncExternalStore, type FormEvent } from "react";
import { FileDown, ImageUp, Lock, Palette, Trash2, Wand2 } from "lucide-react";
import { apiFetch } from "@/lib/api";
import { useAccess } from "@/lib/access-context";
import { CompanySettingsCards } from "@/components/dashboard/settings/CompanySettingsCards";
import { BackupSettings } from "@/components/dashboard/settings/BackupSettings";
import { fieldErrors, firstError } from "@/lib/crm";
import { DEFAULT_PRIMARY, brandingTrial, readableOnWhite, setBranding, subscribeToBranding, textOn, tint, type Branding } from "@/lib/branding";
import { ColorField, HEX, ImageSlot } from "@/components/dashboard/settings/brandingParts";
import { AppearanceSettings, type AppearanceDraft } from "@/components/dashboard/settings/AppearanceSettings";
import { LoginPageSettings } from "@/components/dashboard/settings/LoginPageSettings";
import { downloadDocumentPdf } from "@/lib/document-pdf";
import { Btn, Card, Chip, Field, FormGrid, INPUT, LoadError, Modal, PageHead, Screen, Tabs, btnClass, deniedText, useToasts } from "@/components/ui/proto";

/**
 * Pestaña Marca: colores de los documentos y pie. `doc_own` falso = los documentos usan los colores
 * de la apariencia (lo de siempre); verdadero = sus propios `doc_primary` y `doc_secondary`.
 */
type Form = { doc_own: boolean; doc_primary: string; doc_secondary: string; address: string; phone: string; email: string; website: string };

const toForm = (branding: Branding): Form => ({
  doc_own: Boolean(branding.doc_primary_color),
  doc_primary: branding.doc_primary_color ?? branding.primary_color,
  doc_secondary: branding.doc_primary_color ? branding.doc_secondary_color ?? "" : branding.secondary_color ?? "",
  address: branding.address ?? "",
  phone: branding.phone ?? "",
  email: branding.email ?? "",
  website: branding.website ?? "",
});

const css = (rgb: [number, number, number]) => `rgb(${rgb.join(" ")})`;

/** Colores de la apariencia: los de Apariencia sin guardar si los hay (y son válidos), si no los guardados. */
type Look = { primary: string; secondary: string | null; draft: boolean };
function appearanceLook(branding: Branding, draft: AppearanceDraft | null): Look {
  if (draft && HEX.test(draft.primary_color) && (!draft.secondary_color || HEX.test(draft.secondary_color))) {
    return { primary: draft.primary_color.toUpperCase(), secondary: draft.secondary_color ? draft.secondary_color.toUpperCase() : null, draft: true };
  }
  return { primary: branding.primary_color, secondary: branding.secondary_color, draft: false };
}

/** Los colores que llevarán los documentos con lo que está en pantalla. */
function formDocColors(branding: Branding, form: Form, look: Look) {
  if (!form.doc_own) return look;
  return { primary: HEX.test(form.doc_primary) ? form.doc_primary.toUpperCase() : DEFAULT_PRIMARY, secondary: HEX.test(form.doc_secondary) ? form.doc_secondary.toUpperCase() : null };
}

/** Cómo se verá la cabecera de un documento con estos datos (antes de guardarlos). */
function DocumentPreview({ branding, form, look }: { branding: Branding; form: Form; look: Look }) {
  const { primary, secondary } = formDocColors(branding, form, look);
  const accent = css(readableOnWhite(primary));
  const initials = branding.name.split(" ").filter(Boolean).slice(0, 2).map((word) => word[0]).join("").toUpperCase();
  const contact = [form.phone, form.email, form.website].filter(Boolean).join(" · ");
  return (
    <div className="overflow-hidden rounded-lg border border-[color:var(--app-border)] bg-[#fff] text-[#1D1D1B] shadow-[0_2px_10px_rgba(8,25,55,.08)]" aria-label="Vista previa del documento">
      <div style={{ background: primary, height: 7 }} />
      {secondary && <div style={{ background: secondary, height: 2 }} />}
      <div className="grid grid-cols-[minmax(0,1fr)] gap-3 p-4 text-[11px]">
        <div className="flex items-start justify-between gap-3">
          <div className="flex min-w-0 items-center gap-2.5">
            {branding.logo ? (
              // eslint-disable-next-line @next/next/no-img-element -- data URL del logo limpio, sin optimización de Next.
              <img src={branding.logo} alt={`Logo de ${branding.name}`} className="max-h-10 max-w-[110px] object-contain" />
            ) : (
              <span className="grid h-9 w-9 shrink-0 place-items-center rounded-md text-xs font-bold" style={{ background: primary, color: css(textOn(primary)) }}>{initials}</span>
            )}
            <div className="min-w-0">
              <strong className="block truncate text-[12px]">{branding.name}</strong>
              <span className="block text-[#6E7887]">{[branding.tax_identifier ? `RUC ${branding.tax_identifier}` : null, form.address].filter(Boolean).join(" · ")}</span>
            </div>
          </div>
          <div className="shrink-0 text-right">
            <strong className="block text-[14px]" style={{ color: accent }}>COTIZACIÓN</strong>
            <span className="font-semibold">N.º COT-2026-0001</span>
          </div>
        </div>
        <div className="rounded-md py-2 pl-3 pr-2" style={{ background: css(tint(primary, 0.07)), borderLeft: `3px solid ${primary}` }}>
          <span className="block text-[9px] font-bold uppercase" style={{ color: accent }}>Cliente</span>
          Minera Los Andes S.A.C.
        </div>
        <div className="overflow-hidden rounded-md">
          <div className="grid grid-cols-[1fr_auto] px-2 py-1.5 font-bold" style={{ background: primary, color: css(textOn(primary)) }}>
            <span>Descripción</span><span>Total</span>
          </div>
          <div className="grid grid-cols-[1fr_auto] px-2 py-1.5"><span>Mantenimiento preventivo</span><span>760.00</span></div>
          <div className="grid grid-cols-[1fr_auto] px-2 py-1.5" style={{ background: css(tint(primary, 0.035)) }}><span>Visita técnica</span><span>136.80</span></div>
        </div>
        <div className="ml-auto flex w-full max-w-[220px] justify-between gap-3 rounded px-2 py-1.5 font-bold" style={{ background: primary, color: css(textOn(primary)) }}>
          <span>TOTAL</span><span>S/ 896.80</span>
        </div>
        <div className="border-t pt-1.5" style={{ borderColor: primary }}>
          <strong className="block text-[10px]">{branding.name}{branding.tax_identifier ? ` · RUC ${branding.tax_identifier}` : ""}</strong>
          {contact && <span className="text-[10px] text-[#6E7887]">{contact}</span>}
        </div>
      </div>
    </div>
  );
}

/**
 * Pestañas de Configuración, una pregunta cada una: Logos e íconos (todas las imágenes de la marca),
 * Apariencia (cómo se ve el sistema), Documentos (cómo salen los PDF y los Excel) y Página de ingreso.
 * La elegida se recuerda en el navegador.
 */
const TAB_KEY = "erp.settings.tab";
const TABS: [string, string, null][] = [
  ["GENERAL", "General", null], ["LOGOS", "Logos e íconos", null], ["APPEARANCE", "Apariencia", null],
  ["DOCUMENTS", "Documentos", null], ["LOGIN", "Página de ingreso", null], ["BACKUP", "Respaldo y mantenimiento", null],
];
const TAB_KEYS = ["GENERAL", "LOGOS", "APPEARANCE", "DOCUMENTS", "LOGIN", "BACKUP"];
// La antigua «Marca de la empresa» (recordada en el navegador o en un enlace) abre Documentos.
const tabKey = (value: string) => (value === "BRAND" ? "DOCUMENTS" : TAB_KEYS.includes(value) ? value : null);

// Si el navegador no deja guardar, la pestaña vale solo mientras dure la visita.
let currentTab = "GENERAL";

function savedTab(): string {
  try {
    const value = window.localStorage.getItem(TAB_KEY);
    if (value) currentTab = tabKey(value) ?? "GENERAL";
  } catch { /* sin almacenamiento */ }
  return currentTab;
}

const tabListeners = new Set<() => void>();

// Un aviso con enlace "/settings?tab=backup" (copia lista) abre directo esa pestaña.
function tabFromLink() {
  if (typeof window === "undefined") return;
  const wanted = new URLSearchParams(window.location.search).get("tab");
  if (wanted && tabKey(wanted.toUpperCase())) {
    currentTab = tabKey(wanted.toUpperCase()) as string;
    try { window.localStorage.setItem(TAB_KEY, currentTab); } catch { /* solo esta visita */ }
    window.history.replaceState(null, "", window.location.pathname);
  }
}

export default function BrandingSettings() {
  // «Usar los colores del logo» (Marca) abre Apariencia con ellos en el formulario, sin guardar.
  const [startFromLogo, setStartFromLogo] = useState(false);
  const [appearanceDraft, setAppearanceDraft] = useState<AppearanceDraft | null>(null);
  useEffect(() => {
    tabFromLink();
    tabListeners.forEach((listener) => listener());
  }, []);
  const tab = useSyncExternalStore(
    (listener) => { tabListeners.add(listener); return () => { tabListeners.delete(listener); }; },
    savedTab,
    () => "GENERAL",
  );
  function changeTab(next: string) {
    currentTab = next;
    try { window.localStorage.setItem(TAB_KEY, next); } catch { /* sin almacenamiento: solo esta visita */ }
    tabListeners.forEach((listener) => listener());
  }
  const { toast, toasts } = useToasts();
  const { can, loading: accessLoading } = useAccess();
  const canManage = !accessLoading && can("tenant.manage");
  const fileRef = useRef<HTMLInputElement>(null);
  const [branding, setData] = useState<Branding | null>(null);
  const [form, setForm] = useState<Form | null>(null);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [error, setError] = useState("");
  const [reload, setReload] = useState(0);
  const [busy, setBusy] = useState<"logo" | "save" | "remove" | "pdf" | "image" | null>(null);
  const [previewUrl, setPreviewUrl] = useState<string | null>(null);

  function closePreview() {
    if (previewUrl) URL.revokeObjectURL(previewUrl);
    setPreviewUrl(null);
  }

  useEffect(() => {
    let cancelled = false;
    async function load() {
      try {
        // Con la imagen de fondo del ingreso (la lectura normal no la trae: pesa).
        const data = await apiFetch<Branding>("/v1/branding?with_login_image=1");
        if (cancelled) return;
        setData(data);
        setForm(toForm(data));
        setError("");
      } catch {
        if (!cancelled) setError("No se pudo cargar la marca de la empresa.");
      }
    }
    load();
    return () => { cancelled = true; };
  }, [reload]);

  // Lo guardado desde la barra de «Probar en el sistema» llega aquí (una prueba en curso, no).
  useEffect(() => subscribeToBranding((next) => {
    if (brandingTrial()) return;
    setData((current) => (current ? { ...next, login_bg_image: next.login_bg_image ?? current.login_bg_image } : current));
  }), []);

  /** Lo guardado en las pestañas Apariencia y Página de ingreso (los documentos que siguen la apariencia, también). */
  function stored(data: Branding) {
    setData(data);
    setStartFromLogo(false);
    setForm((current) => {
      if (!current) return toForm(data);
      if (current.doc_own) return current;
      return { ...current, doc_primary: data.primary_color, doc_secondary: data.secondary_color ?? "" };
    });
  }

  /** Logo oscuro o ícono subido o quitado: no toca lo que se está escribiendo en Documentos. */
  function imageSaved(data: Branding, message: string) {
    setData(data);
    setBranding(data);
    toast(message);
  }

  function applied(data: Branding, message: string) {
    setData(data);
    setForm(toForm(data));
    setErrors({});
    setBranding(data);
    toast(message);
  }

  async function upload(file: File | undefined) {
    if (!file) return;
    if (file.size > 2 * 1024 * 1024) {
      toast("El logo no puede pesar más de 2 MB.", "danger");
      return;
    }
    setBusy("logo");
    try {
      const body = new FormData();
      body.append("logo", file);
      const data = await apiFetch<Branding>("/v1/branding/logo", { method: "POST", body });
      applied(data, data.palette.length ? "Logo guardado. Tus colores no cambiaron: si quieres los del logo, usa «Usar los colores del logo»." : "Logo guardado");
    } catch (err) {
      toast(firstError(err, "No se pudo subir el logo."), "danger");
    } finally {
      setBusy(null);
      if (fileRef.current) fileRef.current.value = "";
    }
  }

  async function removeLogo() {
    setBusy("remove");
    try {
      applied(await apiFetch<Branding>("/v1/branding/logo", { method: "DELETE" }), "Logo quitado");
    } catch (err) {
      toast(firstError(err, "No se pudo quitar el logo."), "danger");
    } finally {
      setBusy(null);
    }
  }

  async function save(event: FormEvent) {
    event.preventDefault();
    if (!form) return;
    setBusy("save");
    try {
      const data = await apiFetch<Branding>("/v1/branding", {
        method: "PUT",
        // Colores de los documentos y pie. Los del sistema se guardan en la pestaña Apariencia.
        body: JSON.stringify({
          doc_primary_color: form.doc_own ? form.doc_primary.toUpperCase() : null,
          doc_secondary_color: form.doc_own && form.doc_secondary ? form.doc_secondary.toUpperCase() : null,
          address: form.address, phone: form.phone, email: form.email, website: form.website,
        }),
      });
      applied(data, "Marca guardada");
    } catch (err) {
      setErrors(fieldErrors(err));
      toast(firstError(err, "No se pudo guardar la marca."), "danger");
    } finally {
      setBusy(null);
    }
  }

  /** PDF de ejemplo con lo que está en pantalla (aunque aún no se haya guardado). */
  async function samplePdf() {
    if (!branding || !form) return;
    setBusy("pdf");
    const colors = formDocColors(branding, form, appearanceLook(branding, appearanceDraft));
    const draft: Branding = {
      ...branding,
      document_primary_color: colors.primary,
      document_secondary_color: colors.secondary,
      address: form.address || null, phone: form.phone || null, email: form.email || null, website: form.website || null,
    };
    setBranding(draft);
    try {
      // Se muestra en una ventana con su botón de descarga: si se descargara solo al terminar
      // (unos segundos después del clic), el navegador bloquearía la segunda descarga de la página.
      const blob = await downloadDocumentPdf({
        file: "Ejemplo_documento",
        title: "COTIZACIÓN",
        number: "COT-2026-0001",
        watermark: "EJEMPLO",
        left: [["Cliente", "Minera Los Andes S.A.C."], ["Documento", "RUC 20512345671"], ["Dirección", "Av. Industrial 450, Lima"]],
        right: [["Fecha de emisión", new Date().toLocaleDateString("es-PE")], ["Válida hasta", "30 días"], ["Moneda", "Soles"]],
        head: ["#", "Descripción", "Unidad", "Cant.", "P. unitario", "Total c/IGV"],
        rows: [
          ["1", "Mantenimiento preventivo de equipos", "servicio", "2", "380.00", "760.00"],
          ["2", "Visita técnica de diagnóstico", "visita", "1", "115.93", "136.80"],
        ],
        numCols: [3, 4, 5],
        totals: [["Subtotal", "S/ 760.00"], ["IGV 18%", "S/ 136.80"], ["TOTAL", "S/ 896.80", true]],
        notes: [["Condiciones", "Documento de ejemplo para revisar el diseño con la marca de la empresa."]],
        signatures: (companyName) => ["Aceptación del cliente", `Por ${companyName}`],
      }, { asBlob: true });
      if (blob) setPreviewUrl(URL.createObjectURL(blob));
    } catch {
      toast("No se pudo generar el PDF de ejemplo.", "danger");
    } finally {
      // Lo que no se guardó no se queda para los documentos reales.
      setBranding(branding);
      setBusy(null);
    }
  }

  // Elegir una pestaña a mano no trae los colores del logo (solo el botón «Usar los colores del logo»).
  // Apariencia con cambios sin guardar lleva un punto, para que no se olviden al cambiar de pestaña.
  const tabList = appearanceDraft ? TABS.map((t): [string, string, null] => (t[0] === "APPEARANCE" ? [t[0], `${t[1]} •`, null] : t)) : TABS;
  const tabs = <Tabs tabs={tabList} value={tab} onChange={(next) => { setStartFromLogo(false); changeTab(next); }} />;

  // Respaldo y mantenimiento: copia completa de los datos y exportaciones rápidas.
  if (tab === "BACKUP") {
    return (
      <Screen>
        <PageHead title="Configuración" />
        {tabs}
        <BackupSettings toast={toast} />
        {toasts}
      </Screen>
    );
  }

  // General: identidad y región, comercial y dónde se configura lo demás.
  if (tab === "GENERAL") {
    return (
      <Screen>
        <PageHead title="Configuración" />
        {tabs}
        <CompanySettingsCards canManage={canManage} toast={toast} />
        {toasts}
      </Screen>
    );
  }

  if (!error && branding && (tab === "APPEARANCE" || tab === "LOGIN")) {
    return (
      <Screen>
        <PageHead title="Configuración" />
        {tabs}
        {tab === "APPEARANCE"
          ? <AppearanceSettings branding={branding} canManage={canManage} toast={toast} onSaved={stored} startFromLogo={startFromLogo} draft={appearanceDraft} onDraft={setAppearanceDraft} />
          : <LoginPageSettings branding={branding} canManage={canManage} toast={toast} onSaved={stored} appearance={appearanceDraft} onOpenAppearance={() => changeTab("APPEARANCE")} />}
        {toasts}
      </Screen>
    );
  }

  if (error) return <Screen><PageHead title="Configuración" />{tabs}<Card><LoadError text={error} onRetry={() => setReload((n) => n + 1)} /></Card></Screen>;
  if (!branding || !form) {
    return <Screen><PageHead title="Configuración" />{tabs}<div className="h-64 animate-pulse rounded-xl bg-[var(--app-surface-muted)]" aria-busy="true" /></Screen>;
  }

  const set = (patch: Partial<Form>) => setForm({ ...form, ...patch });
  const look = appearanceLook(branding, appearanceDraft);
  const readOnly = !canManage ? (
    <span title={deniedText("tenant.manage")}><Chip tone="neutral"><Lock size={11} className="mr-1" aria-hidden="true" />Solo lectura</Chip></span>
  ) : undefined;

  // Logos e íconos: todas las imágenes de la marca en un solo lugar.
  if (tab === "LOGOS") {
    const initials = branding.name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0]).join("").toUpperCase();
    return (
      <Screen>
        <PageHead title="Configuración" />
        {tabs}
        <div className="grid items-start gap-[18px] xl:grid-cols-[minmax(0,7fr)_minmax(0,5fr)]">
          <div className="min-w-0">
            <Card title="Logo de la empresa" actions={readOnly}>
              <div className="flex flex-wrap items-center gap-4">
                <div className="grid h-[110px] w-[220px] shrink-0 place-items-center rounded-lg border border-dashed border-[color:var(--app-border)] bg-[repeating-conic-gradient(#f1f4f8_0%_25%,#ffffff_0%_50%)] bg-[length:16px_16px] p-3">
                  {branding.logo ? (
                    // eslint-disable-next-line @next/next/no-img-element -- data URL del logo limpio.
                    <img src={branding.logo} alt={`Logo de ${branding.name}`} className="max-h-[84px] max-w-[194px] object-contain" />
                  ) : (
                    <span className="app-muted text-center text-xs">Sin logo: los documentos llevan las iniciales de la empresa</span>
                  )}
                </div>
                <div className="grid min-w-0 flex-1 gap-2">
                  <p className="app-muted text-[12.5px]">PNG, JPG o WEBP de hasta 2 MB. Mejor con fondo transparente y horizontal.</p>
                  <div className="flex flex-wrap gap-2">
                    {/* `relative`: el campo oculto se coloca respecto del botón y no agrega franjas a la página. */}
                    <label className="relative">
                      <input
                        ref={fileRef} type="file" accept="image/png,image/jpeg,image/webp" className="sr-only"
                        onChange={(e) => upload(e.target.files?.[0])} disabled={!canManage || busy !== null}
                      />
                      <Btn permission="tenant.manage" disabled={busy !== null} onClick={() => fileRef.current?.click()}>
                        <ImageUp size={16} />
                        <span>{busy === "logo" ? "Subiendo…" : branding.has_logo ? "Cambiar logo" : "Subir logo"}</span>
                      </Btn>
                    </label>
                    {branding.has_logo && (
                      <Btn variant="danger-ghost" permission="tenant.manage" disabled={busy !== null} onClick={removeLogo}>
                        <Trash2 size={15} />
                        <span>{busy === "remove" ? "Quitando…" : "Quitar logo"}</span>
                      </Btn>
                    )}
                  </div>
                  <p className="app-muted text-[12px]">Subir, cambiar o quitar el logo no cambia los colores: esos se eligen en Apariencia.</p>
                </div>
              </div>
              {branding.palette.length > 0 && canManage && (
                <div className="mt-4 flex flex-wrap items-center gap-3 rounded-lg border border-[color:var(--app-border)] px-3 py-2.5">
                  <span className="flex items-center gap-1.5" aria-hidden="true">
                    {branding.palette.slice(0, 5).map((hex) => <span key={hex} className="h-5 w-5 rounded border border-[rgb(0_0_0/0.08)]" style={{ background: hex }} />)}
                  </span>
                  <span className="app-muted min-w-[180px] flex-1 text-[12.5px]">Colores del logo. Puedes llevarlos al sistema y revisarlos antes de guardar.</span>
                  <Btn size="sm" variant="secondary" disabled={busy !== null} onClick={() => { setAppearanceDraft(null); setStartFromLogo(true); changeTab("APPEARANCE"); }}>
                    <Wand2 size={14} />
                    <span>Usar los colores del logo</span>
                  </Btn>
                </div>
              )}
            </Card>

            <Card title="Logo para fondo oscuro e ícono de la pestaña" actions={readOnly}>
              <div className="grid gap-5 sm:grid-cols-2">
                <ImageSlot
                  kind="logo-dark" label="Logo para fondo oscuro" wide dark src={branding.logo_dark} maxMb={2}
                  hint="Opcional. Va sobre la barra lateral, la cabecera del portal y el panel del ingreso, sin la placa blanca. PNG con fondo transparente, hasta 2 MB."
                  canManage={canManage} busy={busy !== null} setBusy={(on) => setBusy(on ? "image" : null)} onSaved={imageSaved} toast={toast}
                />
                <ImageSlot
                  kind="favicon" label="Ícono de la pestaña" src={branding.favicon} maxMb={0.5}
                  hint="Cuadrado (se recorta al centro y queda de 64 × 64). PNG, JPG o WEBP, hasta 512 KB."
                  canManage={canManage} busy={busy !== null} setBusy={(on) => setBusy(on ? "image" : null)} onSaved={imageSaved} toast={toast}
                />
              </div>
            </Card>
          </div>

          <Card title="Dónde se ve cada uno">
            <div className="grid gap-3 text-[12px]">
              <span className="app-muted text-[12px] font-semibold uppercase tracking-[.04em]">Pestaña del navegador</span>
              <div className="flex items-center gap-2 rounded-t-lg border border-b-0 border-[color:var(--app-border)] bg-[var(--app-surface-muted)] px-3 py-2">
                {branding.favicon
                  // eslint-disable-next-line @next/next/no-img-element -- data URL del ícono limpio.
                  ? <img src={branding.favicon} alt="" className="h-4 w-4 rounded-sm" />
                  : <span className="grid h-4 w-4 place-items-center rounded-sm bg-[var(--p-accent)] text-[8px] font-bold text-[color:var(--p-on-accent)]" aria-hidden="true">{initials.slice(0, 1)}</span>}
                <span className="app-text truncate">Panel de control · {branding.trade_name || branding.name}</span>
              </div>
              <span className="app-muted text-[12px] font-semibold uppercase tracking-[.04em]">Documentos y fondos claros</span>
              <div className="grid h-16 place-items-center rounded-lg border border-[color:var(--app-border)] bg-[#fff] p-2">
                {branding.logo
                  // eslint-disable-next-line @next/next/no-img-element -- data URL del logo limpio.
                  ? <img src={branding.logo} alt="" className="max-h-[46px] max-w-[180px] object-contain" />
                  : <span className="text-[12px] text-[#5B6575]">Sin logo: las iniciales de la empresa</span>}
              </div>
              <span className="app-muted text-[12px] font-semibold uppercase tracking-[.04em]">Barra lateral, portal e ingreso</span>
              <div className="grid h-16 place-items-center rounded-lg p-2" style={{ background: "var(--side-bg, #0F5F86)" }}>
                {branding.logo_dark ? (
                  // eslint-disable-next-line @next/next/no-img-element -- data URL del logo limpio.
                  <img src={branding.logo_dark} alt="" className="max-h-[46px] max-w-[180px] object-contain" />
                ) : branding.logo ? (
                  <span className="grid h-11 place-items-center rounded-md bg-[#fff] px-2">
                    {/* eslint-disable-next-line @next/next/no-img-element -- data URL del logo limpio. */}
                    <img src={branding.logo} alt="" className="max-h-8 max-w-[160px] object-contain" />
                  </span>
                ) : <strong className="text-[14px] text-white">{initials}</strong>}
              </div>
              <p className="app-muted text-[12.5px]">
                Sin logo para fondo oscuro, el logo va sobre una placa blanca. Subir, cambiar o quitar un logo no cambia los colores.
              </p>
            </div>
          </Card>
        </div>
        {toasts}
      </Screen>
    );
  }

  // Documentos: sus colores, el pie y el PDF de ejemplo.
  return (
    <Screen>
      <PageHead
        title="Configuración"
        actions={
          <Btn variant="secondary" onClick={samplePdf} disabled={busy !== null}>
            <FileDown size={16} />
            <span>{busy === "pdf" ? "Generando…" : "PDF de ejemplo"}</span>
          </Btn>
        }
      />
      {tabs}

      <div className="grid items-start gap-[18px] xl:grid-cols-[minmax(0,7fr)_minmax(0,5fr)]">
        <div className="min-w-0">
          <form onSubmit={save}>
            <Card title="Colores de los documentos" actions={readOnly}>
              <label className="flex cursor-pointer items-start gap-2.5 text-[13px]">
                <input
                  type="checkbox" className="mt-0.5 h-4 w-4 shrink-0 accent-[var(--p-accent)]" checked={!form.doc_own} disabled={!canManage}
                  onChange={(e) => set(e.target.checked
                    ? { doc_own: false, doc_primary: look.primary, doc_secondary: look.secondary ?? "" }
                    : { doc_own: true })}
                />
                <span>
                  <span className="app-text block font-medium">Usar los colores de la apariencia</span>
                  <span className="app-muted block text-[12px]">Los PDF y los Excel llevan los mismos colores que el sistema. Desmárcalo para elegir otros solo para los documentos.</span>
                </span>
              </label>
              {form.doc_own ? (
                <div className="mt-4">
                  <FormGrid>
                    <ColorField
                      label="Color principal de los documentos" value={form.doc_primary} palette={branding.palette} disabled={!canManage} error={errors.doc_primary_color}
                      hint="Franjas, cabeceras de tabla y total. Los textos se oscurecen solos si hace falta para leerse sobre blanco."
                      onChange={(hex) => set({ doc_primary: hex })}
                    />
                    <ColorField
                      label="Color de acento de los documentos" value={form.doc_secondary} palette={branding.palette} optional disabled={!canManage} error={errors.doc_secondary_color}
                      hint="Línea fina bajo la franja superior. Opcional."
                      onChange={(hex) => set({ doc_secondary: hex })}
                    />
                  </FormGrid>
                </div>
              ) : (
                <div className="mt-3 flex flex-wrap items-center gap-2 text-[12.5px]">
                  <span className="flex overflow-hidden rounded-md border border-[rgb(0_0_0/0.08)]" aria-hidden="true">
                    <span className="h-6 w-6" style={{ background: look.primary }} />
                    {look.secondary && <span className="h-6 w-3" style={{ background: look.secondary }} />}
                  </span>
                  <span className="app-muted">
                    {look.draft ? "De Apariencia, sin guardar" : "En uso"}: {look.primary}{look.secondary ? ` y ${look.secondary}` : ""}.
                  </span>
                  <button type="button" className="inline-flex cursor-pointer items-center gap-1 font-medium text-[color:var(--p-brand-text)] underline" onClick={() => changeTab("APPEARANCE")}>
                    <Palette size={13} aria-hidden="true" />{look.draft ? "Volver a Apariencia para guardarlos" : "Cambiar en Apariencia"}
                  </button>
                </div>
              )}
            </Card>

            <Card title="Pie de los documentos" actions={readOnly}>
              <FormGrid>
                <Field label="Dirección" error={errors.address}>
                  <input className={INPUT} value={form.address} maxLength={300} disabled={!canManage} onChange={(e) => set({ address: e.target.value })} />
                </Field>
                <Field label="Teléfono" error={errors.phone}>
                  <input className={INPUT} value={form.phone} maxLength={40} inputMode="tel" disabled={!canManage} onChange={(e) => set({ phone: e.target.value })} />
                </Field>
                <Field label="Correo" error={errors.email}>
                  <input className={INPUT} value={form.email} maxLength={160} type="email" disabled={!canManage} onChange={(e) => set({ email: e.target.value })} />
                </Field>
                <Field label="Sitio web" error={errors.website}>
                  <input className={INPUT} value={form.website} maxLength={160} placeholder="www.miempresa.pe" disabled={!canManage} onChange={(e) => set({ website: e.target.value })} />
                </Field>
              </FormGrid>
              <div className="mt-4 flex flex-wrap justify-end gap-2">
                <Btn variant="secondary" disabled={busy !== null || !canManage} onClick={() => { setForm(toForm(branding)); setErrors({}); }}>Descartar cambios</Btn>
                <Btn type="submit" permission="tenant.manage" disabled={busy !== null}>{busy === "save" ? "Guardando…" : "Guardar"}</Btn>
              </div>
            </Card>
          </form>

        </div>

        <Card title="Vista previa">
          <DocumentPreview branding={branding} form={form} look={look} />
          {!form.doc_own && look.draft && (
            <p className="mt-3 rounded-lg border border-[color:var(--p-brand-line)] bg-[var(--p-brand-soft)] px-3 py-2 text-[12.5px] text-[color:var(--p-brand-soft-text)]">
              Con los colores que pusiste en Apariencia y aún no guardaste. Los documentos reales los llevarán cuando pulses «Guardar para todos» en Apariencia.
            </p>
          )}
          <p className="app-muted mt-3 text-[12.5px]">
            Con lo que está en pantalla, antes de guardar. Se aplica a los PDF (cotizaciones, contratos, órdenes, comprobantes, recibos, estados de cuenta, asientos y órdenes de compra), a los Excel exportados y a las plantillas de importación. El logo va también en el portal y en los correos, que llevan los colores de la apariencia.
          </p>
        </Card>
      </div>
      {previewUrl && (
        <Modal
          title="PDF de ejemplo"
          size="lg"
          onClose={closePreview}
          footer={
            <>
              <Btn variant="secondary" onClick={closePreview}>Cerrar</Btn>
              <a href={previewUrl} download="Ejemplo_documento.pdf" className={btnClass("primary")}>
                <FileDown size={16} />
                <span>Descargar PDF</span>
              </a>
            </>
          }
        >
          <iframe src={previewUrl} title="Vista previa del PDF de ejemplo" className="h-[70vh] w-full rounded-lg border border-[color:var(--app-border)] bg-[#fff]" />
        </Modal>
      )}
      {toasts}
    </Screen>
  );
}
