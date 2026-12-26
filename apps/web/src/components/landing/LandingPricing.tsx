"use client";

import { useEffect, useState } from "react";
import { apiFetch } from "@/lib/api";
import type { SaasPlan, BillingPeriod } from "@/types/saas-plan";
import { T } from "./LandingContent";

/** Nombre corto de cada módulo, para cuando un plan incluye solo una parte de la fila. */
const MODULE_NAMES: Record<string, string> = {
  CLIENTES: "Clientes", SERVICIOS: "Catálogo de servicios", COTIZACIONES: "Cotizaciones", CONTRATOS: "Contratos",
  AGENDA: "Agenda", DOCUMENTOS: "Documentos", PORTAL: "Portal de clientes",
  ORDENES_TRABAJO: "Órdenes de servicio", PROYECTOS: "Proyectos", TIMESHEETS: "Horas",
  FINANZAS: "Facturación y cobranzas", CONTABILIDAD: "Bancos y contabilidad",
  CRM: "CRM", COMPRAS: "Compras", INVENTARIO: "Inventario", ACTIVOS: "Activos", PERSONAL: "Personal",
  SOPORTE: "Mesa de ayuda", INTEGRACIONES: "Integraciones",
};

/** Filas de la tabla: cada una resume varios módulos del plan. */
const ROWS: { label: string; modules: string[] }[] = [
  { label: "Clientes, cotizaciones, contratos y bolsas de horas", modules: ["CLIENTES", "SERVICIOS", "COTIZACIONES", "CONTRATOS"] },
  { label: "Agenda, documentos y portal de clientes", modules: ["AGENDA", "DOCUMENTOS", "PORTAL"] },
  { label: "Órdenes de servicio, proyectos y horas", modules: ["ORDENES_TRABAJO", "PROYECTOS", "TIMESHEETS"] },
  { label: "Facturación electrónica, cobranzas y bancos", modules: ["FINANZAS", "CONTABILIDAD"] },
  { label: "CRM, compras, inventario, activos y personal", modules: ["CRM", "COMPRAS", "INVENTARIO", "ACTIVOS", "PERSONAL"] },
  { label: "Mesa de ayuda con SLA, Concar, Siscont y API", modules: ["SOPORTE", "INTEGRACIONES"] },
];

/**
 * Usuarios que se anunciaban para un plan sin límite cargado en la consola. En cuanto el plan tenga su
 * límite (Consola → Planes), manda ese. Los demás planes sin límite dicen «Consúltenos».
 */
const ANNOUNCED_USERS: Record<string, number> = { PRO: 50 };

/** Lo que marca quien no sabe qué plan elegir, y los módulos que eso exige. */
const NEEDS: { key: string; label: string; modules: string[] }[] = [
  { key: "campo", label: "Técnicos en campo", modules: ["ORDENES_TRABAJO"] },
  { key: "facturar", label: "Facturar y cobrar", modules: ["FINANZAS"] },
  { key: "proyectos", label: "Proyectos y horas", modules: ["PROYECTOS", "TIMESHEETS"] },
  { key: "inventario", label: "Inventario y compras", modules: ["INVENTARIO", "COMPRAS"] },
  { key: "soporte", label: "Mesa de ayuda", modules: ["SOPORTE"] },
  { key: "contable", label: "Conexión con Concar o Siscont", modules: ["INTEGRACIONES"] },
];

const has = (plan: SaasPlan, module: string) => Boolean(plan.modules?.[module]);

/** El plan más económico que incluye todo lo marcado; null si no hay nada marcado o ninguno alcanza. */
function suggest(plans: SaasPlan[], needs: string[]): SaasPlan | null {
  if (needs.length === 0) return null;
  const modules = NEEDS.filter((n) => needs.includes(n.key)).flatMap((n) => n.modules);
  return [...plans]
    .sort((a, b) => Number(a.monthly_price ?? 0) - Number(b.monthly_price ?? 0))
    .find((p) => modules.every((m) => has(p, m))) ?? null;
}

const symbolOf = (currency?: string) => (currency?.toUpperCase() === "USD" ? "US$" : "S/");
const money = (value: string | number | null | undefined) => Math.round(Number(value ?? 0)).toLocaleString("en-US");
const shortName = (plan: SaasPlan) => plan.name.replace(/^plan\s+/i, "");

function usersOf(plan: SaasPlan): number | null {
  const limits = plan.limits as Record<string, number | null | undefined> | undefined;
  return Number(limits?.users ?? limits?.max_users ?? ANNOUNCED_USERS[plan.code] ?? 0) || null;
}

function Included({ plan, modules }: { plan: SaasPlan; modules: string[] }) {
  const on = modules.filter((m) => has(plan, m));
  if (on.length === modules.length) return <>Incluido</>;
  if (on.length === 0) return <span className="no">No incluye</span>;
  return <>{on.map((m, i) => <span key={m}>{i > 0 && ", "}<span>{MODULE_NAMES[m] ?? m}</span></span>)}</>;
}

interface LandingPricingProps {
  onSelectPlan: (plan: SaasPlan, period: BillingPeriod, isTrial: boolean) => void;
}

/** Planes de la consola en una sola tabla, para compararlos fila por fila. */
export function LandingPricing({ onSelectPlan }: LandingPricingProps) {
  const [plans, setPlans] = useState<SaasPlan[] | null>(null);
  const [period, setPeriod] = useState<BillingPeriod>("MONTHLY");
  const [needs, setNeeds] = useState<string[]>([]);
  // En el celular se ve un plan a la vez; en pantallas anchas, todos.
  const [picked, setPicked] = useState<string | null>(null);
  const annual = period === "ANNUAL";

  useEffect(() => {
    let cancelled = false;
    apiFetch<SaasPlan[]>("/v1/saas-plans")
      .then((data) => { if (!cancelled) setPlans(Array.isArray(data) ? data : []); })
      .catch((err) => {
        console.error("No se pudieron cargar los planes de la API", err);
        if (!cancelled) setPlans([]);
      });
    return () => { cancelled = true; };
  }, []);

  const featured = (plan: SaasPlan, i: number) => plan.code === "PRO" || (i === 1 && !plans?.some((p) => p.code === "PRO"));

  const suggested = suggest(plans ?? [], needs);
  const visible = picked ?? (plans?.find(featured) ?? plans?.[0])?.id ?? null;
  const toggleNeed = (key: string) => {
    const next = needs.includes(key) ? needs.filter((k) => k !== key) : [...needs, key];
    setNeeds(next);
    const best = suggest(plans ?? [], next);
    if (best) setPicked(best.id);
  };
  const cell = (plan: SaasPlan, i: number) =>
    [suggested ? (suggested.id === plan.id ? "best" : "") : featured(plan, i) ? "feat" : "", plan.id === visible ? "" : "off"].filter(Boolean).join(" ") || undefined;
  const solid = (plan: SaasPlan, i: number) => (suggested ? suggested.id === plan.id : featured(plan, i));

  return (
    <section data-block="precios" data-name="Planes" className="lp-sec lp-tint" id="precios">
      <div className="lp-wrap">
        <div className="lp-plans-head">
          <div className="lp-head">
            <h2><T k="precios.title">Planes sin cobro por comprobante</T></h2>
            <p><T k="precios.sub">El plan mensual no tiene permanencia y puede exportar sus datos cuando quiera.</T></p>
          </div>
          <div className="lp-period" role="group" aria-label="Periodo de facturación">
            <button type="button" aria-pressed={!annual} onClick={() => setPeriod("MONTHLY")}>Mensual</button>
            <button type="button" aria-pressed={annual} onClick={() => setPeriod("ANNUAL")}>Anual, 2 meses gratis</button>
          </div>
        </div>

        {plans && plans.length > 1 && (
          <fieldset className="lp-needs">
            <legend><T k="precios.needs">¿No sabe cuál elegir? Marque lo que necesita</T></legend>
            <div>
              {NEEDS.map((n) => (
                <label key={n.key}><input type="checkbox" checked={needs.includes(n.key)} onChange={() => toggleNeed(n.key)} /><span>{n.label}</span></label>
              ))}
            </div>
            <p role="status">
              {suggested && <><span>Le corresponde el plan</span> <b>{shortName(suggested)}</b><span>, el más económico con todo lo que marcó.</span></>}
              {needs.length > 0 && !suggested && <span>Ningún plan reúne todo lo que marcó. Agende una demo y lo vemos con usted.</span>}
            </p>
          </fieldset>
        )}

        {plans === null && <div className="lp-plans-box lp-plans-wait" aria-busy="true"><p>Cargando planes…</p></div>}
        {plans?.length === 0 && (
          <div className="lp-plans-box lp-plans-wait">
            <p>No pudimos cargar los planes en este momento. Escríbanos a ventas@intelectaerp.com o agende una demo.</p>
          </div>
        )}
        {plans && plans.length > 1 && (
          <div className="lp-plan-tabs" role="group" aria-label="Plan que se muestra">
            {plans.map((plan) => <button key={plan.id} type="button" aria-pressed={plan.id === visible} onClick={() => setPicked(plan.id)}>{shortName(plan)}</button>)}
          </div>
        )}
        {plans && plans.length > 0 && (
          <div className="lp-plans-box" tabIndex={0} role="region" aria-label="Comparación de planes">
            <table className="lp-plans">
              <thead>
                <tr>
                  <th scope="col">Más IGV. Precios por empresa.</th>
                  {plans.map((plan, i) => (
                    <th key={plan.id} scope="col" className={cell(plan, i)}>
                      <div>
                        <span className="n">{shortName(plan)}{suggested?.id === plan.id && <em>Le corresponde</em>}</span>
                        <span className="p">{symbolOf(plan.currency)} {money(annual ? plan.annual_price : plan.monthly_price)}</span>
                        <span className="per">{annual ? "al año" : "al mes"}</span>
                        <button type="button" className={`lp-btn ${solid(plan, i) ? "lp-btn-solid" : "lp-btn-line"}`} onClick={() => onSelectPlan(plan, period, false)}>
                          <span>Contratar</span> <span>{shortName(plan)}</span>
                        </button>
                        {plan.has_trial && (
                          <span className="try">
                            <button type="button" className="lp-link" onClick={() => onSelectPlan(plan, period, true)}>
                              <span>Probar</span> {plan.trial_days || 30} <span>días</span>
                            </button>
                            {!plan.requires_payment_upfront && <small>Sin tarjeta</small>}
                          </span>
                        )}
                      </div>
                    </th>
                  ))}
                </tr>
              </thead>
              <tbody>
                <tr>
                  <th scope="row">Usuarios</th>
                  {plans.map((plan, i) => {
                    const users = usersOf(plan);
                    return <td key={plan.id} className={cell(plan, i)}>{users ? <><span>Hasta</span> {users}</> : "Consúltenos"}</td>;
                  })}
                </tr>
                {ROWS.map((row) => (
                  <tr key={row.label}>
                    <th scope="row">{row.label}</th>
                    {plans.map((plan, i) => <td key={plan.id} className={cell(plan, i)}><Included plan={plan} modules={row.modules} /></td>)}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        <p>
          <T k="precios.extra">Se puede sumar usuarios, otra razón social o una implementación asistida.</T>{" "}
          <button type="button" className="lp-link" data-open="m-demo">Pedir una cotización</button>
        </p>
      </div>
    </section>
  );
}
