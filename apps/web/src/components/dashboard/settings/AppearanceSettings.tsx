"use client";

import { useEffect, useState, type CSSProperties, type FormEvent } from "react";
import { AlertTriangle, CheckCircle2, Lock, MonitorSmartphone, Moon, Palette, RotateCcw, Sun, Wand2 } from "lucide-react";
import { apiFetch } from "@/lib/api";
import { fieldErrors, firstError } from "@/lib/crm";
import {
  FONTS, PRESETS, brandingTrial, contrastReport, endBrandingTrial, fontStack, hostTrialBar, logoColors, setBranding, startBrandingTrial,
  subscribeToTrial, themeTokens, type Branding, type FontKey, type ThemeChoice,
} from "@/lib/branding";
import { Btn, Card, Chip, Field, FormGrid, INPUT, deniedText, type useToasts } from "@/components/ui/proto";
import { ColorField, HEX } from "@/components/dashboard/settings/brandingParts";

type Form = { primary_color: string; secondary_color: string; font: FontKey; default_theme: ThemeChoice };
/** Lo escrito en Apariencia sin guardar: Configuración lo conserva al cambiar de pestaña y Documentos lo usa en su vista previa. */
export type AppearanceDraft = Form;
type Toast = ReturnType<typeof useToasts>["toast"];

const FACTORY: Form = { primary_color: "#1B8FC9", secondary_color: "", font: "poppins", default_theme: "system" };

const toForm = (b: Branding): Form => ({
  primary_color: b.primary_color,
  secondary_color: b.secondary_color ?? "",
  font: (b.font ?? "poppins") as FontKey,
  default_theme: (b.default_theme ?? "system") as ThemeChoice,
});

const css = (rgb: [number, number, number]) => `rgb(${rgb.map(Math.round).join(" ")})`;

const THEMES: { key: ThemeChoice; label: string; icon: typeof Sun }[] = [
  { key: "system", label: "Según el equipo", icon: MonitorSmartphone },
  { key: "light", label: "Claro", icon: Sun },
  { key: "dark", label: "Oscuro", icon: Moon },
];

/** Un sistema en miniatura con estos colores, en claro u oscuro (no depende del tema de la página). */
function MiniSystem({ form, branding, mode }: { form: Form; branding: Branding; mode: "light" | "dark" }) {
  const primary = HEX.test(form.primary_color) ? form.primary_color : FACTORY.primary_color;
  const accent = HEX.test(form.secondary_color) ? form.secondary_color : null;
  const tokens = themeTokens(primary, accent, mode);
  const logo = branding.logo_dark ?? branding.logo;
  const initials = branding.name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0]).join("").toUpperCase();
  return (
    <div
      className="overflow-hidden rounded-lg border text-[11px]"
      style={{ ...tokens, borderColor: "var(--app-border)", fontFamily: `${fontStack(form.font)}, ui-sans-serif, system-ui, sans-serif` } as CSSProperties}
      aria-label={`Vista previa en modo ${mode === "light" ? "claro" : "oscuro"}`}
    >
      <div className="grid grid-cols-[104px_minmax(0,1fr)]" style={{ background: "var(--app-page)" }}>
        <div className="grid content-start gap-1 p-2 text-white" style={{ background: "var(--side-bg)" }}>
          <div className="mb-1.5 flex h-7 items-center">
            {logo ? (
              <span className={`grid h-7 max-w-full place-items-center rounded px-1 ${branding.logo_dark ? "" : "bg-[#fff]"}`}>
                {/* eslint-disable-next-line @next/next/no-img-element -- data URL del logo limpio. */}
                <img src={logo} alt="" className="max-h-5 max-w-[80px] object-contain" />
              </span>
            ) : <strong className="text-[12px]">{initials}</strong>}
          </div>
          {["Inicio", "Clientes", "Cotizaciones"].map((item, i) => (
            <span key={item} className="relative rounded px-2 py-1" style={i === 0 ? { background: "var(--side-active)", fontWeight: 600 } : { opacity: 0.85 }}>
              {i === 0 && <span className="absolute inset-y-0 left-0 w-[3px] rounded-r" style={{ background: "var(--side-indicator)" }} />}
              {item}
            </span>
          ))}
        </div>
        <div className="grid gap-2 p-2.5" style={{ color: "var(--app-text)" }}>
          <div className="rounded-md border p-2.5" style={{ background: "var(--app-surface)", borderColor: "var(--app-border)" }}>
            <strong className="block text-[12px]">Cotizaciones del mes</strong>
            <span className="mt-0.5 block" style={{ color: "var(--app-muted)" }}>Texto de ejemplo con la tipografía elegida.</span>
            <div className="mt-2 flex flex-wrap items-center gap-2">
              <span className="rounded px-2 py-1 font-semibold" style={{ background: "var(--p-accent)", color: "var(--p-on-accent)" }}>Botón</span>
              <span className="font-semibold underline" style={{ color: "var(--p-brand-text)" }}>Enlace</span>
              <span className="rounded-full px-2 py-0.5 font-semibold" style={{ background: "var(--p-brand-soft)", color: "var(--p-brand-soft-text)" }}>Insignia</span>
            </div>
            <div className="mt-2.5 flex h-10 items-end gap-1" aria-hidden="true">
              {[60, 85, 45, 70, 95, 55].map((h, i) => (
                <span key={i} className="w-2.5 rounded-t-sm" style={{ height: `${h}%`, background: i % 2 ? "var(--p-chart-2)" : "var(--p-chart-1)" }} />
              ))}
            </div>
          </div>
        </div>
      </div>
    </div>
  );
}

/** Configuración → Apariencia: temas, colores con su contraste, tipografía y modo (los logos e íconos tienen su pestaña). */
export function AppearanceSettings({
  branding, canManage, toast, onSaved, startFromLogo = false, draft: kept = null, onDraft,
}: {
  branding: Branding; canManage: boolean; toast: Toast; onSaved: (branding: Branding) => void;
  /** Borrador que quedó al salir de la pestaña: se retoma tal cual. */
  draft?: AppearanceDraft | null;
  onDraft?: (draft: AppearanceDraft | null) => void;
  /** Desde Marca («Usar los colores del logo»): abre con los colores del logo en el formulario, sin guardar. */
  startFromLogo?: boolean;
}) {
  const [form, setForm] = useState<Form>(() => {
    if (kept) return kept;
    const saved = toForm(branding);
    const logo = startFromLogo ? logoColors(branding.palette) : null;
    return logo ? { ...saved, primary_color: logo.primary, secondary_color: logo.accent } : saved;
  });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState<"save" | null>(null);
  const [trialOn, setTrialOn] = useState(() => Boolean(brandingTrial()));

  // Si la prueba se guarda o se descarta desde la barra, el formulario vuelve a lo guardado.
  useEffect(() => subscribeToTrial(() => setTrialOn(Boolean(brandingTrial()))), []);
  // Mientras esta pantalla está abierta, su barra fija reemplaza a la barra de prueba de arriba.
  useEffect(() => hostTrialBar(), []);
  // Al guardarse (aquí, desde la barra de prueba o en otra pestaña de Configuración), el formulario toma lo guardado;
  // subir o quitar una imagen no toca lo que se está editando.
  const savedKey = JSON.stringify(toForm(branding));
  const [syncedKey, setSyncedKey] = useState(savedKey);
  if (syncedKey !== savedKey) {
    setSyncedKey(savedKey);
    setForm(JSON.parse(savedKey) as Form);
  }

  const set = (patch: Partial<Form>) => setForm((current) => ({ ...current, ...patch }));
  const primaryOk = HEX.test(form.primary_color);
  const accentOk = !form.secondary_color || HEX.test(form.secondary_color);
  const formKey = JSON.stringify(form);
  const changed = formKey !== JSON.stringify(toForm(branding));
  // El borrador sube a Configuración: sigue ahí al volver y Documentos lo previsualiza.
  useEffect(() => { onDraft?.(changed ? (JSON.parse(formKey) as Form) : null); }, [formKey, changed, onDraft]);
  const preset = PRESETS.find((p) => p.primary.toUpperCase() === form.primary_color.toUpperCase() && (p.accent ?? "").toUpperCase() === form.secondary_color.toUpperCase());
  const rows = primaryOk && accentOk ? contrastReport(form.primary_color, form.secondary_color || null) : [];
  const draft = () => ({ primary_color: form.primary_color.toUpperCase(), secondary_color: form.secondary_color ? form.secondary_color.toUpperCase() : null, font: form.font, default_theme: form.default_theme });

  function fromLogo() {
    const logo = logoColors(branding.palette);
    if (logo) set({ primary_color: logo.primary, secondary_color: logo.accent });
  }

  async function save(event?: FormEvent) {
    event?.preventDefault();
    if (!primaryOk || !accentOk) return;
    setBusy("save");
    try {
      const data = await apiFetch<Branding>("/v1/branding/appearance", { method: "PUT", body: JSON.stringify(draft()) });
      setErrors({});
      if (brandingTrial()) endBrandingTrial(data);
      else setBranding(data);
      onSaved(data);
      toast("Apariencia guardada: ya la ven todos");
    } catch (err) {
      setErrors(fieldErrors(err));
      toast(firstError(err, "No se pudo guardar la apariencia."), "danger");
    } finally {
      setBusy(null);
    }
  }

  const readOnly = !canManage ? (
    <span title={deniedText("tenant.manage")}><Chip tone="neutral"><Lock size={11} className="mr-1" aria-hidden="true" />Solo lectura</Chip></span>
  ) : undefined;
  const disabled = !canManage || busy !== null;

  return (
    <div className="grid items-start gap-[18px] xl:grid-cols-[minmax(0,7fr)_minmax(0,5fr)]">
      <form onSubmit={save} className="min-w-0">
        <Card title="Temas listos" actions={readOnly}>
          <p className="app-muted mb-3 text-[12.5px]">Un clic llena los colores; se ven en la vista previa y se aplican a todos al guardar.</p>
          <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
            {PRESETS.map((p) => {
              const on = preset?.key === p.key;
              return (
                <button
                  key={p.key} type="button" disabled={disabled} aria-pressed={on}
                  onClick={() => set({ primary_color: p.primary, secondary_color: p.accent ?? "" })}
                  className={`flex cursor-pointer items-center gap-2 rounded-lg border px-2.5 py-2 text-left text-[12.5px] transition disabled:cursor-not-allowed disabled:opacity-60 ${on ? "border-[color:var(--p-brand)] bg-[var(--p-brand-soft)] font-semibold text-[color:var(--p-brand-soft-text)]" : "border-[color:var(--app-border)] bg-[var(--app-surface)] hover:bg-[var(--app-surface-muted)]"}`}
                >
                  <span className="flex shrink-0 overflow-hidden rounded-md border border-[rgb(0_0_0/0.08)]" aria-hidden="true">
                    <span className="h-6 w-4" style={{ background: p.primary }} />
                    <span className="h-6 w-2.5" style={{ background: p.accent ?? "#FFFFFF" }} />
                  </span>
                  <span className="min-w-0 truncate">{p.label}</span>
                </button>
              );
            })}
          </div>
          <div className="mt-3 flex flex-wrap gap-2">
            {branding.palette.length > 0 && (
              <Btn size="sm" variant="secondary" permission="tenant.manage" disabled={busy !== null} onClick={fromLogo}>
                <Wand2 size={14} />
                <span>Tomar colores del logo</span>
              </Btn>
            )}
            <Btn size="sm" variant="ghost" permission="tenant.manage" disabled={busy !== null} onClick={() => setForm(FACTORY)}>
              <RotateCcw size={14} />
              <span>Restablecer diseño de fábrica</span>
            </Btn>
          </div>
        </Card>

        <Card title="Colores" actions={readOnly}>
          <FormGrid>
            <ColorField
              label="Color principal" value={form.primary_color} palette={branding.palette} disabled={disabled} error={errors.primary_color}
              hint="Barra lateral, botones, enlaces y la pantalla de ingreso. En modo oscuro se aclara solo."
              onChange={(hex) => set({ primary_color: hex })}
            />
            <ColorField
              label="Color de acento" value={form.secondary_color} palette={branding.palette} optional disabled={disabled} error={errors.secondary_color}
              hint="Marca del menú activo, segunda serie de los gráficos, texto resaltado del ingreso y franja de los PDF."
              onChange={(hex) => set({ secondary_color: hex })}
            />
          </FormGrid>
          {rows.length > 0 && (
            <div className="mt-4 rounded-lg border border-[color:var(--app-border)] p-3">
              <strong className="app-text block text-[13px]">Contraste (accesibilidad AA)</strong>
              <span className="app-muted text-[12px]">Texto normal: 4.5 a 1. Títulos grandes, iconos y gráficos: 3 a 1. Lo que no llega, el sistema lo ajusta solo.</span>
              <ul className="mt-2.5 grid gap-2">
                {rows.map((row) => {
                  const ok = row.ratio >= row.min;
                  return (
                    <li key={row.key} className="flex flex-wrap items-center gap-2.5">
                      <span className="grid h-8 w-10 shrink-0 place-items-center rounded-md border border-[rgb(0_0_0/0.08)] text-[13px] font-bold" style={{ background: css(row.bg), color: css(row.fg) }} aria-hidden="true">Aa</span>
                      <span className="min-w-0 flex-1">
                        <span className="app-text block text-[12.5px] font-medium">{row.label}</span>
                        <span className="app-muted block text-[11.5px]">{row.hint}{row.used ? ` Se usa ${row.used}.` : ""}</span>
                      </span>
                      {/* El color va en el ícono (3 : 1 basta); el número, en el color del texto para leerse en los dos modos. */}
                      <span className="app-text inline-flex items-center gap-1 text-[12px] font-semibold">
                        {ok
                          ? <CheckCircle2 size={14} className="text-[color:var(--p-success-text)]" aria-label="Cumple" />
                          : <AlertTriangle size={14} className="text-[color:var(--p-warning-text)]" aria-label="Se ajusta solo" />}
                        {row.ratio.toFixed(1)} : 1 <span className="app-muted font-normal">(mín. {row.min})</span>
                      </span>
                      {row.suggest && canManage && (
                        <button
                          type="button" disabled={busy !== null}
                          onClick={() => row.suggest && set({ [row.suggest.field]: row.suggest.hex })}
                          className="inline-flex cursor-pointer items-center gap-1.5 rounded-md border border-[color:var(--app-border)] bg-[var(--app-surface)] px-2 py-1 text-[11.5px] font-medium hover:bg-[var(--app-surface-muted)]"
                        >
                          <span className="h-3 w-3 rounded-sm" style={{ background: row.suggest.hex }} aria-hidden="true" />
                          Usar {row.suggest.hex}
                        </button>
                      )}
                    </li>
                  );
                })}
              </ul>
            </div>
          )}
        </Card>

        <Card title="Tipografía y modo" actions={readOnly}>
          <FormGrid>
            <Field label="Tipografía" required hint="Vienen incluidas en el sistema: no se descargan de internet. Los PDF mantienen la suya.">
              <select className={INPUT} value={form.font} disabled={disabled} onChange={(e) => set({ font: e.target.value as FontKey })}>
                {FONTS.map((font) => <option key={font.key} value={font.key}>{font.label}</option>)}
              </select>
            </Field>
            <div className="flex min-w-0 flex-col gap-[5px]">
              <span className="app-text text-[12.5px] font-medium">Modo con el que abre</span>
              <div role="radiogroup" aria-label="Modo con el que abre" className="flex flex-wrap gap-1.5">
                {THEMES.map(({ key, label, icon: Icon }) => (
                  <button
                    key={key} type="button" role="radio" aria-checked={form.default_theme === key} disabled={disabled}
                    onClick={() => set({ default_theme: key })}
                    className={`inline-flex cursor-pointer items-center gap-1.5 rounded-lg border px-2.5 py-2 text-[12.5px] transition disabled:cursor-not-allowed disabled:opacity-60 ${form.default_theme === key ? "border-[color:var(--p-brand)] bg-[var(--p-brand-soft)] font-semibold text-[color:var(--p-brand-soft-text)]" : "border-[color:var(--app-border)] bg-[var(--app-surface)] hover:bg-[var(--app-surface-muted)]"}`}
                  >
                    <Icon size={14} aria-hidden="true" />
                    {label}
                  </button>
                ))}
              </div>
              <span className="app-muted text-[12px]">Cada persona puede cambiarlo con el botón de la barra superior; su elección se respeta.</span>
            </div>
          </FormGrid>
          <p className="mt-3 rounded-lg bg-[var(--app-surface-muted)] px-3 py-2 text-[14px]" style={{ fontFamily: `${fontStack(form.font)}, ui-sans-serif, system-ui, sans-serif` }}>
            Cotización COT-2026-0001 · Mantenimiento preventivo · S/ 896.80
          </p>

        </Card>

        {/* Fija al pie mientras se recorre el formulario: elegir un tema o un color no guarda, y el botón
            (a la derecha queda libre para el botón del asistente, que flota hasta xl)
            no debe quedar fuera de la vista (se pedía «lo cambié y sigue igual»). */}
        {canManage && (
          <div
            className={`sticky bottom-2 z-10 xl:pr-4 mt-[18px] flex flex-wrap items-center gap-x-3 gap-y-2 rounded-xl border py-2.5 pl-4 pr-16 shadow-[0_-6px_18px_rgb(0_0_0/0.08)] ${changed ? "border-[color:var(--app-border)] bg-[var(--p-warning-soft)]" : "border-[color:var(--app-border)] bg-[var(--app-surface)]"}`}
            role="status" aria-live="polite"
          >
            <span className="min-w-[200px] flex-1 text-[12.5px]">
              {changed ? (
                <><strong className="app-text">Cambios sin guardar.</strong> <span className="app-muted hidden sm:inline">Solo se ven en la vista previa; nadie más los ve hasta que pulses «Guardar para todos».</span></>
              ) : (
                <span className="app-muted">{trialOn ? "Prueba en curso: el sistema se ve así solo en esta pestaña; nadie más la ve." : "Sin cambios: esto es lo que ven todos."}</span>
              )}
            </span>
            <div className="flex flex-wrap justify-end gap-2">
              {/* Con cambios, vuelve el formulario a lo guardado; sin cambios y con una prueba en curso, la termina. */}
              <Btn
                size="sm" variant="secondary" disabled={busy !== null || (!changed && !trialOn)}
                onClick={() => {
                  if (changed) { setForm(toForm(branding)); setErrors({}); } else endBrandingTrial();
                }}
              >
                {changed ? "Descartar" : "Terminar la prueba"}
              </Btn>
              <Btn
                size="sm" variant="secondary" permission="tenant.manage" disabled={busy !== null || !primaryOk || !accentOk}
                title="Aplica esta apariencia en tu pestaña, sin guardarla, para recorrer el sistema"
                onClick={() => startBrandingTrial(branding, draft())}
              >
                <Palette size={15} />
                <span className="sm:hidden">{trialOn ? "Actualizar" : "Probar"}</span>
                <span className="hidden sm:inline">{trialOn ? "Actualizar la prueba" : "Probar en el sistema"}</span>
              </Btn>
              <Btn size="sm" type="submit" permission="tenant.manage" disabled={busy !== null || !primaryOk || !accentOk || (!changed && !trialOn)}>
                {busy === "save" ? "Guardando…" : "Guardar para todos"}
              </Btn>
            </div>
          </div>
        )}
      </form>

      <Card title="Vista previa">
        <div className="grid gap-3">
          <span className="app-muted text-[12px] font-semibold uppercase tracking-[.04em]">Modo claro</span>
          <MiniSystem form={form} branding={branding} mode="light" />
          <span className="app-muted text-[12px] font-semibold uppercase tracking-[.04em]">Modo oscuro</span>
          <MiniSystem form={form} branding={branding} mode="dark" />
          <p className="app-muted text-[12.5px]">
            Con los valores del formulario. Se aplican a todos al pulsar «Guardar para todos»; con «Probar en el sistema» los ves tú solo, en esta pestaña.
            Los correos y los PDF usan el color principal y el logo de forma automática.
          </p>
        </div>
      </Card>
    </div>
  );
}
