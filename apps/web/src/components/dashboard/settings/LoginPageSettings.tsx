"use client";

import { useCallback, useEffect, useMemo, useRef, useState, type FormEvent } from "react";
import { Copy, ExternalLink, Lock, Monitor, Plus, Smartphone } from "lucide-react";
import { LOGIN_CARD_ICONS, loginCardIcon } from "@/lib/login-cards";
import { apiFetch } from "@/lib/api";
import { fieldErrors, firstError } from "@/lib/crm";
import { setBranding, type Branding, type LoginBackground } from "@/lib/branding";
import type { LoginBrand } from "@/lib/login-brand";
import { Btn, Card, Chip, Field, FormGrid, INPUT, Notice, btnClass, deniedText, type useToasts } from "@/components/ui/proto";
import { HEX, ImageSlot } from "@/components/dashboard/settings/brandingParts";
import type { AppearanceDraft } from "@/components/dashboard/settings/AppearanceSettings";

type Toast = ReturnType<typeof useToasts>["toast"];

type Form = {
  login_slug: string;
  login_welcome: string;
  login_title: string;
  login_highlight: string;
  login_background: LoginBackground;
  login_panel_side: "left" | "right";
  login_notice: string;
  /** Fecha y hora local del equipo, como la da <input type="datetime-local">. */
  login_notice_until: string;
  /** Tarjetas informativas del panel (hasta 3); el texto vacío se guarda como nulo. */
  login_cards: { icon: string; title: string; text: string }[];
};

const MAX_CARDS = 3;

const BACKGROUNDS: { key: LoginBackground; label: string }[] = [
  { key: "lines", label: "Diagonales (el de siempre)" },
  { key: "grid", label: "Cuadrícula" },
  { key: "dots", label: "Puntos" },
  { key: "waves", label: "Ondas" },
  { key: "plain", label: "Liso (solo el color)" },
  { key: "image", label: "Imagen subida" },
];

/** ISO de la API → valor de un campo datetime-local (hora del equipo). */
function toLocalInput(iso: string | null): string {
  if (!iso) return "";
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return "";
  const pad = (n: number) => String(n).padStart(2, "0");
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

const toForm = (b: Branding): Form => ({
  login_slug: b.login_slug ?? "",
  login_welcome: b.login_welcome ?? "",
  login_title: b.login_title ?? "",
  login_highlight: b.login_highlight ?? "",
  login_background: b.login_background ?? "lines",
  login_panel_side: b.login_panel_side ?? "left",
  login_notice: b.login_notice ?? "",
  login_notice_until: toLocalInput(b.login_notice_until),
  login_cards: (b.login_cards ?? []).map((c) => ({ icon: c.icon, title: c.title, text: c.text ?? "" })),
});

/** Lo de Apariencia sin guardar que la vista previa puede usar (colores válidos, tipografía y modo). */
function usableAppearance(draft: AppearanceDraft | null) {
  if (!draft || !HEX.test(draft.primary_color) || (draft.secondary_color && !HEX.test(draft.secondary_color))) return null;
  return draft;
}

/** La marca que vería la pantalla de ingreso con lo que hay en el formulario y en Apariencia (aún sin guardar). */
function draftBrand(branding: Branding, form: Form, appearance: AppearanceDraft | null): LoginBrand {
  const look = usableAppearance(appearance);
  return {
    slug: form.login_slug || branding.login_slug || "empresa",
    name: branding.trade_name || branding.name,
    logo: branding.logo,
    logo_width: branding.logo_width,
    logo_height: branding.logo_height,
    logo_dark: branding.logo_dark,
    favicon: null,
    primary_color: look ? look.primary_color.toUpperCase() : branding.primary_color,
    accent_color: look ? (look.secondary_color ? look.secondary_color.toUpperCase() : null) : branding.secondary_color,
    font: look ? look.font : branding.font,
    default_theme: look ? look.default_theme : branding.default_theme,
    welcome: form.login_welcome.trim() || null,
    title: form.login_title.trim() || null,
    highlight: form.login_highlight.trim() || null,
    background: form.login_background === "image" && !branding.login_bg_image ? "lines" : form.login_background,
    background_image: branding.login_bg_image,
    panel_side: form.login_panel_side,
    cards: form.login_cards.filter((c) => c.title.trim()).map((c) => ({ icon: c.icon, title: c.title.trim(), text: c.text.trim() || null })),
    notice: form.login_notice.trim() || null,
  };
}

/**
 * La página de ingreso real, dibujada en un marco al ancho de una computadora o de un celular y
 * reducida para caber: así se ve tal como la verá cada persona. Recibe la marca por mensaje.
 */
function LivePreview({ brand }: { brand: LoginBrand }) {
  const [device, setDevice] = useState<"desktop" | "phone">("desktop");
  const frame = useRef<HTMLIFrameElement>(null);
  const box = useRef<HTMLDivElement>(null);
  const [boxWidth, setBoxWidth] = useState(360);
  const width = device === "desktop" ? 1280 : 390;
  const height = device === "desktop" ? 800 : 780;
  const scale = Math.min(1, boxWidth / width);

  const send = useCallback(() => {
    frame.current?.contentWindow?.postMessage({ type: "login-preview", brand }, window.location.origin);
  }, [brand]);

  useEffect(() => { send(); }, [send]);
  useEffect(() => {
    function onMessage(event: MessageEvent) {
      if (event.origin === window.location.origin && event.source === frame.current?.contentWindow && (event.data as { type?: string })?.type === "login-preview-ready") send();
    }
    window.addEventListener("message", onMessage);
    return () => window.removeEventListener("message", onMessage);
  }, [send]);
  useEffect(() => {
    const el = box.current;
    if (!el) return;
    const measure = () => setBoxWidth(el.clientWidth || 360);
    measure();
    const observer = typeof ResizeObserver !== "undefined" ? new ResizeObserver(measure) : null;
    observer?.observe(el);
    window.addEventListener("resize", measure);
    return () => { observer?.disconnect(); window.removeEventListener("resize", measure); };
  }, []);

  return (
    <div className="grid gap-2.5">
      <div className="flex items-center justify-between gap-2">
        <span className="app-muted inline-flex items-center gap-1.5 text-[12px] font-medium">
          <span className="h-2 w-2 rounded-full bg-[var(--p-success)]" aria-hidden="true" />
          Vista previa en tiempo real
        </span>
        <div role="radiogroup" aria-label="Tamaño de la vista previa" className="flex gap-1">
          {([["desktop", "Computadora", Monitor], ["phone", "Celular", Smartphone]] as const).map(([key, label, Icon]) => (
            <button
              key={key} type="button" role="radio" aria-checked={device === key} title={label} aria-label={label}
              onClick={() => setDevice(key)}
              className={`grid h-8 w-9 cursor-pointer place-items-center rounded-md border transition ${device === key ? "border-[color:var(--p-brand)] bg-[var(--p-brand-soft)] text-[color:var(--p-brand-soft-text)]" : "border-[color:var(--app-border)] bg-[var(--app-surface)] hover:bg-[var(--app-surface-muted)]"}`}
            >
              <Icon size={15} aria-hidden="true" />
            </button>
          ))}
        </div>
      </div>
      <div ref={box} className="w-full overflow-hidden rounded-lg border border-[color:var(--app-border)] bg-[var(--app-surface-muted)]">
        <div className="mx-auto" style={{ width: width * scale, height: height * scale }}>
          <iframe
            ref={frame}
            key={device}
            src="/login-preview"
            title="Vista previa de la página de ingreso"
            onLoad={send}
            className="origin-top-left border-0 bg-[#fff]"
            style={{ width, height, transform: `scale(${scale})` }}
            tabIndex={-1}
          />
        </div>
      </div>
    </div>
  );
}

/** Configuración → Página de ingreso: enlace propio, bienvenida, panel de presentación y aviso temporal. */
export function LoginPageSettings({
  branding, canManage, toast, onSaved, appearance = null, onOpenAppearance,
}: {
  branding: Branding; canManage: boolean; toast: Toast; onSaved: (branding: Branding) => void;
  /** Lo de Apariencia sin guardar: la vista previa lo muestra, como verán el ingreso al guardarlo. */
  appearance?: AppearanceDraft | null;
  onOpenAppearance?: () => void;
}) {
  const [form, setForm] = useState<Form>(() => toForm(branding));
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState<"save" | "image" | null>(null);

  // Lo guardado (aquí o al subir la imagen) vuelve al formulario solo en lo que cambió en el servidor.
  const savedKey = JSON.stringify(toForm(branding));
  const [syncedKey, setSyncedKey] = useState(savedKey);
  if (syncedKey !== savedKey) {
    // Solo lo que cambió en el servidor (p. ej. el fondo al subir o quitar la imagen); lo demás que se
    // está escribiendo sin guardar (tarjetas, textos, aviso) se conserva.
    const before = JSON.parse(syncedKey) as Form;
    const after = JSON.parse(savedKey) as Form;
    setSyncedKey(savedKey);
    setForm((current) => {
      const next = { ...current } as Record<keyof Form, unknown>;
      (Object.keys(after) as (keyof Form)[]).forEach((key) => {
        if (JSON.stringify(before[key]) !== JSON.stringify(after[key])) next[key] = after[key];
      });
      return next as Form;
    });
  }

  const set = (patch: Partial<Form>) => setForm((current) => ({ ...current, ...patch }));
  const setCard = (index: number, patch: Partial<Form["login_cards"][number]>) =>
    setForm((current) => ({ ...current, login_cards: current.login_cards.map((c, i) => (i === index ? { ...c, ...patch } : c)) }));
  const cardsIncomplete = form.login_cards.some((c) => !c.title.trim());
  const changed = JSON.stringify(form) !== savedKey;
  const subdomain = branding.subdomain ?? null;
  const loginLink = subdomain?.ready ? subdomain.url : branding.login_slug ? `${typeof window !== "undefined" ? window.location.origin : ""}/e/${branding.login_slug}` : "";
  const slugChanged = Boolean(branding.login_slug) && form.login_slug.trim().toLowerCase() !== branding.login_slug;
  const disabled = !canManage || busy !== null;
  const preview = useMemo(() => draftBrand(branding, form, appearance), [branding, form, appearance]);
  const appearanceDraft = usableAppearance(appearance) !== null;

  async function save(event: FormEvent) {
    event.preventDefault();
    setBusy("save");
    try {
      const until = form.login_notice.trim() && form.login_notice_until ? new Date(form.login_notice_until).toISOString() : null;
      const data = await apiFetch<Branding>("/v1/branding/login-page", {
        method: "PUT",
        body: JSON.stringify({
          login_slug: form.login_slug.trim().toLowerCase(),
          login_welcome: form.login_welcome,
          login_title: form.login_title,
          login_highlight: form.login_highlight,
          login_background: form.login_background,
          login_panel_side: form.login_panel_side,
          login_notice: form.login_notice,
          login_notice_until: until,
          login_cards: form.login_cards.map((c) => ({ icon: c.icon, title: c.title, text: c.text || null })),
        }),
      });
      setErrors({});
      setBranding(data);
      onSaved(data);
      toast("Página de ingreso guardada");
    } catch (err) {
      setErrors(fieldErrors(err));
      toast(firstError(err, "No se pudo guardar la página de ingreso."), "danger");
    } finally {
      setBusy(null);
    }
  }

  async function copyLink() {
    try {
      await navigator.clipboard.writeText(loginLink);
      toast("Enlace copiado");
    } catch {
      toast("No se pudo copiar: selecciónalo y cópialo a mano.", "warning");
    }
  }

  function imageSaved(data: Branding, message: string) {
    setBranding(data);
    onSaved(data);
    toast(message);
  }

  const readOnly = !canManage ? (
    <span title={deniedText("tenant.manage")}><Chip tone="neutral"><Lock size={11} className="mr-1" aria-hidden="true" />Solo lectura</Chip></span>
  ) : undefined;

  return (
    <div className="grid items-start gap-[18px] xl:grid-cols-[minmax(0,6fr)_minmax(0,6fr)]">
      <form onSubmit={save} className="min-w-0">
        <Card title="Enlace de ingreso" actions={readOnly}>
          <p className="app-muted mb-3 text-[12.5px]">
            Tu propio enlace para entrar al sistema, con tu logo, tus colores y tu panel de presentación. Compártelo con tu equipo y con tus clientes del portal.
          </p>
          {loginLink && (
            <div className="mb-3 flex flex-wrap items-center gap-2 rounded-lg border border-[color:var(--app-border)] bg-[var(--app-surface-muted)] px-3 py-2">
              <code className="min-w-0 flex-1 break-all text-[13px]">{loginLink}</code>
              <Btn type="button" size="sm" variant="secondary" onClick={copyLink}>
                <Copy size={14} />
                <span>Copiar</span>
              </Btn>
              <a href={loginLink} target="_blank" rel="noreferrer" className={btnClass("ghost", "sm")}>
                <ExternalLink size={14} />
                <span>Abrir</span>
              </a>
            </div>
          )}
          {subdomain && !subdomain.ready && (
            <div className="mb-3">
              <Notice>Tu dirección propia, {subdomain.url.replace(/^https?:\/\//, "")}, se está preparando. Mientras tanto usa este enlace.</Notice>
            </div>
          )}
          <FormGrid>
            <Field label="Nombre corto del enlace" required error={errors.login_slug} hint="De 3 a 40 letras minúsculas, números o guiones.">
              <input
                className={INPUT} value={form.login_slug} maxLength={40} disabled={disabled} autoComplete="off" spellCheck={false}
                onChange={(e) => set({ login_slug: e.target.value.toLowerCase().replace(/\s+/g, "-") })}
              />
            </Field>
          </FormGrid>
          {slugChanged && (
            <div className="mt-3">
              <Notice tone="warn">{subdomain
                ? `Tu dirección pasará a ser ${form.login_slug.trim() || "…"}.${subdomain.root}. En unos minutos la anterior dejará de abrir y todos tendrán que entrar por la nueva: avísales antes.`
                : "Al guardar, el enlace anterior dejará de funcionar: avisa a tu equipo del nuevo."}</Notice>
            </div>
          )}
        </Card>

        <Card title="Panel de presentación" actions={readOnly}>
          <FormGrid>
            <Field label="Título" error={errors.login_title} hint="Vacío: el nombre de la empresa. Hasta 80 caracteres.">
              <input className={INPUT} value={form.login_title} maxLength={80} disabled={disabled} placeholder={branding.trade_name || branding.name} onChange={(e) => set({ login_title: e.target.value })} />
            </Field>
            <Field label="Texto resaltado" error={errors.login_highlight} hint="Sigue al título, en el color de acento (se aclara solo si no se lee). Opcional.">
              <input className={INPUT} value={form.login_highlight} maxLength={80} disabled={disabled} placeholder="con orden y a tiempo." onChange={(e) => set({ login_highlight: e.target.value })} />
            </Field>
            <Field label="Texto de bienvenida" span={3} error={errors.login_welcome} hint="Va debajo del título. Opcional, hasta 240 caracteres.">
              <textarea
                className={INPUT} rows={2} value={form.login_welcome} maxLength={240} disabled={disabled}
                placeholder="Ingresa con tu usuario para continuar."
                onChange={(e) => set({ login_welcome: e.target.value })}
              />
            </Field>
          </FormGrid>

          <div className="mt-5">
            <div className="mb-2 flex flex-wrap items-baseline justify-between gap-2">
              <span className="app-muted text-[12px] font-semibold">Tarjetas informativas (hasta {MAX_CARDS})</span>
              <span className="app-muted text-[12px]">Debajo de la bienvenida, en computadora. Opcionales.</span>
            </div>
            {errors.login_cards && <p className="mb-2 text-xs text-[color:var(--p-danger-text)]">{errors.login_cards}</p>}
            <div className="grid gap-3">
              {form.login_cards.map((card, i) => {
                const Icon = loginCardIcon(card.icon);
                const cardError = errors[`login_cards.${i}.title`] || errors[`login_cards.${i}.icon`] || errors[`login_cards.${i}.text`] || errors[`login_cards.${i}`];
                return (
                  <div key={i} className="grid min-w-0 gap-2 rounded-xl border border-[color:var(--app-border)] p-3 sm:grid-cols-[minmax(0,220px)_minmax(0,1fr)]">
                    <div className="flex min-w-0 items-center gap-2">
                      <span className="grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-[var(--p-brand-soft)] text-[color:var(--p-brand-soft-text)]" aria-hidden="true">
                        <Icon size={18} />
                      </span>
                      <select
                        className={`${INPUT} min-w-0 flex-1`} value={card.icon} disabled={disabled} aria-label={`Ícono de la tarjeta ${i + 1}`}
                        onChange={(e) => setCard(i, { icon: e.target.value })}
                      >
                        {LOGIN_CARD_ICONS.map((o) => <option key={o.key} value={o.key}>{o.label}</option>)}
                      </select>
                    </div>
                    <input
                      className={INPUT} value={card.title} maxLength={40} disabled={disabled} placeholder="Título" aria-label={`Título de la tarjeta ${i + 1}`}
                      onChange={(e) => setCard(i, { title: e.target.value })}
                    />
                    <textarea
                      className={`${INPUT} sm:col-span-2`} rows={2} value={card.text} maxLength={120} disabled={disabled} placeholder="Texto corto (opcional)" aria-label={`Texto de la tarjeta ${i + 1}`}
                      onChange={(e) => setCard(i, { text: e.target.value })}
                    />
                    <div className="flex flex-wrap items-center justify-between gap-2 sm:col-span-2">
                    {cardError
                      ? <small className="text-xs text-[color:var(--p-danger-text)]">{cardError}</small>
                      : !card.title.trim() ? <small className="app-muted text-xs">Falta el título.</small> : <span />}
                    <button
                      type="button" disabled={disabled}
                      className="w-fit cursor-pointer text-[12.5px] font-medium text-[color:var(--p-danger-text)] hover:underline disabled:cursor-not-allowed disabled:opacity-60"
                      onClick={() => set({ login_cards: form.login_cards.filter((_, j) => j !== i) })}
                    >
                      Quitar tarjeta
                    </button>
                    </div>
                  </div>
                );
              })}
              {form.login_cards.length < MAX_CARDS && (
                <button
                  type="button" disabled={disabled}
                  className="grid min-h-[52px] cursor-pointer place-items-center rounded-xl border border-dashed border-[color:var(--app-border)] text-[13px] font-medium text-[color:var(--p-brand-text)] hover:bg-[var(--app-surface-muted)] disabled:cursor-not-allowed disabled:opacity-60"
                  onClick={() => set({ login_cards: [...form.login_cards, { icon: LOGIN_CARD_ICONS[form.login_cards.length]?.key ?? "sparkles", title: "", text: "" }] })}
                >
                  <span className="inline-flex items-center gap-1.5"><Plus size={15} aria-hidden="true" />Agregar tarjeta</span>
                </button>
              )}
            </div>
          </div>

          <div className="mt-5">
          <FormGrid>
            <Field label="Fondo del panel" required error={errors.login_background} hint="Los patrones vienen incluidos. Con imagen, se le pone encima el color principal para que el texto se lea.">
              <select className={INPUT} value={form.login_background} disabled={disabled} onChange={(e) => set({ login_background: e.target.value as LoginBackground })}>
                {BACKGROUNDS.map((b) => <option key={b.key} value={b.key} disabled={b.key === "image" && !branding.login_has_image}>{b.label}{b.key === "image" && !branding.login_has_image ? " (sube una primero)" : ""}</option>)}
              </select>
            </Field>
            <Field label="Posición del panel" required error={errors.login_panel_side} hint="En el celular el panel va arriba, como franja.">
              <select className={INPUT} value={form.login_panel_side} disabled={disabled} onChange={(e) => set({ login_panel_side: e.target.value as "left" | "right" })}>
                <option value="left">A la izquierda</option>
                <option value="right">A la derecha</option>
              </select>
            </Field>
          </FormGrid>
          </div>
          <div className="mt-4">
            <ImageSlot
              kind="login-background" label="Imagen de fondo" wide src={branding.login_bg_image} maxMb={4}
              hint="Opcional. Una foto horizontal (se reduce a 1600 × 1000 y se guarda sin sus datos ocultos). PNG, JPG o WEBP, hasta 4 MB. Al subirla, el fondo pasa a ser la imagen."
              canManage={canManage} busy={busy !== null} setBusy={(on) => setBusy(on ? "image" : null)} onSaved={imageSaved} toast={toast}
            />
          </div>
        </Card>

        <Card title="Aviso temporal" actions={readOnly}>
          <FormGrid>
            <Field label="Mensaje" error={errors.login_notice} hint="Por ejemplo: Mantenimiento programado el sábado de 8:00 a 12:00. Vacío: no se muestra.">
              <textarea className={INPUT} rows={2} value={form.login_notice} maxLength={240} disabled={disabled} onChange={(e) => set({ login_notice: e.target.value })} />
            </Field>
            <Field label="Se muestra hasta" error={errors.login_notice_until} hint="Hora de este equipo. Al llegar, deja de mostrarse solo. Vacío: hasta que lo borres.">
              <input type="datetime-local" className={INPUT} value={form.login_notice_until} disabled={disabled || !form.login_notice.trim()} onChange={(e) => set({ login_notice_until: e.target.value })} />
            </Field>
          </FormGrid>
          <div className="mt-4 flex flex-wrap justify-end gap-2">
            <Btn variant="secondary" disabled={busy !== null || !canManage || !changed} onClick={() => { setForm(toForm(branding)); setErrors({}); }}>Descartar cambios</Btn>
            <Btn type="submit" permission="tenant.manage" disabled={busy !== null || form.login_slug.trim().length < 3 || !changed || cardsIncomplete}>
              {busy === "save" ? "Guardando…" : "Guardar"}
            </Btn>
          </div>
        </Card>
      </form>

      <Card title="Así se verá">
        <LivePreview brand={preview} />
        <p className="app-muted mt-3 text-[12.5px]">
          Con lo que hay en el formulario, aún sin guardar. El logo sale de «Logos e íconos»; los colores, la tipografía y el modo, de «Apariencia».
        </p>
        {appearanceDraft && (
          <p className="mt-3 rounded-lg border border-[color:var(--p-brand-line)] bg-[var(--p-brand-soft)] px-3 py-2 text-[12.5px] text-[color:var(--p-brand-soft-text)]">
            Con los colores y la tipografía que pusiste en Apariencia y aún no guardaste. La página real los lleva cuando pulses «Guardar para todos» en Apariencia.
            {onOpenAppearance && (
              <button type="button" className="ml-1 cursor-pointer font-medium underline" onClick={onOpenAppearance}>Volver a Apariencia</button>
            )}
          </p>
        )}
      </Card>
    </div>
  );
}
