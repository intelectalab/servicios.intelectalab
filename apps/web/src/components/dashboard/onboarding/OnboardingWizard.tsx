"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import {
  ArrowLeft,
  ArrowRight,
  Briefcase,
  Building2,
  Check,
  CheckCircle2,
  Code2,
  Download,
  FileText,
  Landmark,
  Layers,
  MapPin,
  Plus,
  Receipt,
  ShieldAlert,
  ShieldCheck,
  Sparkles,
  Users,
  Wrench,
} from "lucide-react";
import { apiFetch } from "@/lib/api";
import { firstError } from "@/lib/crm";
import type { FiscalSettings } from "@/types/finance";
import { useAccess } from "@/lib/access-context";
import { Btn, Card, Field, INPUT, LoadError, PageHead, Screen, useToasts } from "@/components/ui/proto";

type OnboardingStatus = {
  completed: boolean;
  current_step: number;
  completed_steps: number[];
  industry: string | null;
  completed_at: string | null;
  dismissed: boolean;
  tenant_info: {
    name: string;
    trade_name: string;
    legal_name: string | null;
    ruc: string | null;
    currency: string;
    timezone: string;
  };
  stats: {
    branches_count: number;
    users_count: number;
    services_count: number;
    bank_accounts_count: number;
    has_series: boolean;
  };
};

type IndustryTemplate = {
  id: string;
  name: string;
  icon: string;
  description: string;
  category: string;
  services: Array<{
    code: string;
    name: string;
    description: string;
    unit: string;
    billing_mode: "ONE_TIME" | "RECURRING" | "PER_EVENT";
    frequency?: string | null;
    price: number;
  }>;
};

const INDUSTRY_ICONS: Record<string, typeof Wrench> = {
  Wrench,
  Code2,
  Briefcase,
  ShieldCheck,
  Sparkles,
};

const STEPS = [
  { id: 1, label: "Empresa y marca", icon: Building2 },
  { id: 2, label: "Sedes", icon: MapPin },
  { id: 3, label: "Usuarios y equipo", icon: Users },
  { id: 4, label: "Catálogo por rubro", icon: Layers },
  { id: 5, label: "Series y OSE", icon: Receipt },
  { id: 6, label: "Cuentas bancarias", icon: Landmark },
  { id: 7, label: "Resumen y comenzar", icon: CheckCircle2 },
];

export default function OnboardingWizard() {
  const router = useRouter();
  const { can, loading: accessLoading } = useAccess();
  const { toast, toasts } = useToasts();

  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [status, setStatus] = useState<OnboardingStatus | null>(null);
  const [activeStep, setActiveStep] = useState(1);
  const [busy, setBusy] = useState(false);

  // Step 1: Identidad
  const [tradeName, setTradeName] = useState("");

  // Step 2: Sedes
  const [branches, setBranches] = useState<Array<{ id: string; name: string }>>([]);
  const [newBranchName, setNewBranchName] = useState("");

  // Step 3: Usuarios
  const [userCount, setUserCount] = useState(1);

  // Step 4: Rubros y plantillas
  const [templates, setTemplates] = useState<IndustryTemplate[]>([]);
  const [selectedIndustry, setSelectedIndustry] = useState<string>("mantenimiento");
  const [selectedServices, setSelectedServices] = useState<Record<string, boolean>>({});
  const [servicePrices, setServicePrices] = useState<Record<string, number>>({});
  const [importedIndustries, setImportedIndustries] = useState<string[]>([]);

  // Step 5: Series
  const [seriesInvoice, setSeriesInvoice] = useState("F001");
  const [seriesReceipt, setSeriesReceipt] = useState("B001");

  // Step 6: Cuentas bancarias
  const [bankAccounts, setBankAccounts] = useState<Array<{ id: string; name: string; bank_name?: string; account_number?: string }>>([]);
  const [newAccountName, setNewAccountName] = useState("");
  const [newBankName, setNewBankName] = useState("Banco de Crédito BCP");
  const [newAccountNumber, setNewAccountNumber] = useState("");
  const [newAccountCurrency, setNewAccountCurrency] = useState("PEN");

  const canManage = !accessLoading && can("tenant.manage");

  useEffect(() => {
    if (accessLoading) return;
    async function start() {
      if (!canManage) {
        setLoading(false);
        return;
      }
      await loadInitialData();
    }
    void start();
    // loadInitialData solo lee estado propio: se carga al resolver los permisos.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [accessLoading, canManage]);

  async function loadInitialData() {
    setLoading(true);
    setError("");
    try {
      const [statusRes, templatesRes] = await Promise.all([
        apiFetch<OnboardingStatus>("/v1/onboarding/status"),
        apiFetch<IndustryTemplate[]>("/v1/onboarding/templates"),
      ]);

      setStatus(statusRes);
      setTradeName(statusRes.tenant_info.trade_name || statusRes.tenant_info.name);
      setActiveStep(statusRes.current_step || 1);
      if (statusRes.industry) {
        setSelectedIndustry(statusRes.industry);
      }

      setTemplates(templatesRes);

      // Preselect all services for active industry template
      const currentTpl = templatesRes.find((t) => t.id === (statusRes.industry || "mantenimiento")) || templatesRes[0];
      if (currentTpl) {
        const initChecks: Record<string, boolean> = {};
        const initPrices: Record<string, number> = {};
        currentTpl.services.forEach((s) => {
          initChecks[s.code] = true;
          initPrices[s.code] = s.price;
        });
        setSelectedServices(initChecks);
        setServicePrices(initPrices);
      }

      // Load sub-resources asynchronously
      fetchBranches();
      fetchUsers();
      fetchBankAccounts();
    } catch {
      setError("No se pudo cargar la información de la puesta en marcha.");
    } finally {
      setLoading(false);
    }
  }

  async function fetchBranches() {
    try {
      const res = await apiFetch<{ branches: Array<{ id: string; name: string }> }>("/v1/org-units");
      setBranches(res.branches || []);
    } catch {
      // Ignorar fallo secundario
    }
  }

  async function fetchUsers() {
    try {
      const res = await apiFetch<{ users: Array<{ id: string }> }>("/v1/users");
      setUserCount(res.users?.length || 1);
    } catch {
      // Ignorar fallo secundario
    }
  }

  async function fetchBankAccounts() {
    try {
      const res = await apiFetch<{ data: Array<{ id: string; name: string; bank_name?: string; account_number?: string }> }>("/v1/bank-accounts");
      setBankAccounts(res.data || []);
    } catch {
      // Ignorar fallo secundario
    }
  }

  function handleSelectIndustry(industryId: string) {
    setSelectedIndustry(industryId);
    const tpl = templates.find((t) => t.id === industryId);
    if (!tpl) return;

    const checks: Record<string, boolean> = {};
    const prices: Record<string, number> = {};
    tpl.services.forEach((s) => {
      checks[s.code] = true;
      prices[s.code] = s.price;
    });
    setSelectedServices(checks);
    setServicePrices(prices);
  }

  async function saveProgress(stepToMarkCompleted?: number, nextStep?: number) {
    if (!status) return;
    const completedSteps = status.completed_steps ? [...status.completed_steps] : [];
    if (stepToMarkCompleted && !completedSteps.includes(stepToMarkCompleted)) {
      completedSteps.push(stepToMarkCompleted);
    }

    const targetStep = nextStep ?? (stepToMarkCompleted ? Math.min(stepToMarkCompleted + 1, 7) : activeStep);

    try {
      const updated = await apiFetch<OnboardingStatus>("/v1/onboarding/progress", {
        method: "PUT",
        body: JSON.stringify({
          current_step: targetStep,
          completed_steps: completedSteps,
          industry: selectedIndustry,
        }),
      });
      setStatus(updated);
      setActiveStep(targetStep);
    } catch {
      // Continuar en el cliente aunque la actualización de progreso falle
      setActiveStep(targetStep);
    }
  }

  // Acciones por paso
  async function submitStep1() {
    setBusy(true);
    try {
      if (tradeName.trim()) {
        await apiFetch("/v1/tenant/identity", {
          method: "PUT",
          body: JSON.stringify({ trade_name: tradeName.trim() }),
        });
      }
      toast("Datos de la empresa guardados.", "success");
      await saveProgress(1, 2);
    } catch {
      toast("No se pudo actualizar el nombre comercial.", "danger");
    } finally {
      setBusy(false);
    }
  }

  async function submitAddBranch() {
    if (!newBranchName.trim()) return;
    setBusy(true);
    try {
      await apiFetch("/v1/org-units/branches", {
        method: "POST",
        body: JSON.stringify({ name: newBranchName.trim() }),
      });
      setNewBranchName("");
      toast("Sede añadida con éxito.", "success");
      fetchBranches();
    } catch {
      toast("No se pudo registrar la sede.", "danger");
    } finally {
      setBusy(false);
    }
  }

  async function submitStep2() {
    await saveProgress(2, 3);
  }

  async function submitStep3() {
    await saveProgress(3, 4);
  }

  async function submitApplyTemplates() {
    const tpl = templates.find((t) => t.id === selectedIndustry);
    if (!tpl) return;

    const toImport = tpl.services.filter((s) => selectedServices[s.code]);
    if (toImport.length === 0) {
      toast("Selecciona al menos un servicio para importar.", "warning");
      return;
    }

    setBusy(true);
    try {
      const payload = {
        industry: selectedIndustry,
        services: toImport.map((s) => ({
          code: s.code,
          name: s.name,
          category: tpl.category,
          unit: s.unit,
          billing_mode: s.billing_mode,
          price: Number(servicePrices[s.code] ?? s.price),
          description: s.description,
          frequency: s.frequency ?? null,
        })),
      };

      const res = await apiFetch<{ imported_count: number; skipped?: string[] }>("/v1/onboarding/templates/apply", {
        method: "POST",
        body: JSON.stringify(payload),
      });

      const skipped = res.skipped?.length ?? 0;
      toast(res.imported_count
        ? `Se importaron ${res.imported_count} servicios al catálogo de ${tpl.name}.${skipped ? ` ${skipped} ya estaban.` : ""}`
        : "Esos servicios ya estaban en tu catálogo.", "success");
      setImportedIndustries((prev) => [...prev, selectedIndustry]);
      await saveProgress(4, 5);
    } catch (err) {
      toast(firstError(err, "No se pudieron importar los servicios de la plantilla."), "danger");
    } finally {
      setBusy(false);
    }
  }

  async function submitStep5() {
    setBusy(true);
    try {
      // La API pide todas las series (y las de contingencia): se conservan las que ya tiene la
      // empresa y solo cambian la de facturas y la de boletas.
      const current = await apiFetch<FiscalSettings>("/v1/fiscal/settings");
      await apiFetch("/v1/fiscal/series", {
        method: "PUT",
        body: JSON.stringify({
          series: {
            ...Object.fromEntries(current.series.map((row) => [row.key, row.series])),
            INVOICE: seriesInvoice.trim().toUpperCase(),
            RECEIPT: seriesReceipt.trim().toUpperCase(),
          },
          contingency_series: Object.fromEntries(current.series.flatMap((row) => (row.contingency_series ? [[row.key, row.contingency_series]] : []))),
        }),
      });
      toast("Series de comprobantes guardadas.", "success");
      await saveProgress(5, 6);
    } catch (err) {
      // No se marca el paso como hecho si las series no se guardaron.
      toast(firstError(err, "No se pudieron guardar las series."), "danger");
    } finally {
      setBusy(false);
    }
  }

  async function submitAddBankAccount() {
    if (!newAccountName.trim() || !newAccountNumber.trim()) {
      toast("Indica el nombre descriptivo y número de la cuenta bancaria.", "warning");
      return;
    }
    setBusy(true);
    try {
      await apiFetch("/v1/bank-accounts", {
        method: "POST",
        body: JSON.stringify({
          account_type: "BANK",
          name: newAccountName.trim(),
          bank_name: newBankName,
          account_number: newAccountNumber.trim(),
          currency: newAccountCurrency,
          status: "ACTIVE",
        }),
      });
      setNewAccountName("");
      setNewAccountNumber("");
      toast("Cuenta bancaria registrada.", "success");
      fetchBankAccounts();
    } catch {
      toast("No se pudo registrar la cuenta bancaria.", "danger");
    } finally {
      setBusy(false);
    }
  }

  async function submitStep6() {
    await saveProgress(6, 7);
  }

  async function finishOnboarding() {
    setBusy(true);
    try {
      await apiFetch("/v1/onboarding/progress", {
        method: "PUT",
        body: JSON.stringify({
          completed: true,
          current_step: 7,
          completed_steps: [1, 2, 3, 4, 5, 6, 7],
        }),
      });
      toast("¡Puesta en marcha finalizada con éxito! Bienvenido a tu panel de control.", "success");
      router.push("/dashboard");
    } catch {
      toast("No se pudo completar el asistente.", "danger");
    } finally {
      setBusy(false);
    }
  }

  if (accessLoading || loading) {
    return (
      <Screen>
        <PageHead title="Puesta en marcha" sub="Cargando configuración inicial..." showTitle />
        <div className="flex min-h-[300px] items-center justify-center">
          <p className="app-muted text-[14px]">Cargando asistente de bienvenida...</p>
        </div>
      </Screen>
    );
  }

  if (!canManage) {
    return (
      <Screen>
        <PageHead title="Puesta en marcha" sub="Acceso restringido" showTitle />
        <Card>
          <div className="flex flex-col items-center gap-3 py-8 text-center">
            <ShieldAlert size={36} className="text-[color:var(--p-warning-text)]" />
            <h3 className="text-[17px] font-semibold">Permiso requerido</h3>
            <p className="app-muted max-w-md text-[13.5px]">
              El asistente de puesta en marcha solo está disponible para usuarios con permisos de administración
              de la empresa (<code className="rounded bg-[var(--app-surface-muted)] px-1 py-0.5">tenant.manage</code>).
            </p>
            <Link href="/dashboard" className="mt-2 text-[13px] font-medium text-[color:var(--p-brand)] hover:underline">
              Ir al Panel de control
            </Link>
          </div>
        </Card>
      </Screen>
    );
  }

  if (error || !status) {
    return (
      <Screen>
        <PageHead title="Puesta en marcha" sub="Asistente de configuración" showTitle />
        <LoadError text={error || "Ocurrió un error inesperado."} onRetry={loadInitialData} />
      </Screen>
    );
  }

  const currentTemplate = templates.find((t) => t.id === selectedIndustry) || templates[0];

  return (
    <Screen>
      <PageHead
        title="Asistente de puesta en marcha"
        sub="Guía paso a paso para configurar tu empresa y empezar a facturar y operar de inmediato."
        showTitle
      />
      {/* Barra de progreso de pasos */}
      <div className="mb-6 overflow-x-auto pb-2">
        <div className="flex min-w-[720px] items-center justify-between gap-1 border-b border-[color:var(--app-border)] pb-4">
          {STEPS.map((step, idx) => {
            const Icon = step.icon;
            const isCompleted = status.completed_steps?.includes(step.id);
            const isCurrent = activeStep === step.id;

            return (
              <button
                key={step.id}
                type="button"
                onClick={() => setActiveStep(step.id)}
                className={`flex flex-1 items-center gap-2 rounded-lg px-2.5 py-2 text-left transition-colors ${
                  isCurrent
                    ? "bg-[var(--p-brand-soft)] text-[color:var(--p-brand)] font-semibold shadow-sm"
                    : isCompleted
                    ? "text-[color:var(--p-success-text)] hover:bg-[var(--app-surface-muted)]"
                    : "app-muted hover:bg-[var(--app-surface-muted)]"
                }`}
              >
                <span
                  className={`grid h-7 w-7 shrink-0 place-items-center rounded-full text-[12px] font-bold ${
                    isCurrent
                      ? "bg-[var(--p-brand)] text-white"
                      : isCompleted
                      ? "bg-[var(--p-success)] text-white"
                      : "bg-[var(--app-surface-muted)] text-[color:var(--app-muted)]"
                  }`}
                >
                  {isCompleted ? <Check size={14} /> : step.id}
                </span>
                <span className="min-w-0 text-[12.5px] leading-tight">
                  <span className="block truncate">{step.label}</span>
                </span>
                {idx < STEPS.length - 1 && (
                  <span className="ml-auto text-[11px] text-[color:var(--app-muted)] opacity-40">›</span>
                )}
              </button>
            );
          })}
        </div>
      </div>

      {/* Contenido del paso actual */}
      <div className="grid gap-6">
        {/* PASO 1: Empresa y marca */}
        {activeStep === 1 && (
          <Card
            title={
              <span className="flex items-center gap-2">
                <Building2 size={19} className="text-[color:var(--p-brand)]" />
                Paso 1: Datos de la empresa e identidad
              </span>
            }
          >
            <div className="grid max-w-2xl gap-4">
              <p className="app-muted text-[13px]">
                Verifica los datos fiscales con los que tu empresa emite comprobantes electrónicos en SUNAT.
                Puedes personalizar el nombre comercial con el que clientes y usuarios verán tu sistema.
              </p>

              <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <Field label="Razón social (Fiscal)">
                  <input
                    className={INPUT}
                    value={status.tenant_info.legal_name || status.tenant_info.name}
                    disabled
                    title="Fijado por la plataforma al registrar la empresa"
                  />
                </Field>
                <Field label="RUC de la empresa">
                  <input
                    className={INPUT}
                    value={status.tenant_info.ruc || "No registrado"}
                    disabled
                    title="RUC fiscal emisor"
                  />
                </Field>
              </div>

              <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <Field label="Nombre comercial (Visible en pantallas y correos)" required>
                  <input
                    className={INPUT}
                    value={tradeName}
                    onChange={(e) => setTradeName(e.target.value)}
                    placeholder="Ej.: Creativas Digital SAC"
                  />
                </Field>
                <Field label="Moneda principal">
                  <input
                    className={INPUT}
                    value={`${status.tenant_info.currency} (Soles de Perú)`}
                    disabled
                  />
                </Field>
              </div>

              <div className="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-[color:var(--app-border)] pt-4">
                <button
                  type="button"
                  onClick={() => saveProgress(undefined, 2)}
                  className="text-[13px] text-[color:var(--app-muted)] hover:underline"
                >
                  Omitir este paso por ahora
                </button>
                <Btn variant="primary" disabled={busy} onClick={submitStep1}>
                  Guardar y continuar <ArrowRight size={15} className="ml-1" />
                </Btn>
              </div>
            </div>
          </Card>
        )}

        {/* PASO 2: Sedes */}
        {activeStep === 2 && (
          <Card
            title={
              <span className="flex items-center gap-2">
                <MapPin size={19} className="text-[color:var(--p-brand)]" />
                Paso 2: Sedes de operación
              </span>
            }
          >
            <div className="grid max-w-2xl gap-4">
              <p className="app-muted text-[13px]">
                Registra las sedes, sucursales o almacenes donde opera tu equipo. Las cotizaciones, órdenes de trabajo
                y contratos se organizan por sede para delimitar el alcance de cada usuario.
              </p>

              <div className="rounded-lg border border-[color:var(--app-border)] p-4">
                <h4 className="mb-2 text-[13px] font-semibold">Sedes registradas ({branches.length})</h4>
                {branches.length > 0 ? (
                  <ul className="grid gap-2">
                    {branches.map((b) => (
                      <li
                        key={b.id}
                        className="flex items-center justify-between rounded bg-[var(--app-surface-muted)] px-3 py-2 text-[13px]"
                      >
                        <span className="font-medium">{b.name}</span>
                        <span className="text-[11px] text-[color:var(--p-success-text)] font-semibold">Activa</span>
                      </li>
                    ))}
                  </ul>
                ) : (
                  <p className="app-muted text-[12.5px]">Aún no tienes sedes creadas. Añade la primera sede a continuación.</p>
                )}

                <div className="mt-4 flex gap-2">
                  <input
                    className={INPUT}
                    placeholder="Nombre de la sede (ej.: Sede Principal Lima)"
                    value={newBranchName}
                    onChange={(e) => setNewBranchName(e.target.value)}
                    onKeyDown={(e) => e.key === "Enter" && submitAddBranch()}
                  />
                  <Btn variant="secondary" disabled={busy} onClick={submitAddBranch}>
                    <Plus size={15} /> Añadir
                  </Btn>
                </div>
              </div>

              <div className="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-[color:var(--app-border)] pt-4">
                <Btn variant="ghost" onClick={() => setActiveStep(1)}>
                  <ArrowLeft size={15} className="mr-1" /> Volver
                </Btn>
                <div className="flex items-center gap-3">
                  <button
                    type="button"
                    onClick={() => saveProgress(undefined, 3)}
                    className="text-[13px] text-[color:var(--app-muted)] hover:underline"
                  >
                    Omitir este paso
                  </button>
                  <Btn variant="primary" onClick={submitStep2}>
                    Continuar a Usuarios <ArrowRight size={15} className="ml-1" />
                  </Btn>
                </div>
              </div>
            </div>
          </Card>
        )}

        {/* PASO 3: Usuarios y equipo */}
        {activeStep === 3 && (
          <Card
            title={
              <span className="flex items-center gap-2">
                <Users size={19} className="text-[color:var(--p-brand)]" />
                Paso 3: Usuarios y equipo inicial
              </span>
            }
          >
            <div className="grid max-w-2xl gap-4">
              <p className="app-muted text-[13px]">
                IntelectaERP permite invitar administradores, supervisores, técnicos y ejecutivos comerciales con roles
                específicos. Tu cuenta ya está activa como Administrador.
              </p>

              <div className="rounded-lg border border-[color:var(--app-border)] p-4">
                <div className="flex items-center justify-between">
                  <div>
                    <h4 className="text-[13.5px] font-semibold">Usuarios activos en la empresa</h4>
                    <p className="app-muted text-[12px]">Actualmente hay {userCount} usuario(s) con acceso.</p>
                  </div>
                  <Link href="/users" target="_blank" className="text-[12.5px] font-medium text-[color:var(--p-brand)] hover:underline">
                    Administrar usuarios en nueva pestaña ↗
                  </Link>
                </div>
              </div>

              <div className="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-[color:var(--app-border)] pt-4">
                <Btn variant="ghost" onClick={() => setActiveStep(2)}>
                  <ArrowLeft size={15} className="mr-1" /> Volver
                </Btn>
                <div className="flex items-center gap-3">
                  <button
                    type="button"
                    onClick={() => saveProgress(undefined, 4)}
                    className="text-[13px] text-[color:var(--app-muted)] hover:underline"
                  >
                    Omitir este paso
                  </button>
                  <Btn variant="primary" onClick={submitStep3}>
                    Continuar a Catálogo <ArrowRight size={15} className="ml-1" />
                  </Btn>
                </div>
              </div>
            </div>
          </Card>
        )}

        {/* PASO 4: Plantillas de catálogo por rubro (HU-ONB-TEMPLATES) */}
        {activeStep === 4 && (
          <Card
            title={
              <span className="flex items-center gap-2">
                <Layers size={19} className="text-[color:var(--p-brand)]" />
                Paso 4: Plantillas de servicios por rubro
              </span>
            }
          >
            <div className="grid gap-5">
              <p className="app-muted text-[13px]">
                Empieza de inmediato sin un catálogo vacío. Elige tu rubro principal para precargar servicios habituales con
                unidades de medida y precios de referencia recomendados que luego podrás editar y ajustar a tus clientes.
              </p>

              {/* Selector de rubros */}
              <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-5">
                {templates.map((tpl) => {
                  const Icon = INDUSTRY_ICONS[tpl.icon] || Wrench;
                  const isSelected = selectedIndustry === tpl.id;
                  const isImported = importedIndustries.includes(tpl.id);

                  return (
                    <button
                      key={tpl.id}
                      type="button"
                      onClick={() => handleSelectIndustry(tpl.id)}
                      className={`relative flex flex-col items-start rounded-xl border p-3.5 text-left transition-all ${
                        isSelected
                          ? "border-[color:var(--p-brand)] bg-[var(--p-brand-soft)] shadow-sm"
                          : "border-[color:var(--app-border)] bg-[var(--app-surface)] hover:border-[color:var(--p-brand-text)]"
                      }`}
                    >
                      <div className="mb-2 flex w-full items-center justify-between">
                        <span
                          className={`grid h-8 w-8 place-items-center rounded-lg ${
                            isSelected ? "bg-[var(--p-brand)] text-white" : "bg-[var(--app-surface-muted)] text-[color:var(--app-muted)]"
                          }`}
                        >
                          <Icon size={18} />
                        </span>
                        {isImported && (
                          <span className="rounded bg-[var(--p-success-soft)] px-1.5 py-0.5 text-[10px] font-semibold text-[color:var(--p-success-text)]">
                            Importado
                          </span>
                        )}
                      </div>
                      <h4 className="text-[13px] font-semibold leading-tight">{tpl.name}</h4>
                      <p className="app-muted mt-1 text-[11px] line-clamp-2">{tpl.description}</p>
                    </button>
                  );
                })}
              </div>

              {/* Vista previa de servicios sugeridos del rubro seleccionado */}
              {currentTemplate && (
                <div className="mt-2 rounded-xl border border-[color:var(--app-border)] bg-[var(--app-surface)] p-4">
                  <div className="mb-3 flex flex-wrap items-center justify-between gap-2 border-b border-[color:var(--app-border)] pb-3">
                    <div>
                      <h4 className="text-[14px] font-semibold">{currentTemplate.name}</h4>
                      <p className="app-muted text-[12px]">
                        Categoría que se creará: <b className="app-text">{currentTemplate.category}</b> · Desmarca los que no apliquen a tu negocio.
                      </p>
                    </div>
                    <div className="flex items-center gap-2">
                      <button
                        type="button"
                        onClick={() => {
                          const next: Record<string, boolean> = {};
                          currentTemplate.services.forEach((s) => (next[s.code] = true));
                          setSelectedServices(next);
                        }}
                        className="text-[12px] text-[color:var(--p-brand)] hover:underline"
                      >
                        Marcar todos
                      </button>
                      <span className="text-[color:var(--app-border)]">|</span>
                      <button
                        type="button"
                        onClick={() => setSelectedServices({})}
                        className="text-[12px] text-[color:var(--app-muted)] hover:underline"
                      >
                        Desmarcar todos
                      </button>
                    </div>
                  </div>

                  <div className="overflow-x-auto">
                    <table className="w-full text-left text-[13px]">
                      <thead>
                        <tr className="border-b border-[color:var(--app-border)] text-[11px] font-semibold uppercase tracking-wider text-[color:var(--app-muted)]">
                          <th className="w-10 pb-2"></th>
                          <th className="pb-2">Código</th>
                          <th className="pb-2">Servicio</th>
                          <th className="pb-2">Modalidad</th>
                          <th className="pb-2">Unidad</th>
                          <th className="pb-2 text-right">Precio sugerido (PEN)</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-[color:var(--app-border)]">
                        {currentTemplate.services.map((service) => {
                          const checked = !!selectedServices[service.code];

                          return (
                            <tr key={service.code} className={checked ? "" : "opacity-50"}>
                              <td className="py-2.5">
                                <input
                                  type="checkbox"
                                  checked={checked}
                                  onChange={(e) =>
                                    setSelectedServices((prev) => ({
                                      ...prev,
                                      [service.code]: e.target.checked,
                                    }))
                                  }
                                  className="h-4 w-4 rounded border-[color:var(--app-border)] text-[color:var(--p-brand)] focus:ring-0"
                                />
                              </td>
                              <td className="py-2.5 font-mono text-[12px] font-semibold">{service.code}</td>
                              <td className="py-2.5">
                                <span className="font-medium">{service.name}</span>
                                <small className="app-muted block text-[11.5px]">{service.description}</small>
                              </td>
                              <td className="py-2.5">
                                <span
                                  className={`rounded px-1.5 py-0.5 text-[11px] font-medium ${
                                    service.billing_mode === "RECURRING"
                                      ? "bg-[var(--p-brand-soft)] text-[color:var(--p-brand)]"
                                      : service.billing_mode === "PER_EVENT"
                                      ? "bg-[var(--p-warning-soft)] text-[color:var(--p-warning-text)]"
                                      : "bg-[var(--app-surface-muted)] text-[color:var(--app-muted)]"
                                  }`}
                                >
                                  {service.billing_mode === "RECURRING"
                                    ? "Recurrente"
                                    : service.billing_mode === "PER_EVENT"
                                    ? "Por evento"
                                    : "Único"}
                                </span>
                              </td>
                              <td className="py-2.5 capitalize">{service.unit}</td>
                              <td className="py-2.5 text-right">
                                <div className="inline-flex items-center gap-1">
                                  <span className="text-[12px] text-[color:var(--app-muted)]">S/</span>
                                  <input
                                    type="number"
                                    min={0}
                                    step="0.01"
                                    value={servicePrices[service.code] ?? service.price}
                                    onChange={(e) =>
                                      setServicePrices((prev) => ({
                                        ...prev,
                                        [service.code]: Number(e.target.value),
                                      }))
                                    }
                                    className="w-24 rounded border border-[color:var(--p-field-border)] px-2 py-1 text-right text-[12.5px] outline-none focus:border-[color:var(--p-brand)]"
                                  />
                                </div>
                              </td>
                            </tr>
                          );
                        })}
                      </tbody>
                    </table>
                  </div>

                  <div className="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-[color:var(--app-border)] pt-3">
                    <p className="app-muted text-[12px]">
                      {Object.values(selectedServices).filter(Boolean).length} de {currentTemplate.services.length} servicios seleccionados.
                    </p>
                    <Btn variant="primary" disabled={busy} onClick={submitApplyTemplates}>
                      <Plus size={15} /> Importar servicios seleccionados al catálogo
                    </Btn>
                  </div>
                </div>
              )}

              <div className="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-[color:var(--app-border)] pt-4">
                <Btn variant="ghost" onClick={() => setActiveStep(3)}>
                  <ArrowLeft size={15} className="mr-1" /> Volver
                </Btn>
                <div className="flex items-center gap-3">
                  <button
                    type="button"
                    onClick={() => saveProgress(undefined, 5)}
                    className="text-[13px] text-[color:var(--app-muted)] hover:underline"
                  >
                    Omitir este paso
                  </button>
                  <Btn variant="secondary" onClick={() => saveProgress(4, 5)}>
                    Continuar a Facturación <ArrowRight size={15} className="ml-1" />
                  </Btn>
                </div>
              </div>
            </div>
          </Card>
        )}

        {/* PASO 5: Series y comprobantes */}
        {activeStep === 5 && (
          <Card
            title={
              <span className="flex items-center gap-2">
                <Receipt size={19} className="text-[color:var(--p-brand)]" />
                Paso 5: Facturación electrónica y series de comprobantes
              </span>
            }
          >
            <div className="grid max-w-2xl gap-4">
              <p className="app-muted text-[13px]">
                Configura las series iniciales con las que tu empresa emitirá comprobantes autorizados por SUNAT
                (Facturas, Boletas de Venta y Notas de Crédito). Si vienes de otro sistema, puedes indicar el correlativo siguiente.
              </p>

              <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <Field label="Serie de Facturas Electrónicas" hint="4 caracteres alfanuméricos que inician con F">
                  <input
                    className={INPUT}
                    value={seriesInvoice}
                    maxLength={4}
                    onChange={(e) => setSeriesInvoice(e.target.value.toUpperCase())}
                    placeholder="F001"
                  />
                </Field>
                <Field label="Serie de Boletas de Venta" hint="4 caracteres alfanuméricos que inician con B">
                  <input
                    className={INPUT}
                    value={seriesReceipt}
                    maxLength={4}
                    onChange={(e) => setSeriesReceipt(e.target.value.toUpperCase())}
                    placeholder="B001"
                  />
                </Field>
              </div>

              <div className="rounded-lg bg-[var(--app-surface-muted)] p-3 text-[12.5px]">
                <p className="app-muted">
                  <b>Conexión OSE:</b> IntelectaERP incluye integración con OSE Nubefact para validación inmediata de comprobantes.
                  Puedes configurar las credenciales de producción o pruebas desde{" "}
                  <Link href="/fiscal" target="_blank" className="text-[color:var(--p-brand)] hover:underline">
                    Finanzas → Facturación electrónica ↗
                  </Link>.
                </p>
              </div>

              <div className="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-[color:var(--app-border)] pt-4">
                <Btn variant="ghost" onClick={() => setActiveStep(4)}>
                  <ArrowLeft size={15} className="mr-1" /> Volver
                </Btn>
                <div className="flex items-center gap-3">
                  <button
                    type="button"
                    onClick={() => saveProgress(undefined, 6)}
                    className="text-[13px] text-[color:var(--app-muted)] hover:underline"
                  >
                    Omitir este paso
                  </button>
                  <Btn variant="primary" disabled={busy} onClick={submitStep5}>
                    Guardar y continuar <ArrowRight size={15} className="ml-1" />
                  </Btn>
                </div>
              </div>
            </div>
          </Card>
        )}

        {/* PASO 6: Cuentas bancarias */}
        {activeStep === 6 && (
          <Card
            title={
              <span className="flex items-center gap-2">
                <Landmark size={19} className="text-[color:var(--p-brand)]" />
                Paso 6: Cuentas bancarias de la empresa
              </span>
            }
          >
            <div className="grid max-w-2xl gap-4">
              <p className="app-muted text-[13px]">
                Registra las cuentas de recaudación de tu empresa para que figuren en las cotizaciones y facturas
                electrónicas enviadas a tus clientes.
              </p>

              <div className="rounded-lg border border-[color:var(--app-border)] p-4">
                <h4 className="mb-2 text-[13px] font-semibold">Cuentas registradas ({bankAccounts.length})</h4>
                {bankAccounts.length > 0 ? (
                  <ul className="grid gap-2">
                    {bankAccounts.map((acc) => (
                      <li
                        key={acc.id}
                        className="flex items-center justify-between rounded bg-[var(--app-surface-muted)] px-3 py-2 text-[13px]"
                      >
                        <div>
                          <span className="font-medium">{acc.name}</span>
                          <small className="app-muted block text-[11px]">
                            {acc.bank_name} · {acc.account_number}
                          </small>
                        </div>
                        <span className="text-[11px] text-[color:var(--p-success-text)] font-semibold">Activa</span>
                      </li>
                    ))}
                  </ul>
                ) : (
                  <p className="app-muted text-[12.5px]">Aún no has registrado cuentas bancarias.</p>
                )}

                <div className="mt-4 grid gap-3 border-t border-[color:var(--app-border)] pt-3">
                  <h5 className="text-[12.5px] font-semibold">Añadir cuenta bancaria</h5>
                  <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <Field label="Descripción de la cuenta">
                      <input
                        className={INPUT}
                        placeholder="Ej.: BCP Corriente Soles"
                        value={newAccountName}
                        onChange={(e) => setNewAccountName(e.target.value)}
                      />
                    </Field>
                    <Field label="Entidad bancaria">
                      <select
                        className={INPUT}
                        value={newBankName}
                        onChange={(e) => setNewBankName(e.target.value)}
                      >
                        <option value="Banco de Crédito BCP">Banco de Crédito BCP</option>
                        <option value="BBVA Perú">BBVA Perú</option>
                        <option value="Interbank">Interbank</option>
                        <option value="Scotiabank Perú">Scotiabank Perú</option>
                        <option value="BanBif">BanBif</option>
                        <option value="Banco de la Nación">Banco de la Nación</option>
                      </select>
                    </Field>
                  </div>
                  <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <Field label="Número de cuenta">
                      <input
                        className={INPUT}
                        placeholder="Ej.: 191-12345678-0-12"
                        value={newAccountNumber}
                        onChange={(e) => setNewAccountNumber(e.target.value)}
                      />
                    </Field>
                    <Field label="Moneda">
                      <select
                        className={INPUT}
                        value={newAccountCurrency}
                        onChange={(e) => setNewAccountCurrency(e.target.value)}
                      >
                        <option value="PEN">Soles (PEN)</option>
                        <option value="USD">Dólares (USD)</option>
                      </select>
                    </Field>
                  </div>
                  <div>
                    <Btn variant="secondary" disabled={busy} onClick={submitAddBankAccount}>
                      <Plus size={15} /> Guardar cuenta
                    </Btn>
                  </div>
                </div>
              </div>

              <div className="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-[color:var(--app-border)] pt-4">
                <Btn variant="ghost" onClick={() => setActiveStep(5)}>
                  <ArrowLeft size={15} className="mr-1" /> Volver
                </Btn>
                <div className="flex items-center gap-3">
                  <button
                    type="button"
                    onClick={() => saveProgress(undefined, 7)}
                    className="text-[13px] text-[color:var(--app-muted)] hover:underline"
                  >
                    Omitir este paso
                  </button>
                  <Btn variant="primary" onClick={submitStep6}>
                    Continuar al Resumen <ArrowRight size={15} className="ml-1" />
                  </Btn>
                </div>
              </div>
            </div>
          </Card>
        )}

        {/* PASO 7: Resumen e inicio */}
        {activeStep === 7 && (
          <Card
            title={
              <span className="flex items-center gap-2">
                <CheckCircle2 size={19} className="text-[color:var(--p-success)]" />
                Paso 7: Resumen de puesta en marcha y comienzo
              </span>
            }
          >
            <div className="grid max-w-3xl gap-5">
              <div className="rounded-xl bg-[var(--p-brand-soft)] p-4 text-[color:var(--p-brand)]">
                <h3 className="text-[16px] font-bold">¡Tu empresa está lista para operar!</h3>
                <p className="mt-1 text-[13px] opacity-90">
                  Has completado la configuración inicial de tu sistema. Revisa a continuación el estado general
                  y descarga plantillas Excel si deseas importar clientes o servicios masivamente.
                </p>
              </div>

              {/* Tarjetas resumen */}
              <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 md:grid-cols-3">
                <div className="rounded-lg border border-[color:var(--app-border)] p-3">
                  <div className="flex items-center gap-2 text-[color:var(--p-brand)]">
                    <Building2 size={16} />
                    <span className="text-[12px] font-semibold uppercase">Empresa</span>
                  </div>
                  <p className="mt-1 text-[13.5px] font-medium truncate">{status.tenant_info.trade_name}</p>
                  <small className="app-muted block text-[11px]">RUC: {status.tenant_info.ruc || "Registrado"}</small>
                </div>

                <div className="rounded-lg border border-[color:var(--app-border)] p-3">
                  <div className="flex items-center gap-2 text-[color:var(--p-brand)]">
                    <MapPin size={16} />
                    <span className="text-[12px] font-semibold uppercase">Sedes</span>
                  </div>
                  <p className="mt-1 text-[13.5px] font-medium">{branches.length} sede(s) activa(s)</p>
                  <small className="app-muted block text-[11px]">Operación delimitada</small>
                </div>

                <div className="rounded-lg border border-[color:var(--app-border)] p-3">
                  <div className="flex items-center gap-2 text-[color:var(--p-brand)]">
                    <Users size={16} />
                    <span className="text-[12px] font-semibold uppercase">Equipo</span>
                  </div>
                  <p className="mt-1 text-[13.5px] font-medium">{userCount} usuario(s)</p>
                  <small className="app-muted block text-[11px]">Administración activa</small>
                </div>

                <div className="rounded-lg border border-[color:var(--app-border)] p-3">
                  <div className="flex items-center gap-2 text-[color:var(--p-brand)]">
                    <Layers size={16} />
                    <span className="text-[12px] font-semibold uppercase">Catálogo</span>
                  </div>
                  <p className="mt-1 text-[13.5px] font-medium">{status.stats.services_count} servicio(s)</p>
                  <small className="app-muted block text-[11px]">Plantillas aplicadas</small>
                </div>

                <div className="rounded-lg border border-[color:var(--app-border)] p-3">
                  <div className="flex items-center gap-2 text-[color:var(--p-brand)]">
                    <Receipt size={16} />
                    <span className="text-[12px] font-semibold uppercase">Facturación</span>
                  </div>
                  <p className="mt-1 text-[13.5px] font-medium">{seriesInvoice} / {seriesReceipt}</p>
                  <small className="app-muted block text-[11px]">Series configuradas</small>
                </div>

                <div className="rounded-lg border border-[color:var(--app-border)] p-3">
                  <div className="flex items-center gap-2 text-[color:var(--p-brand)]">
                    <Landmark size={16} />
                    <span className="text-[12px] font-semibold uppercase">Bancos</span>
                  </div>
                  <p className="mt-1 text-[13.5px] font-medium">{bankAccounts.length} cuenta(s)</p>
                  <small className="app-muted block text-[11px]">Listas para cotizar</small>
                </div>
              </div>

              {/* Importación desde Excel */}
              <div className="rounded-xl border border-[color:var(--app-border)] p-4">
                <h4 className="flex items-center gap-2 text-[13.5px] font-semibold">
                  <Download size={16} className="text-[color:var(--p-brand)]" />
                  Importación de datos masivos desde Excel
                </h4>
                <p className="app-muted mt-1 text-[12.5px]">
                  Si tienes una cartera de clientes o inventario previo, puedes descargar la plantilla oficial, llenarla y cargarla:
                </p>
                <div className="mt-3 flex flex-wrap gap-2">
                  <Link
                    href="/customers"
                    className="inline-flex items-center gap-1.5 rounded-lg border border-[color:var(--app-border)] bg-[var(--app-surface)] px-3 py-1.5 text-[12px] font-medium hover:bg-[var(--app-surface-muted)]"
                  >
                    <FileText size={14} /> Importar Clientes ↗
                  </Link>
                  <Link
                    href="/services"
                    className="inline-flex items-center gap-1.5 rounded-lg border border-[color:var(--app-border)] bg-[var(--app-surface)] px-3 py-1.5 text-[12px] font-medium hover:bg-[var(--app-surface-muted)]"
                  >
                    <Layers size={14} /> Catálogo de Servicios ↗
                  </Link>
                </div>
              </div>

              <div className="mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-[color:var(--app-border)] pt-4">
                <Btn variant="ghost" onClick={() => setActiveStep(6)}>
                  <ArrowLeft size={15} className="mr-1" /> Volver a Bancos
                </Btn>
                <Btn variant="primary" size="md" disabled={busy} onClick={finishOnboarding} className="px-6 py-2.5 text-[14px] font-bold">
                  <Sparkles size={16} className="mr-1.5" /> Finalizar y comenzar a operar
                </Btn>
              </div>
            </div>
          </Card>
        )}
      </div>

      {toasts}
    </Screen>
  );
}
