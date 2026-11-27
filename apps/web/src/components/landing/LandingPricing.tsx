"use client";

import React, { useState, useEffect } from "react";
import { apiFetch } from "@/lib/api";
import type { SaasPlan, BillingPeriod } from "@/types/saas-plan";

interface LandingPricingProps {
  onSelectPlan: (plan: SaasPlan, period: BillingPeriod, isTrial: boolean) => void;
}

export function LandingPricing({ onSelectPlan }: LandingPricingProps) {
  const [plans, setPlans] = useState<SaasPlan[]>([]);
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
      }
    }
    fetchPlans();
  }, []);

  const handlePlanClick = (cardType: "Servicios" | "Empresa" | "Corporativo", isTrial: boolean = false) => {
    let matchedPlan = plans.find((p) => {
      if (cardType === "Servicios") return p.code === "BASE" || p.name.toLowerCase().includes("base") || p.name.toLowerCase().includes("servicios");
      if (cardType === "Empresa") return p.code === "PRO" || p.name.toLowerCase().includes("pro") || p.name.toLowerCase().includes("empresa");
      if (cardType === "Corporativo") return p.code === "ENTERPRISE" || p.name.toLowerCase().includes("enterprise") || p.name.toLowerCase().includes("corp");
      return false;
    });

    if (!matchedPlan) {
      matchedPlan = {
        id: cardType === "Servicios" ? "servicios" : cardType === "Empresa" ? "empresa" : "corporativo",
        code: cardType.toUpperCase(),
        name: `Plan ${cardType}`,
        monthly_price: cardType === "Servicios" ? 299 : cardType === "Empresa" ? 499 : 0,
        annual_price: cardType === "Servicios" ? 2990 : cardType === "Empresa" ? 4990 : 0,
        currency: "USD",
        has_trial: true,
        trial_days: 30,
        active: true,
        is_public: true,
        limits: cardType === "Servicios" ? { users: 15 } : cardType === "Empresa" ? { users: 50 } : {},
        modules: {},
      } as SaasPlan;
    }

    onSelectPlan(matchedPlan, billingPeriod, isTrial);
  };

  const isAnnual = billingPeriod === "ANNUAL";

  return (
    <section data-block="precios" data-name="Precios" className="sec" id="precios">
      <div className="wrap">
        <div className="sec-head split">
          <div style={{ display: "flex", flexDirection: "column", gap: "14px" }}>
            <span className="eyebrow">Precios</span>
            <h2>Planes claros, sin cobro por comprobante</h2>
            <p>Precios transparentes facturados en dólares o soles, con soporte y actualizaciones continuas.</p>
          </div>
          <div className="bill" role="group" aria-label="Periodo de facturación">
            <button
              type="button"
              aria-pressed={!isAnnual}
              onClick={() => setBillingPeriod("MONTHLY")}
            >
              Mensual
            </button>
            <button
              type="button"
              aria-pressed={isAnnual}
              onClick={() => setBillingPeriod("ANNUAL")}
            >
              Anual <small>2 meses gratis</small>
            </button>
          </div>
        </div>

        <div className="plans">
          {/* Tarjeta 1: Servicios */}
          <article className="plan" data-plan="Servicios">
            <div className="plan-top">
              <span className="plan-n">Servicios</span>
              <p className="plan-d">Para empresas de 10 a 30 colaboradores que ordenan su operación y facturación.</p>
              <div>
                <div className="price">
                  <b className="num">{isAnnual ? "$249" : "$299"}</b>
                  <small>/ mes + IGV</small>
                </div>
                <div className="price-note">
                  {isAnnual ? "Facturación anual ($2,988/año · 2 meses gratis)" : "Facturación mes a mes sin permanencia"}
                </div>
              </div>
              <div className="plan-actions">
                <button
                  className="btn btn-primary"
                  type="button"
                  onClick={() => handlePlanClick("Servicios", false)}
                >
                  Contratar plan
                </button>
                <button
                  className="btn btn-secondary"
                  type="button"
                  data-open="m-cita"
                >
                  <span className="ms">calendar_month</span>
                  Agendar cita
                </button>
              </div>
            </div>
            <div className="plan-body">
              <span className="k">INCLUYE</span>
              <ul>
                <li>
                  <span className="ms">check</span>
                  <span><b>Hasta 15 usuarios</b> · 1 razón social</span>
                </li>
                <li>
                  <span className="ms">check</span>
                  <span>CRM, contratos básicos y órdenes de servicio</span>
                </li>
                <li>
                  <span className="ms">check</span>
                  <span>Inventario y almacén</span>
                </li>
                <li>
                  <span className="ms">check</span>
                  <span>Facturación electrónica ilimitada</span>
                </li>
                <li>
                  <span className="ms">check</span>
                  <span>Cobranzas con recordatorios</span>
                </li>
                <li>
                  <span className="ms">check</span>
                  <span>Personal: costo por hora y ausencias</span>
                </li>
                <li>
                  <span className="ms">check</span>
                  <span>Soporte por chat y correo, L–V</span>
                </li>
              </ul>
            </div>
          </article>

          {/* Tarjeta 2: Empresa (Destacada) */}
          <article className="plan feat" data-plan="Empresa">
            <div className="plan-top">
              <span className="plan-flag">MÁS ELEGIDO</span>
              <span className="plan-n">Empresa</span>
              <p className="plan-d">Para empresas con varias sedes, personal en campo y contabilidad propia.</p>
              <div>
                <div className="price">
                  <b className="num">{isAnnual ? "$416" : "$499"}</b>
                  <small>/ mes + IGV</small>
                </div>
                <div className="price-note">
                  {isAnnual ? "Facturación anual ($4,992/año · 2 meses gratis)" : "Facturación mes a mes sin permanencia"}
                </div>
              </div>
              <div className="plan-actions">
                <button
                  className="btn btn-dark"
                  type="button"
                  onClick={() => handlePlanClick("Empresa", false)}
                >
                  Contratar plan
                </button>
                <button
                  className="btn btn-line-w"
                  type="button"
                  data-open="m-cita"
                >
                  <span className="ms">calendar_month</span>
                  Agendar cita
                </button>
              </div>
            </div>
            <div className="plan-body">
              <span className="k">TODO SERVICIOS, MÁS</span>
              <ul>
                <li>
                  <span className="ms">check</span>
                  <span><b>Hasta 50 usuarios</b> · 3 razones sociales</span>
                </li>
                <li>
                  <span className="ms">check</span>
                  <span>Contratos con SLA, bolsas y penalidades</span>
                </li>
                <li>
                  <span className="ms">check</span>
                  <span>Tesorería, conciliación y pagos masivos</span>
                </li>
                <li>
                  <span className="ms">check</span>
                  <span>Activos fijos y multimoneda</span>
                </li>
                <li>
                  <span className="ms">check</span>
                  <span>Integración con su sistema contable</span>
                </li>
                <li>
                  <span className="ms">check</span>
                  <span>Envío a su proveedor de planilla</span>
                </li>
                <li>
                  <span className="ms">check</span>
                  <span>Soporte prioritario por teléfono</span>
                </li>
              </ul>
            </div>
          </article>

          {/* Tarjeta 3: Corporativo */}
          <article className="plan" data-plan="Corporativo">
            <div className="plan-top">
              <span className="plan-n">Corporativo</span>
              <p className="plan-d">Para grupos empresariales o integradores que revenden con su propia marca.</p>
              <div>
                <div className="price">
                  <b className="num">A cotizar</b>
                </div>
                <div className="price-note">
                  Según usuarios, sedes e infraestructura
                </div>
              </div>
              <div className="plan-actions">
                <button
                  className="btn btn-primary"
                  type="button"
                  data-open="m-cita"
                >
                  Solicitar cotización
                </button>
                <button
                  className="btn btn-secondary"
                  type="button"
                  data-open="m-cita"
                >
                  <span className="ms">calendar_month</span>
                  Agendar cita
                </button>
              </div>
            </div>
            <div className="plan-body">
              <span className="k">TODO EMPRESA, MÁS</span>
              <ul>
                <li>
                  <span className="ms">check</span>
                  <span><b>Usuarios y empresas sin tope</b></span>
                </li>
                <li>
                  <span className="ms">check</span>
                  <span>Base de datos dedicada</span>
                </li>
                <li>
                  <span className="ms">check</span>
                  <span>Marca blanca: dominio, logo y colores</span>
                </li>
                <li>
                  <span className="ms">check</span>
                  <span>Integración con sistemas existentes</span>
                </li>
                <li>
                  <span className="ms">check</span>
                  <span>Gerente de cuenta asignado</span>
                </li>
                <li>
                  <span className="ms">check</span>
                  <span>Capacitación técnica para su equipo</span>
                </li>
              </ul>
            </div>
          </article>
        </div>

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
              <small>Plan Empresa / Corporativo</small>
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
