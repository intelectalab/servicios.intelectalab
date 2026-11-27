"use client";

import React, { useState, useEffect } from "react";
import { apiFetch } from "@/lib/api";
import type { SaasPlan, SelectedPlan, BillingPeriod } from "@/types/saas-plan";

const MODULE_NAMES: Record<string, string> = {
  ORDENES_TRABAJO: "Órdenes de servicio y técnicos en campo",
  CONTRATOS: "Contratos con SLA y bolsa de horas",
  SERVICIOS: "Catálogo de servicios y tarifarios",
  INVENTARIO: "Inventario y almacén móvil en furgón",
  COTIZACIONES: "Cotizaciones y propuestas comerciales",
  CLIENTES: "Gestión de clientes, contactos y sedes",
  PORTAL: "Portal de clientes con firma digital en móvil",
  FINANZAS: "Facturación electrónica UBL 2.1 y cobranzas",
  CONTABILIDAD: "Conciliación bancaria y asientos contables",
  PERSONAL: "Personal: costo por hora y ausencias",
  ACTIVOS: "Activos fijos y mantenimientos",
  COMPRAS: "Compras y cuentas por pagar",
  TIMESHEETS: "Hojas de tiempo (timesheets)",
  CRM: "CRM de oportunidades comerciales",
  AGENDA: "Agenda y programación de cuadrillas",
  INTEGRACIONES: "Integración con Concar, Siscont y API",
  SOPORTE: "Tickets y mesa de ayuda con SLA",
  DOCUMENTOS: "Gestión documental y adjuntos"
};

interface LandingPricingProps {
  onSelectPlan: (plan: SaasPlan, period: BillingPeriod, isTrial: boolean) => void;
}

export function LandingPricing({ onSelectPlan }: LandingPricingProps) {
  const [plans, setPlans] = useState<SaasPlan[]>([]);
  const [loading, setLoading] = useState<boolean>(true);
  const [billingPeriod, setBillingPeriod] = useState<BillingPeriod>("MONTHLY");

  useEffect(() => {
    async function fetchPlans() {
      try {
        const data = await apiFetch<SaasPlan[]>("/v1/saas-plans");
        if (Array.isArray(data) && data.length > 0) {
          setPlans(data);
        }
      } catch (err) {
        console.error("No se pudieron cargar los planes de la API", err);
      } finally {
        setLoading(false);
      }
    }
    fetchPlans();
  }, []);

  const getCurrencySymbol = (currency?: string) => {
    return currency?.toUpperCase() === "USD" ? "$" : "S/";
  };

  return (
    <section data-block="precios" data-name="Precios" className="sec" id="precios">
      <div className="wrap">
        <div className="sec-head split">
          <div style={{ display: "flex", flexDirection: "column", gap: "14px" }}>
            <span className="eyebrow">Precios</span>
            <h2>Planes claros, sin cobro por comprobante</h2>
            <p>Precios transparentes facturados en la moneda de tu empresa, con soporte y actualizaciones continuas.</p>
          </div>
          <div className="bill" role="group" aria-label="Periodo de facturación">
            <button
              type="button"
              aria-pressed={billingPeriod === "MONTHLY"}
              onClick={() => setBillingPeriod("MONTHLY")}
            >
              Mensual
            </button>
            <button
              type="button"
              aria-pressed={billingPeriod === "ANNUAL"}
              onClick={() => setBillingPeriod("ANNUAL")}
            >
              Anual <small>2 meses gratis</small>
            </button>
          </div>
        </div>

        {loading ? (
          <div className="plans" style={{ opacity: 0.6 }}>
            {[1, 2, 3].map((n) => (
              <article key={n} className="plan" style={{ minHeight: "420px" }}>
                <div className="plan-top">
                  <span className="plan-n">Cargando planes...</span>
                  <div className="price"><b className="num">...</b></div>
                </div>
              </article>
            ))}
          </div>
        ) : (
          <div className="plans">
            {plans.map((plan, index) => {
              const isFeatured = index === 1 || plan.code === "PRO";
              const rawPrice = billingPeriod === "ANNUAL" ? plan.annual_price : plan.monthly_price;
              const priceNum = rawPrice ? Number(rawPrice) : 0;
              const monthlyDisplay = billingPeriod === "ANNUAL"
                ? Math.round(priceNum / 12)
                : Math.round(priceNum);
              const symbol = getCurrencySymbol(plan.currency);

              // Filter active modules
              const activeModules = Object.entries(plan.modules || {})
                .filter(([_, enabled]) => Boolean(enabled))
                .map(([mod]) => mod);

              // Max users limit
              const maxUsers = plan.limits?.users || plan.limits?.max_users || (isFeatured ? 50 : 15);
              const maxClients = plan.limits?.clients;

              return (
                <article
                  key={plan.id}
                  className={`plan ${isFeatured ? "feat" : ""}`}
                >
                  <div className="plan-top">
                    {isFeatured && <span className="plan-flag">Más elegido</span>}
                    <span className="plan-n">{plan.name}</span>
                    <p className="plan-d">
                      {plan.description || "Para empresas que ordenan su operación, campo y facturación."}
                    </p>
                    <div>
                      <div className="price">
                        <b className="num">
                          {symbol}{monthlyDisplay}
                        </b>
                        <small>/ mes + IGV</small>
                      </div>
                      <div className="price-note">
                        {billingPeriod === "ANNUAL"
                          ? `Facturación anual (${symbol}${Math.round(priceNum)}/año · 2 meses gratis)`
                          : "Facturación mes a mes sin permanencia"}
                      </div>
                    </div>
                    <div className="plan-actions">
                      <button
                        className={`btn ${isFeatured ? "btn-dark" : "btn-primary"}`}
                        type="button"
                        onClick={() => onSelectPlan(plan, billingPeriod, false)}
                      >
                        Contratar plan
                      </button>
                      <button
                        className={`btn ${isFeatured ? "btn-line-w" : "btn-secondary"}`}
                        type="button"
                        onClick={() => onSelectPlan(plan, billingPeriod, true)}
                      >
                        <span className="ms">rocket_launch</span>
                        {plan.has_trial ? `Prueba ${plan.trial_days || 30} días` : "Ver demo"}
                      </button>
                    </div>
                  </div>

                  <div className="plan-body">
                    <span className="k">Módulos y características incluidas</span>
                    <ul>
                      <li>
                        <span className="ms">check</span>
                        <span>
                          <b>Hasta {maxUsers} usuarios</b>
                          {maxClients ? ` · ${maxClients} clientes` : ""}
                        </span>
                      </li>
                      {activeModules.map((mod) => (
                        <li key={mod}>
                          <span className="ms">check</span>
                          <span>{MODULE_NAMES[mod] || mod.replace(/_/g, " ")}</span>
                        </li>
                      ))}
                      <li>
                        <span className="ms">check</span>
                        <span>Soporte técnico por chat y correo</span>
                      </li>
                    </ul>
                  </div>
                </article>
              );
            })}
          </div>
        )}

        <div className="addons">
          <div className="addon">
            <div>
              <b>Usuario adicional</b>
              <small>Para cualquier plan</small>
            </div>
            <strong>$9 / mes</strong>
          </div>
          <div className="addon">
            <div>
              <b>Razón social adicional</b>
              <small>Plan Profesional / Enterprise</small>
            </div>
            <strong>$79 / mes</strong>
          </div>
          <div className="addon">
            <div>
              <b>Implementación asistida</b>
              <small>Migración de datos y capacitación del equipo</small>
            </div>
            <strong>Desde $490</strong>
          </div>
        </div>

        <div className="plans-foot">
          <span>
            <span className="ms">credit_card_off</span>Prueba de 30 días sin tarjeta
          </span>
          <span>
            <span className="ms">download</span>Exporta tus datos cuando quieras
          </span>
          <span>
            <span className="ms">receipt</span>Factura electrónica por la suscripción
          </span>
          <span>
            <span className="ms">event_busy</span>Plan mensual sin permanencia
          </span>
        </div>
      </div>
    </section>
  );
}
