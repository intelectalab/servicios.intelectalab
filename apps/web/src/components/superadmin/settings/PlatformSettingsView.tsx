"use client";

import { useEffect, useState, type FormEvent } from "react";
import Link from "next/link";
import { ExternalLink, Globe, LifeBuoy, Mail, MessageSquare, Phone, Save } from "lucide-react";
import { ApiError, apiFetch } from "@/lib/api";
import { Btn, Card, Chip, Field, INPUT, LoadError, Notice, PageHead, Screen, useToasts } from "@/components/ui/proto";
import type { PlatformSettings, PlatformSupportSettings } from "@/types/platform";

export function PlatformSettingsView() {
  const { toast, toasts } = useToasts();
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const [errors, setErrors] = useState<Record<string, string>>({});
  // Sin canales guardados, las empresas no ven ningún dato de contacto.
  const [configured, setConfigured] = useState(false);

  const [form, setForm] = useState<PlatformSupportSettings>({ whatsapp: "", email: "", schedule: "" });

  useEffect(() => {
    let cancelled = false;
    apiFetch<PlatformSettings>("/v1/superadmin/settings")
      .then((data) => {
        if (!cancelled && data.support) {
          setForm({
            whatsapp: data.support.whatsapp ?? "",
            email: data.support.email ?? "",
            schedule: data.support.schedule ?? "",
          });
          setConfigured(true);
        }
      })
      .catch(() => {
        if (!cancelled) setError("No se pudo cargar la configuración de la plataforma.");
      })
      .finally(() => {
        if (!cancelled) setLoading(false);
      });

    return () => {
      cancelled = true;
    };
  }, []);

  async function handleSubmit(e: FormEvent) {
    e.preventDefault();
    setSaving(true);
    setErrors({});
    try {
      const res = await apiFetch<{ message: string; support: PlatformSupportSettings }>("/v1/superadmin/settings", {
        method: "PUT",
        body: JSON.stringify({ support: form }),
      });
      setForm(res.support);
      setConfigured(true);
      toast("Configuración de soporte guardada correctamente.", "success");
    } catch (err) {
      // El motivo de cada campo, junto a él (support.whatsapp → whatsapp).
      if (err instanceof ApiError && err.errors) {
        setErrors(Object.fromEntries(Object.entries(err.errors).map(([field, messages]) => [field.replace("support.", ""), messages[0]])));
      }
      toast(err instanceof ApiError ? err.message : "No se pudo guardar la configuración de la plataforma.", "danger");
    } finally {
      setSaving(false);
    }
  }

  if (loading) {
    return (
      <Screen>
        <PageHead title="Configuración de la plataforma" />
        <Card>
          <div className="h-48 animate-pulse rounded bg-[var(--app-surface-muted)]" aria-busy="true" />
        </Card>
      </Screen>
    );
  }

  if (error) {
    return (
      <Screen>
        <PageHead title="Configuración de la plataforma" />
        <Card>
          <LoadError text={error} onRetry={() => window.location.reload()} />
        </Card>
      </Screen>
    );
  }

  return (
    <Screen>
      <PageHead
        title="Configuración de la plataforma"
        sub="Administra los canales oficiales de contacto, soporte y cobranza compartidos por todas las empresas del SaaS."
      />

      <div className="mb-6">
        <Card title="Sitio Web Comercial y Landing Page">
          <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
            <div className="space-y-1">
              <p className="text-sm font-medium text-[var(--app-text)]">
                Editor visual y reordenamiento de bloques de la página de inicio
              </p>
              <p className="text-xs text-[var(--app-muted)]">
                Como Superadmin, puede reorganizar los bloques (módulos, planes, testimonios, etc.), ocultar o mostrar secciones y cambiar el tema en tiempo real.
              </p>
            </div>
            <a
              href={`${process.env.NEXT_PUBLIC_SITE_URL?.replace(/\/+$/, "") || "http://localhost:3000"}/?edit=1#editar`}
              target="_blank"
              rel="noopener noreferrer"
              className="inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-lg bg-[var(--app-brand)] text-white text-xs font-semibold hover:opacity-90 transition shrink-0"
            >
              <Globe size={15} />
              <span>Modificar Landing</span>
              <ExternalLink size={13} className="opacity-75" />
            </a>
          </div>
        </Card>
      </div>

      <form onSubmit={handleSubmit} className="grid grid-cols-1 gap-6 lg:grid-cols-12" noValidate>
        {/* Formulario de canales */}
        <div className="lg:col-span-7">
          <Card title="Canales oficiales de soporte y renovación">
            <p className="app-muted mb-4 text-xs leading-relaxed">
              Estos datos se muestran automáticamente en el ERP de cada cliente cuando consultan su plan,
              cuando reciben alertas preventivas de vencimiento o al solicitar extensiones de vigencia.
            </p>
            {!configured && (
              <Notice tone="warn">Aún no hay canales guardados: las empresas no ven ningún dato de contacto hasta que los guardes.</Notice>
            )}

            <div className="space-y-4">
              <Field
                label="WhatsApp oficial de soporte y pagos"
                required
                error={errors.whatsapp}
                hint="Incluye código de país. Ej: +51 987 654 321 o 51987654321."
              >
                <div className="relative">
                  <span className="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3 text-[color:var(--app-muted)]">
                    <Phone size={15} />
                  </span>
                  <input
                    type="text"
                    className={`${INPUT} pl-9`}
                    value={form.whatsapp}
                    onChange={(e) => setForm({ ...form, whatsapp: e.target.value })}
                    placeholder="+51 987 654 321"
                    required
                  />
                </div>
              </Field>

              <Field
                label="Correo electrónico de facturación y soporte"
                required
                error={errors.email}
                hint="Casilla donde los clientes pueden enviar consultas o adjuntar comprobantes."
              >
                <div className="relative">
                  <span className="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3 text-[color:var(--app-muted)]">
                    <Mail size={15} />
                  </span>
                  <input
                    type="email"
                    className={`${INPUT} pl-9`}
                    value={form.email}
                    onChange={(e) => setForm({ ...form, email: e.target.value })}
                    placeholder="soporte@tu-empresa.com"
                    required
                  />
                </div>
              </Field>

              <Field
                label="Horario de atención (opcional)"
                error={errors.schedule}
                hint="Informativo para que los clientes sepan cuándo recibirán respuesta inmediata."
              >
                <input
                  type="text"
                  className={INPUT}
                  value={form.schedule ?? ""}
                  onChange={(e) => setForm({ ...form, schedule: e.target.value })}
                  placeholder="Lunes a Viernes de 8:30 a 18:30"
                />
              </Field>

              <div className="pt-2">
                <Btn type="submit" disabled={saving}>
                  <Save size={15} />
                  <span>{saving ? "Guardando cambios…" : "Guardar configuración"}</span>
                </Btn>
              </div>
            </div>
          </Card>
        </div>

        {/* Vista previa en vivo */}
        <div className="lg:col-span-5">
          <Card title="Vista previa en tiempo real">
            <span className="app-muted block text-xs mb-3">
              Así es como tus clientes verán estas opciones en su pantalla de <strong>Mi perfil</strong>:
            </span>

            <div className="space-y-3 rounded-xl border border-[color:var(--app-border)] bg-[var(--app-surface-muted)] p-3.5 text-xs">
              <div className="flex items-center justify-between border-b border-[color:var(--app-border)] pb-2.5">
                <div>
                  <span className="app-muted block text-[10.5px] uppercase font-medium">Empresa ejemplo</span>
                  <span className="font-semibold text-xs">Tu Cliente SAC</span>
                </div>
                <Chip tone="success">Plan Activo</Chip>
              </div>

              <div className="rounded-lg border border-[color:var(--app-border)] bg-[var(--app-surface)] p-2.5">
                <div className="flex items-center gap-2">
                  <div className="flex h-7 w-7 items-center justify-center rounded-md bg-[var(--p-success-soft)] text-[color:var(--p-success-text)]">
                    <MessageSquare size={14} />
                  </div>
                  <div className="min-w-0 flex-1">
                    <strong className="block text-xs font-semibold">WhatsApp de Soporte</strong>
                    <span className="app-muted truncate block text-[11px]">{form.whatsapp || "Sin número"}</span>
                  </div>
                  <span className="text-[11px] font-medium text-[color:var(--p-brand-text)]">Chat →</span>
                </div>
              </div>

              <div className="rounded-lg border border-[color:var(--app-border)] bg-[var(--app-surface)] p-2.5">
                <div className="flex items-center gap-2">
                  <div className="flex h-7 w-7 items-center justify-center rounded-md bg-[var(--p-brand-soft)] text-[color:var(--p-brand-soft-text)]">
                    <Mail size={14} />
                  </div>
                  <div className="min-w-0 flex-1">
                    <strong className="block text-xs font-semibold">Correo de Facturación</strong>
                    <span className="app-muted truncate block text-[11px]">{form.email || "Sin correo"}</span>
                  </div>
                  <span className="text-[11px] font-medium text-[color:var(--p-brand-text)]">Correo →</span>
                </div>
              </div>

              {form.schedule && (
                <div className="text-[11px] text-[color:var(--app-muted)] flex items-center gap-1.5 pt-1">
                  <LifeBuoy size={13} />
                  <span>Horario: {form.schedule}</span>
                </div>
              )}
            </div>
          </Card>
        </div>
      </form>

      {toasts}
    </Screen>
  );
}
