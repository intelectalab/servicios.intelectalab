"use client";

import { useEffect, useMemo, useState, type ReactNode } from "react";
import Link from "next/link";
import { CheckCircle2, ChevronRight, Lock, Plus, Search, Star } from "lucide-react";
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from "recharts";
import { apiFetch } from "@/lib/api";
import { useAccess } from "@/lib/access-context";
import { money } from "@/lib/commercial";
import { kfmt } from "@/lib/accounting";
import { exportCsv, exportXlsx, type ExportColumn } from "@/lib/export-table";
import { HOME_AREA, visibleMenu, type WorkMenuItem } from "@/lib/menu";
import {
  CHART_ORDER, CHART_TITLES, MAX_FAVORITES, byUrgency, kpiDetail, kpiLabel, pendingText, quickActions, rowLabel, stagesOf, useFavorites, workFocus, type Stage,
} from "@/lib/workspace";
import { Card, ExportButtons, Kpi, Kpis, LoadError, Screen, btnClass, useToasts } from "@/components/ui/proto";
import type { Dashboard, DashboardAttention, DashboardChart, DashboardKpi, DashboardTone } from "@/types/dashboard";

const FILL: Record<DashboardTone, string> = {
  danger: "bg-[var(--p-danger-text)]", warning: "bg-[#D9922B]", success: "bg-[var(--p-success)]", info: "bg-[var(--p-chart-1)]", neutral: "bg-[var(--p-muted-text)]",
};

// El día y la hora de quien mira (el servidor trabaja en UTC: de noche en Perú ya sería mañana).
const today = () => {
  const text = new Date().toLocaleDateString("es-PE", { weekday: "long", day: "numeric", month: "long" }).replace(",", "");
  return text.charAt(0).toUpperCase() + text.slice(1);
};
const greeting = () => {
  const hour = new Date().getHours();
  return hour < 12 ? "Buenos días" : hour < 19 ? "Buenas tardes" : "Buenas noches";
};
const when = (value: string) => new Date(value).toLocaleString("es-PE", { day: "numeric", month: "short", hour: "numeric", minute: "2-digit" });

function kpiValue(kpi: DashboardKpi) {
  if (kpi.value === null || kpi.value === undefined) return "—";
  if (kpi.format === "money") return kfmt(kpi.value);
  if (kpi.format === "percent") return `${kpi.value}%`;
  if (kpi.format === "hours") return `${kpi.value.toFixed(1)} h`;
  return kpi.value.toLocaleString("es-PE");
}

const SCOPE_WORDS: Record<string, string> = { Propios: "solo lo tuyo", Equipo: "lo de tu equipo", Sede: "lo de tu sede", "Toda la empresa": "toda la empresa" };

const NOT_IN_PLAN = "No incluido en tu plan";

/** El recorrido del dinero: cuánto hay en cada etapa y adónde ir para moverlo. */
function Pipeline({ stages }: { stages: Stage[] }) {
  return (
    <section aria-label="Del pedido al cobro" className="mb-5">
      <ol className="app-surface grid overflow-hidden rounded-lg border border-[color:var(--app-border)] sm:grid-flow-col sm:auto-cols-fr">
        {stages.map((stage, index) => {
          const body = (
            <>
              <span className="app-muted text-[13px] font-medium">{stage.label}</span>
              {stage.locked ? (
                <span className="app-muted mt-1.5 inline-flex items-center gap-1.5 text-[13px]"><Lock size={14} aria-hidden="true" />{NOT_IN_PLAN}</span>
              ) : (
                <span className="flex items-baseline gap-2 sm:block">
                  <strong className="block text-[24px] font-semibold leading-tight tabular-nums [overflow-wrap:anywhere]">{stage.value}</strong>
                  <span className={`text-[12.5px] leading-snug ${stage.alert ? "font-medium text-[color:var(--p-danger-text)]" : "app-muted"}`}>{stage.detail}</span>
                </span>
              )}
            </>
          );
          const box = `block h-full py-3.5 pl-5 pr-5 ${index > 0 ? "sm:pl-7" : ""}`;
          return (
            <li key={stage.key} className={`relative ${index > 0 ? "border-t border-[color:var(--app-border)] sm:border-t-0" : ""}`}>
              {index > 0 && (
                // La punta de flecha entre etapas: el trabajo avanza hacia la derecha.
                <svg aria-hidden="true" viewBox="0 0 14 100" preserveAspectRatio="none" className="pointer-events-none absolute inset-y-0 -left-px z-[1] hidden h-full w-3.5 sm:block">
                  <path d="M0 0 L13 50 L0 100" fill="var(--app-surface)" stroke="var(--app-border)" strokeWidth="1" vectorEffect="non-scaling-stroke" />
                </svg>
              )}
              {stage.locked ? <div className={box}>{body}</div> : (
                <Link href={stage.href} className={`${box} transition-colors hover:bg-[var(--app-surface-muted)]`}>{body}</Link>
              )}
            </li>
          );
        })}
      </ol>
    </section>
  );
}

const TONE_DOT: Record<DashboardTone, [string, string]> = {
  danger: ["text-[color:var(--p-danger-text)]", "Vencido o rechazado"],
  warning: ["text-[color:var(--p-warning-text)]", "Pronto a vencer"],
  info: ["app-text", ""], success: ["app-text", ""], neutral: ["app-text", ""],
};

function PendingRow({ item }: { item: DashboardAttention }) {
  const { text, action } = pendingText(item);
  const [tone, note] = TONE_DOT[item.tone];
  const content = (
    <>
      <span className={`w-9 shrink-0 text-right text-[19px] font-semibold tabular-nums leading-none ${tone}`} title={note || undefined}>{item.count}</span>
      <span className="min-w-0 flex-1 text-[14px] leading-snug">
        {text}
        {note && <span className="sr-only"> ({note})</span>}
      </span>
      {item.href && (
        <span className="inline-flex shrink-0 items-center gap-0.5 text-[13px] font-medium text-[color:var(--p-brand-text)]">
          {action}<ChevronRight size={15} aria-hidden="true" />
        </span>
      )}
    </>
  );
  const row = "flex min-h-[46px] items-center gap-3.5 py-2 pl-2 pr-5";
  return item.href
    ? <Link href={item.href} className={`${row} transition-colors hover:bg-[var(--app-surface-muted)]`}>{content}</Link>
    : <div className={row}>{content}</div>;
}

const short = (value: number, format?: string) => (format === "money" ? kfmt(value) : value.toLocaleString("es-PE"));

function HBars({ chart }: { chart: DashboardChart }) {
  const rows = chart.rows ?? [];
  const max = Math.max(1, ...rows.map((row) => row.value));
  return (
    <div className="grid gap-2">
      {rows.map((row) => (
        <div key={row.label} className="grid grid-cols-[104px_1fr_auto] items-center gap-2.5 text-[12.5px] sm:grid-cols-[116px_1fr_auto]">
          <span className="app-muted truncate" title={rowLabel(row.label)}>{rowLabel(row.label)}</span>
          <span className="h-2.5 overflow-hidden rounded-[5px] bg-[var(--app-surface-muted)]">
            <span className={`block h-full rounded-[5px] ${FILL[row.tone ?? "info"]}`} style={{ width: `${(row.value / max) * 100}%` }} />
          </span>
          <span className="min-w-[64px] text-right text-[13px] tabular-nums" title={chart.format === "money" ? money(row.value) : undefined}>{short(row.value, chart.format)}</span>
        </div>
      ))}
    </div>
  );
}

function Columns({ chart }: { chart: DashboardChart }) {
  const rows = chart.rows ?? [];
  return (
    <>
      <div className="h-[190px] w-full" role="img" aria-label={chart.label}>
        <ResponsiveContainer width="100%" height="100%">
          <BarChart data={rows} margin={{ top: 8, right: 4, bottom: 0, left: 0 }} barCategoryGap="34%">
            <CartesianGrid vertical={false} stroke="var(--app-border)" strokeOpacity={0.7} />
            <XAxis dataKey="label" tickLine={false} axisLine={{ stroke: "var(--app-border)" }} tick={{ fill: "var(--app-muted)", fontSize: 11 }} />
            <YAxis width={76} tickFormatter={(value: number) => kfmt(value)} tickLine={false} axisLine={false} tick={{ fill: "var(--app-muted)", fontSize: 11 }} allowDecimals={false} />
            <Tooltip
              cursor={{ fill: "var(--app-surface-muted)", opacity: 0.6 }}
              content={({ active, payload }) => {
                const row = payload?.[0]?.payload as { label: string; value: number } | undefined;
                if (!active || !row) return null;
                return (
                  <div className="app-surface app-text rounded-lg border border-[color:var(--app-border)] px-3 py-2 text-[12.5px] shadow-[0_8px_24px_rgba(8,25,55,.18)]">
                    <p className="font-semibold capitalize">{row.label}</p>
                    <p className="tabular-nums">{money(row.value)}</p>
                  </div>
                );
              }}
            />
            <Bar dataKey="value" name="Facturado" fill="var(--p-chart-1)" radius={[4, 4, 0, 0]} maxBarSize={34} isAnimationActive={false} />
          </BarChart>
        </ResponsiveContainer>
      </div>
      {chart.collected !== null && chart.collected !== undefined && (
        <p className="app-muted mt-2 text-[12.5px]">Cobrado en el mismo periodo: <strong className="app-text tabular-nums">{money(chart.collected)}</strong></p>
      )}
    </>
  );
}

const isEmpty = (chart: DashboardChart) => !(chart.rows ?? []).some((row) => row.value);

function ChartCard({ chart }: { chart: DashboardChart }) {
  return (
    <Card
      title={CHART_TITLES[chart.key] ?? chart.label}
      actions={chart.href && !chart.locked ? <Link href={chart.href} className="text-[13px] font-medium text-[color:var(--p-brand-text)] hover:underline">Ver detalle</Link> : undefined}
    >
      {chart.locked ? (
        <p className="app-muted flex items-center gap-2 py-4 text-[13px]"><Lock size={15} aria-hidden="true" />{NOT_IN_PLAN}</p>
      ) : isEmpty(chart) ? (
        <p className="app-muted py-4 text-[13px]">Todavía no hay datos para mostrar aquí.</p>
      ) : chart.type === "columns" ? <Columns chart={chart} /> : <HBars chart={chart} />}
    </Card>
  );
}

/** Las herramientas de la persona, explicadas; «Ver todas» abre el catálogo por área con buscador. */
function Tools({ menu, favorites, onToggle }: { menu: WorkMenuItem[]; favorites: string[]; onToggle: (href: string) => void }) {
  const [all, setAll] = useState(false);
  const [query, setQuery] = useState("");
  const daily = favorites.flatMap((href) => menu.filter((item) => item.href === href));
  const open = menu.filter((item) => !item.locked && item.superModule !== HOME_AREA);
  const needle = query.trim().toLowerCase();
  const found = open.filter((item) => !needle || `${item.label} ${item.hint} ${item.aka ?? ""} ${item.superModule}`.toLowerCase().includes(needle));
  const areas = [...new Set(found.map((item) => item.superModule ?? ""))];

  return (
    <section aria-labelledby="home-tools" className="mb-5">
      <div className="mb-2.5 flex flex-wrap items-center justify-between gap-2">
        <h2 id="home-tools" className="text-[15px] font-semibold">{all ? "Todas tus herramientas" : "Tus herramientas de cada día"}</h2>
        <button type="button" aria-expanded={all} onClick={() => { setAll((value) => !value); setQuery(""); }} className="cursor-pointer text-[13px] font-medium text-[color:var(--p-brand-text)] hover:underline">
          {all ? "Ver solo las de cada día" : `Ver todas (${open.length})`}
        </button>
      </div>

      {!all ? (
        <ul className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
          {daily.map((item) => {
            const Icon = item.icon;
            return (
              <li key={item.href}>
                <Link href={item.href} className="app-surface flex h-full items-start gap-3.5 rounded-lg border border-[color:var(--app-border)] px-4 py-3.5 transition-colors hover:border-[color:var(--p-accent)]">
                  <Icon size={20} strokeWidth={1.8} className="mt-0.5 shrink-0 text-[color:var(--p-brand-text)]" />
                  <span className="min-w-0">
                    <strong className="block text-[14px] font-semibold leading-snug">{item.label}</strong>
                    <span className="app-muted block text-[13px] leading-snug">{item.hint}</span>
                  </span>
                </Link>
              </li>
            );
          })}
        </ul>
      ) : (
        <div className="app-surface rounded-lg border border-[color:var(--app-border)] p-5">
          <label className="app-muted mb-1 flex h-10 max-w-[420px] items-center gap-2 rounded-md border border-[color:var(--p-field-border)] px-2.5 focus-within:border-[color:var(--p-accent)]">
            <Search size={17} aria-hidden="true" />
            <input type="search" value={query} onChange={(event) => setQuery(event.target.value)} placeholder="¿Qué necesitas hacer?" aria-label="Buscar una herramienta" className="app-text min-w-0 flex-1 bg-transparent text-[14px] outline-none" />
          </label>
          <p className="app-muted mb-4 text-[12.5px]">Marca con la estrella las que usas más: quedan arriba en tu menú (hasta {MAX_FAVORITES}).</p>
          <div className="gap-8 sm:columns-2 xl:columns-3">
            {areas.map((area) => (
              <div key={area} className="mb-5 break-inside-avoid">
                <h3 className="border-b border-[color:var(--app-border)] pb-1.5 text-[13px] font-semibold">{area}</h3>
                <ul>
                  {found.filter((item) => item.superModule === area).map((item) => {
                    const on = favorites.includes(item.href);
                    return (
                      <li key={item.href} className="flex items-start gap-1 py-1.5">
                        <Link href={item.href} className="group min-w-0 flex-1">
                          <span className="block text-[13.5px] font-medium leading-snug group-hover:underline">{item.label}</span>
                          <span className="app-muted block text-[12.5px] leading-snug">{item.hint}</span>
                        </Link>
                        <button
                          type="button" onClick={() => onToggle(item.href)} aria-pressed={on}
                          aria-label={on ? `Quitar ${item.label} de Tu día a día` : `Agregar ${item.label} a Tu día a día`}
                          title={on ? "Quitar de Tu día a día" : "Agregar a Tu día a día"}
                          className={`grid h-8 w-8 shrink-0 cursor-pointer place-items-center rounded hover:bg-[var(--app-surface-muted)] ${on ? "text-[color:var(--p-brand-text)]" : "app-muted"}`}
                        >
                          <Star size={15} fill={on ? "currentColor" : "none"} />
                        </button>
                      </li>
                    );
                  })}
                </ul>
              </div>
            ))}
          </div>
          {!found.length && <p className="app-muted text-[13px]">No hay una herramienta con esas palabras. Prueba con otras, por ejemplo «cobrar» o «visita».</p>}
        </div>
      )}
    </section>
  );
}

const PENDING_EXPORT: ExportColumn<DashboardAttention>[] = [
  { label: "Cantidad", value: (row) => row.count, width: 12, kind: "number" },
  { label: "Pendiente", value: (row) => pendingText(row).text, width: 56 },
  {
    label: "Prioridad", value: (row) => ({ danger: "Urgente", warning: "Atención", info: "Pendiente", success: "Al día", neutral: "—" })[row.tone], width: 14,
    kind: "status", tone: (row) => row.tone,
  },
];

/** Cuántos pendientes se ven sin desplegar. */
const PENDING_SHOWN = 7;

/**
 * Inicio (P-DASH-01): qué tiene que atender la persona, en qué etapa está el trabajo de la empresa y
 * sus herramientas, según lo que su rol puede hacer.
 */
export default function DashboardView() {
  const { can, permissions, modules = [], modulesOff = [], loading: accessLoading } = useAccess();
  const { toast, toasts } = useToasts();
  const [data, setData] = useState<Dashboard | null>(null);
  const [error, setError] = useState("");
  const [reload, setReload] = useState(0);
  const [exporting, setExporting] = useState(false);
  const [allPending, setAllPending] = useState(false);
  const [onboarding, setOnboarding] = useState<{ completed: boolean; current_step: number; dismissed: boolean } | null>(null);

  const focus = workFocus(permissions, modules);
  const menu = useMemo(() => visibleMenu(modules, modulesOff, permissions), [modules, modulesOff, permissions]);
  const favorites = useFavorites(focus, menu);

  useEffect(() => {
    let cancelled = false;
    apiFetch<Dashboard>("/v1/dashboard")
      .then((response) => { if (!cancelled) { setData(response); setError(""); } })
      .catch(() => { if (!cancelled) setError("No se pudo cargar tu inicio."); });
    return () => { cancelled = true; };
  }, [reload]);

  const isAdmin = can("tenant.manage");
  useEffect(() => {
    if (accessLoading || !isAdmin) return;
    let cancelled = false;
    apiFetch<{ completed: boolean; current_step: number; dismissed: boolean }>("/v1/onboarding/status")
      .then((res) => { if (!cancelled) setOnboarding(res); })
      .catch(() => {});
    return () => { cancelled = true; };
  }, [accessLoading, isAdmin]);

  async function exportPending(rows: DashboardAttention[], format: "xlsx" | "csv") {
    setExporting(true);
    try {
      if (format === "xlsx") await exportXlsx("por-atender", "Por atender", PENDING_EXPORT, rows);
      else exportCsv("por-atender", PENDING_EXPORT, rows);
    } catch {
      toast("No se pudo exportar.", "danger");
    } finally {
      setExporting(false);
    }
  }

  if (error) return <Screen><Card><LoadError text={error} onRetry={() => setReload((n) => n + 1)} /></Card></Screen>;

  if (!data || accessLoading) {
    return (
      <Screen>
        <div className="mb-6 h-[52px] max-w-[420px] animate-pulse rounded-lg bg-[var(--app-surface-muted)]" aria-busy="true" />
        <div className="mb-5 h-[96px] animate-pulse rounded-lg bg-[var(--app-surface-muted)]" />
        <div className="grid gap-5 xl:grid-cols-[minmax(0,7fr)_minmax(0,6fr)]">
          {[0, 1].map((n) => <div key={n} className="h-[280px] animate-pulse rounded-lg bg-[var(--app-surface-muted)]" />)}
        </div>
      </Screen>
    );
  }

  const { hero } = data;
  const pending = byUrgency(data.attention);
  const shown = allPending ? pending : pending.slice(0, PENDING_SHOWN);
  const urgent = pending.filter((item) => item.tone === "danger").length;
  const actions = quickActions(focus, can, modules);
  const stages = stagesOf(data.kpis, data.attention, can("billing.view") && modules.includes("FINANZAS"), kpiValue);
  const used = new Set(stages.map((stage) => stage.key));
  const figures = data.kpis.filter((kpi) => !used.has(kpi.key));
  const order = CHART_ORDER[focus];
  const rank = (key: string) => (order.includes(key) ? order.indexOf(key) : order.length);
  const sorted = [...data.charts].sort((a, b) => Number(a.locked) - Number(b.locked) || Number(isEmpty(a)) - Number(isEmpty(b)) || rank(a.key) - rank(b.key));
  // Con muchos pendientes, dos gráficos al costado para que las columnas queden parejas.
  const beside = sorted.slice(0, Math.min(pending.length, PENDING_SHOWN) >= 6 && sorted[1] && !sorted[1].locked && !isEmpty(sorted[1]) ? 2 : 1);
  // Los que aún no tienen datos no ocupan sitio: al costado queda uno para que se sepa qué saldrá ahí.
  const charts = sorted.slice(beside.length).filter((chart) => !chart.locked && !isEmpty(chart));
  const connections = data.health?.rows.filter((row) => row.status !== "UNAVAILABLE") ?? [];

  const summary = !pending.length ? "No tienes nada pendiente."
    : `Tienes ${pending.length === 1 ? "un asunto" : `${pending.length} asuntos`} por atender${urgent ? `, ${urgent === pending.length ? (urgent === 1 ? "y es urgente" : "todos urgentes") : urgent === 1 ? "uno urgente" : `${urgent} urgentes`}` : ""}.`;

  const pendingCard: ReactNode = (
    <Card title="Por atender" flush>
      {pending.length ? (
        <ul className="mt-2 divide-y divide-[color:var(--app-border)] border-t border-[color:var(--app-border)]">
          {shown.map((item) => <li key={item.key}><PendingRow item={item} /></li>)}
        </ul>
      ) : (
        <p className="app-muted flex items-center gap-2 px-5 pb-6 pt-4 text-[14px]">
          <CheckCircle2 size={18} className="shrink-0 text-[color:var(--p-success-text)]" aria-hidden="true" /> Estás al día. Lo nuevo aparecerá aquí.
        </p>
      )}
      {pending.length > 0 && (
        <div className="flex flex-wrap items-center justify-between gap-2 border-t border-[color:var(--app-border)] px-3.5 py-2">
          <ExportButtons total={pending.length} busy={exporting} onExport={(format) => exportPending(pending, format)} />
          {pending.length > PENDING_SHOWN && (
            <button type="button" onClick={() => setAllPending((value) => !value)} className="cursor-pointer px-1.5 text-[13px] font-medium text-[color:var(--p-brand-text)] hover:underline">
              {allPending ? "Ver menos" : `Ver los ${pending.length}`}
            </button>
          )}
        </div>
      )}
    </Card>
  );

  return (
    <Screen>
      <div className="mb-5 flex flex-wrap items-end justify-between gap-x-6 gap-y-4">
        <div className="min-w-0">
          <h1 className="text-[22px] font-semibold leading-tight sm:text-[26px]">{greeting()}, {hero.name.split(" ")[0]}</h1>
          <p className="app-muted mt-1 text-[14px]">{today()}. {summary}</p>
        </div>
        {actions.length > 0 && (
          <div className="flex flex-wrap items-center gap-2 max-sm:w-full">
            {actions.map((action, index) => (
              <Link key={action.href} href={action.href} className={`${btnClass(index === 0 ? "primary" : "secondary")} ${index === 0 ? "order-last max-sm:order-first max-sm:w-full max-sm:justify-center" : "max-sm:flex-1 max-sm:justify-center"}`}>
                {index === 0 && !action.href.startsWith("/campo") && <Plus size={16} aria-hidden="true" />} {action.label}
              </Link>
            ))}
          </div>
        )}
      </div>

      {onboarding && !onboarding.completed && !onboarding.dismissed && (
        <div className="app-surface mb-5 flex flex-wrap items-center gap-x-5 gap-y-3 rounded-lg border border-[color:var(--app-border)] px-5 py-3.5">
          <div className="min-w-0 flex-[1_1_300px]">
            <p className="text-[14px] font-semibold">Termina de preparar tu empresa</p>
            <p className="app-muted text-[13px]">Vas en el paso {onboarding.current_step} de 7: sedes, equipo, servicios, comprobantes y bancos.</p>
          </div>
          <span role="progressbar" aria-label="Avance de la puesta en marcha" aria-valuemin={0} aria-valuemax={7} aria-valuenow={onboarding.current_step - 1} className="flex w-[154px] gap-1">
            {[1, 2, 3, 4, 5, 6, 7].map((step) => <i key={step} className={`h-1.5 flex-1 rounded-sm ${step < onboarding.current_step ? "bg-[var(--p-accent)]" : "bg-[var(--p-neutral-soft)]"}`} />)}
          </span>
          <Link href="/bienvenida" className={btnClass("secondary")}>Continuar</Link>
        </div>
      )}

      {stages.length > 0 && <Pipeline stages={stages} />}

      {beside.length ? (
        <div className="grid items-start gap-x-5 xl:grid-cols-[minmax(0,7fr)_minmax(0,6fr)]">
          {pendingCard}
          <div className="min-w-0">{beside.map((chart) => <ChartCard key={chart.key} chart={chart} />)}</div>
        </div>
      ) : pendingCard}

      <Tools menu={menu} favorites={favorites.hrefs} onToggle={favorites.toggle} />

      {(figures.length > 0 || charts.length > 0) && (
        <section aria-labelledby="home-figures">
          <h2 id="home-figures" className="mb-2.5 text-[15px] font-semibold">{focus === "direccion" ? "Cómo va el negocio" : "Tus resultados"}</h2>
          {figures.length > 0 && (
            <Kpis>
              {figures.map((kpi) => (
                <Kpi
                  key={kpi.key} label={kpiLabel(kpi)}
                  value={kpi.locked ? <Lock size={18} className="app-muted my-1" aria-label={NOT_IN_PLAN} /> : kpi.href ? <Link href={kpi.href} className="hover:underline">{kpiValue(kpi)}</Link> : kpiValue(kpi)}
                  sub={kpi.locked ? NOT_IN_PLAN : kpiDetail(kpi)}
                />
              ))}
            </Kpis>
          )}
          {charts.length > 0 && <div className={`grid items-start gap-x-5 ${charts.length > 1 ? "lg:grid-cols-2" : ""}`}>{charts.map((chart) => <ChartCard key={chart.key} chart={chart} />)}</div>}
        </section>
      )}

      {connections.length > 0 && (
        <Card title="Conexión con otros sistemas">
          <ul>
            {connections.map((row) => (
              <li key={row.name} className="flex items-center gap-2.5 border-b border-[color:var(--app-border)] py-2 text-[13.5px] last:border-b-0">
                <span aria-hidden="true" className={`h-2 w-2 shrink-0 rounded-full ${row.status === "ACTIVE" ? "bg-[var(--p-success)]" : row.status === "ERROR" ? "bg-[var(--p-danger-text)]" : "bg-[var(--p-muted-text)]"}`} />
                <span className="flex-1">{row.name}</span>
                <span className="app-muted text-[13px]">{row.detail ?? (row.status === "ACTIVE" ? "Funcionando" : row.status === "ERROR" ? "Con error" : "En pausa")}</span>
              </li>
            ))}
          </ul>
        </Card>
      )}

      {data.recent && data.recent.length > 0 && (
        <Card title="Últimos movimientos" actions={<Link href="/audit" className="text-[13px] font-medium text-[color:var(--p-brand-text)] hover:underline">Ver historial</Link>}>
          <ul>
            {data.recent.map((row) => (
              <li key={row.id} className="flex flex-wrap items-baseline justify-between gap-x-4 border-b border-[color:var(--app-border)] py-2 text-[13.5px] last:border-b-0">
                <span className="min-w-0"><b className="font-semibold">{row.actor}</b> <span className="app-muted">{row.action}</span></span>
                <time dateTime={row.at} className="app-muted shrink-0 text-[12.5px]">{when(row.at)}</time>
              </li>
            ))}
          </ul>
        </Card>
      )}

      {data.scope.some((item) => item.scope !== "Toda la empresa") && (
        <p className="app-muted text-[12.5px]">
          Lo que ves aquí: {data.scope.map((item) => `${item.label.replace(/^OT$/, "Órdenes de trabajo").toLowerCase()}, ${SCOPE_WORDS[item.scope] ?? item.scope.toLowerCase()}`).join("; ")}.
        </p>
      )}
      {toasts}
    </Screen>
  );
}
