"use client";

import { useRef, useState } from "react";
import { ImageUp, Trash2 } from "lucide-react";
import { apiFetch } from "@/lib/api";
import { firstError } from "@/lib/crm";
import { DEFAULT_PRIMARY, type Branding } from "@/lib/branding";
import { Btn, Field, INPUT } from "@/components/ui/proto";

export const HEX = /^#[0-9A-F]{6}$/i;

/** Muestra de color que se elige con un clic. */
function Swatch({ hex, selected, disabled, onPick }: { hex: string; selected: boolean; disabled: boolean; onPick: () => void }) {
  return (
    <button
      type="button"
      onClick={onPick}
      disabled={disabled}
      title={hex}
      aria-pressed={selected}
      aria-label={`Usar ${hex}`}
      className={`grid h-7 w-7 place-items-center rounded-md border-2 transition-transform disabled:cursor-not-allowed ${selected ? "scale-105 border-[color:var(--app-text)]" : "border-transparent hover:scale-105"}`}
      style={{ background: hex }}
    />
  );
}

/** Color con su selector y su código; las muestras del logo se eligen con un clic. */
export function ColorField({
  label, value, palette, optional, disabled, error, hint, onChange,
}: { label: string; value: string; palette: string[]; optional?: boolean; disabled: boolean; error?: string; hint?: string; onChange: (hex: string) => void }) {
  return (
    <Field label={label} error={error} hint={hint}>
      <div className="grid gap-2">
        <div className="flex items-center gap-2">
          <input
            type="color"
            aria-label={`${label}: selector`}
            value={HEX.test(value) ? value : DEFAULT_PRIMARY}
            disabled={disabled}
            onChange={(e) => onChange(e.target.value.toUpperCase())}
            className="h-10 w-12 cursor-pointer rounded-[9px] border border-[color:var(--p-field-border)] bg-[var(--app-surface)] p-1 disabled:cursor-not-allowed"
          />
          <input
            className={`${INPUT} max-w-[130px] font-mono uppercase`}
            value={value}
            maxLength={7}
            placeholder={optional ? "Sin color" : "#1B8FC9"}
            disabled={disabled}
            onChange={(e) => onChange(e.target.value.toUpperCase())}
            aria-label={`${label}: código`}
          />
          {optional && value && !disabled && (
            <button type="button" onClick={() => onChange("")} className="app-muted cursor-pointer text-xs underline-offset-2 hover:underline">Quitar</button>
          )}
        </div>
        {palette.length > 0 && (
          <div className="flex flex-wrap items-center gap-1.5">
            <small className="app-muted mr-1 text-xs">Del logo:</small>
            {palette.map((hex) => <Swatch key={hex} hex={hex} selected={hex === value} disabled={disabled} onPick={() => onChange(hex)} />)}
          </div>
        )}
      </div>
    </Field>
  );
}

/**
 * Una imagen de la apariencia (logo para fondo oscuro, ícono de la pestaña, fondo del ingreso):
 * su muestra, «Subir» y «Quitar». El servidor la vuelve a dibujar antes de guardarla.
 */
export function ImageSlot({
  kind, label, hint, src, maxMb, dark = false, wide = false, canManage, busy, setBusy, onSaved, toast,
}: {
  kind: "logo-dark" | "favicon" | "login-background";
  label: string;
  hint: string;
  src: string | null;
  maxMb: number;
  dark?: boolean;
  wide?: boolean;
  canManage: boolean;
  busy: boolean;
  setBusy: (busy: boolean) => void;
  onSaved: (branding: Branding, message: string) => void;
  toast: (text: string, tone?: "success" | "danger" | "warning") => void;
}) {
  const fileRef = useRef<HTMLInputElement>(null);
  const [working, setWorking] = useState<"up" | "remove" | null>(null);

  async function upload(file: File | undefined) {
    if (!file) return;
    if (file.size > maxMb * 1024 * 1024) {
      toast(`La imagen no puede pesar más de ${maxMb >= 1 ? `${maxMb} MB` : `${maxMb * 1024} KB`}.`, "danger");
      if (fileRef.current) fileRef.current.value = "";
      return;
    }
    setBusy(true);
    setWorking("up");
    try {
      const body = new FormData();
      body.append("image", file);
      onSaved(await apiFetch<Branding>(`/v1/branding/images/${kind}`, { method: "POST", body }), `${label}: guardado`);
    } catch (err) {
      toast(firstError(err, "No se pudo subir la imagen."), "danger");
    } finally {
      setBusy(false);
      setWorking(null);
      if (fileRef.current) fileRef.current.value = "";
    }
  }

  async function remove() {
    setBusy(true);
    setWorking("remove");
    try {
      onSaved(await apiFetch<Branding>(`/v1/branding/images/${kind}`, { method: "DELETE" }), `${label}: quitado`);
    } catch (err) {
      toast(firstError(err, "No se pudo quitar la imagen."), "danger");
    } finally {
      setBusy(false);
      setWorking(null);
    }
  }

  return (
    <div className="grid min-w-0 content-start gap-2">
      <strong className="app-text text-[13px] font-semibold">{label}</strong>
      <div
        className={`grid place-items-center overflow-hidden rounded-lg border border-dashed border-[color:var(--app-border)] p-2 ${wide ? "h-[96px] w-full max-w-[260px]" : "h-[72px] w-[72px]"}`}
        style={{ background: dark ? "#1D2733" : "repeating-conic-gradient(#e8edf2 0% 25%, #ffffff 0% 50%) 0 0 / 14px 14px" }}
      >
        {src ? (
          // Medidas fijas (no en %): dentro de la caja una altura en % no se aplica y un logo alto la desbordaba.
          // eslint-disable-next-line @next/next/no-img-element -- data URL de la imagen limpia.
          <img
            src={src} alt={label}
            className={kind === "login-background" ? "w-full rounded object-cover" : "object-contain"}
            style={kind === "login-background" ? { height: 78 } : { maxHeight: wide ? 78 : 54, maxWidth: wide ? "100%" : 54 }}
          />
        ) : (
          <span className={`text-center text-[11px] ${dark ? "text-[#C6D5DC]" : "app-muted"}`}>Sin imagen</span>
        )}
      </div>
      <p className="app-muted text-[12px]">{hint}</p>
      <div className="flex flex-wrap gap-2">
        {/* `relative`: el campo oculto se coloca respecto del botón y no agrega franjas a la página. */}
        <label className="relative">
          <input
            ref={fileRef} type="file" accept="image/png,image/jpeg,image/webp" className="sr-only"
            onChange={(e) => upload(e.target.files?.[0])} disabled={!canManage || busy}
          />
          <Btn size="sm" variant="secondary" permission="tenant.manage" disabled={busy} onClick={() => fileRef.current?.click()}>
            <ImageUp size={14} />
            <span>{working === "up" ? "Subiendo…" : src ? "Cambiar" : "Subir"}</span>
          </Btn>
        </label>
        {src && (
          <Btn size="sm" variant="danger-ghost" permission="tenant.manage" disabled={busy} onClick={remove}>
            <Trash2 size={14} />
            <span>{working === "remove" ? "Quitando…" : "Quitar"}</span>
          </Btn>
        )}
      </div>
    </div>
  );
}
