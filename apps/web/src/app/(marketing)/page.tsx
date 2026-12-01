"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { TenantRegisterModal } from "@/components/landing/TenantRegisterModal";
import { DemoVideoPlayer } from "@/components/landing/DemoVideoPlayer";
import { LandingPricing } from "@/components/landing/LandingPricing";
import { LandingBlogPosts } from "@/components/landing/LandingBlogPosts";
import type { SaasPlan, SelectedPlan, BillingPeriod } from "@/types/saas-plan";
import { initLanding } from "./landing-init";
import { applyLandingLang, savedLandingLang, type LandingLang } from "./landing-i18n";

export default function MarketingPage() {
  const [registerModalOpen, setRegisterModalOpen] = useState(false);
  const [selectedPlan, setSelectedPlan] = useState<SelectedPlan | null>(null);
  const [theme, setTheme] = useState<"light" | "dark">("light");
  const [lang, setLang] = useState<LandingLang>("es");

  const chooseLang = (next: LandingLang) => {
    setLang(next);
    applyLandingLang(next);
  };

  const handleSelectPlan = (plan: SaasPlan, period: BillingPeriod, isTrial: boolean) => {
    setSelectedPlan({
      ...plan,
      billingPeriod: period,
      isTrial,
    });
    setRegisterModalOpen(true);
  };

  useEffect(() => {
    async function start() {
    try {
      const saved = localStorage.getItem("theme");
      const docTheme = document.documentElement.dataset.theme;
      const initial = (saved === "dark" || saved === "light")
        ? saved
        : (docTheme === "dark" || docTheme === "light")
          ? docTheme
          : (window.matchMedia("(prefers-color-scheme: dark)").matches ? "dark" : "light");
      setTheme(initial as "light" | "dark");
      document.documentElement.dataset.theme = initial;
      document.documentElement.classList.toggle("dark", initial === "dark");
    } catch {
      // sin almacenamiento: tema del sistema
    }

    initLanding();
    // El idioma elegido en una visita anterior.
    if (savedLandingLang() === "en") {
      setLang("en");
      applyLandingLang("en");
    }
    }
    void start();
  }, []);

  const toggleTheme = () => {
    const next = theme === "dark" ? "light" : "dark";
    setTheme(next);
    if (typeof document !== "undefined") {
      document.documentElement.dataset.theme = next;
      document.documentElement.classList.toggle("dark", next === "dark");
      try {
        localStorage.setItem("theme", next);
      } catch (e) {}
    }
  };

  return (
    <div className="intelecta-landing-container" data-theme={theme}>
      {/* ================= ANNOUNCEMENT ================= */}
<div className="ann">
  <div className="wrap">
    <div className="ann-l">
      <span className="ann-tag">Nuevo</span>
      <span className="t">Inventario y almacén, bolsas de horas, pagos masivos e integración contable ya disponibles</span>
      <a href="#modulos">Ver novedades <span className="ms" style={{ fontSize: '15px' }}>arrow_forward</span></a>
    </div>
    <div className="ann-r">
      <span><span className="ms">schedule</span>Soporte L–V 8:00 a 18:00 (Lima)</span>
      <span><span className="ms">mail</span>ventas@intelectaerp.com</span>
    </div>
  </div>
</div>

{/* ================= HEADER ================= */}
<header className="top">
  <div className="wrap">
    <div className="hdr">
      <a className="logo" href="#top" aria-label="IntelectaERP inicio">
        <span className="logo-mark"><svg viewBox="0 0 24 24" fill="none" stroke="#fff" strokeWidth="2.4" strokeLinecap="square"><path d="M5 4v16M10 9v11M15 6v14"/></svg></span>
        <span className="logo-txt"><b>Intelecta<span>ERP</span></b><small>ERP para empresas de servicios</small></span>
      </a>
      <nav className="main" aria-label="Principal">
        <a className="navlink" href="#modulos">Módulos</a>
        <a className="navlink" href="#beneficios">Beneficios</a>
        <a className="navlink" href="#implementacion">Implementación</a>
        <a className="navlink" href="#precios">Precios</a>
        <a className="navlink" href="#faq">Preguntas</a>
        <Link className="navlink" href="/blog">Blog</Link>
      </nav>
      <div className="hdr-r">
        <div className="lang" role="group" aria-label="Idioma">
          <button
            type="button"
            aria-pressed={lang === "es"}
            onClick={() => chooseLang("es")}
            lang="es"
            title="Español"
          >
            ES
          </button>
          <button
            type="button"
            aria-pressed={lang === "en"}
            onClick={() => chooseLang("en")}
            lang="en"
            title="English"
          >
            EN
          </button>
        </div>
        <button
          className="btn-theme-toggle"
          id="theme-toggle"
          type="button"
          onClick={toggleTheme}
          aria-label={theme === "dark" ? "Cambiar a tema claro" : "Cambiar a tema oscuro"}
          title={theme === "dark" ? "Cambiar a tema claro" : "Cambiar a tema oscuro"}
        >
          <span className="ms theme-icon">
            {theme === "dark" ? "light_mode" : "dark_mode"}
          </span>
        </button>
        <a className="btn btn-ghost btn-sm portal" href="/login">Iniciar sesión</a>
        <button className="btn btn-orange btn-sm" type="button" data-open="m-demo">Solicitar demo</button>
        <button className="burger" type="button" aria-label="Abrir menú" aria-expanded="false" id="burger"><span className="ms">menu</span></button>
      </div>
    </div>
  </div>
  <div className="mnav" id="mnav" hidden>
    <div className="wrap">
      <a href="#demo">Video demo <span className="ms">chevron_right</span></a>
      <a href="#modulos">Módulos <span className="ms">chevron_right</span></a>
      <a href="#beneficios">Beneficios <span className="ms">chevron_right</span></a>
      <a href="#implementacion">Implementación <span className="ms">chevron_right</span></a>
      <a href="#precios">Precios <span className="ms">chevron_right</span></a>
      <a href="#faq">Preguntas frecuentes <span className="ms">chevron_right</span></a>
      <a href="#blog">Blog <span className="ms">chevron_right</span></a>
      <a href="/login">Iniciar sesión <span className="ms">login</span></a>
      <button className="btn btn-orange btn-block" type="button" data-open="m-demo">Solicitar demo</button>
    </div>
  </div>
</header>

<main id="top">
{/* ================= HERO ================= */}
<section className="hero">
  <div className="wrap">
    <div className="hero-grid">
      <div className="hero-copy">
        <span className="eyebrow">ERP en la nube · Perú</span>
        <h1>Controle cada orden, cada hora y cada <span className="u">comprobante SUNAT</span> en un solo sistema.</h1>
        <p className="hero-sub">IntelectaERP está hecho para consultoras, ingenierías, integradores y empresas de mantenimiento. Une la operación en campo con el inventario, la facturación, la cobranza y su sistema contable.</p>
        <div className="hero-cta">
          <button className="btn btn-orange" type="button" data-open="m-demo"><span className="ms">calendar_month</span>Agendar demo de 30 min</button>
          <a className="btn btn-secondary" href="#demo"><span className="ms">play_circle</span>Ver video de 4 min</a>
        </div>
        <div className="hero-checks">
          <span><span className="ms">check_circle</span>Prueba 30 días sin tarjeta</span>
          <span><span className="ms">check_circle</span>Operativo en 5 a 10 días</span>
          <span><span className="ms">check_circle</span>Migración asistida</span>
        </div>
      </div>

      <div className="hero-art">
        <div className="dash" aria-label="Vista previa del panel de IntelectaERP">
          <div className="dash-bar">
            <span className="dash-dots">
              <i style={{ background: '#FF5F56' }}></i>
              <i style={{ background: '#FFBD2E' }}></i>
              <i style={{ background: '#27C93F' }}></i>
            </span>
            <span className="dash-url">
              <span className="ms" style={{ fontSize: '12px', marginRight: '4px', verticalAlign: '-1px' }}>lock</span>
              app.intelectaerp.com/finanzas/rentabilidad
            </span>
            <span className="dash-co"><i></i>Servicios Andinos SAC</span>
          </div>
          <div className="dash-body">
            <div className="dash-side">
              <span><span className="ms">space_dashboard</span>Inicio</span>
              <span><span className="ms">engineering</span>Órdenes</span>
              <span><span className="ms">receipt</span>Facturación</span>
              <span className="on"><span className="ms">monitoring</span>Rentabilidad</span>
              <span><span className="ms">account_balance</span>Tesorería</span>
              <span><span className="ms">inventory_2</span>Inventario</span>
              <span><span className="ms">fact_check</span>SUNAT</span>
            </div>
            <div className="dash-main">
              <div className="kpis">
                <div className="kpi"><small>Margen bruto</small><b>34.2%</b><span>+2.4 pp</span></div>
                <div className="kpi"><small>Facturado (nov)</small><b>S/ 482,960</b><span>128 comprobantes</span></div>
                <div className="kpi"><small>Días de cobro</small><b>28</b><span>−6 días</span></div>
              </div>
              <div className="chart">
                <div className="chart-h"><b>Ingresos vs. costo por mes (S/ miles)</b><span className="legend"><span><i style={{ background: 'var(--navy)' }}></i>Ingreso</span><span><i style={{ background: 'var(--orange)' }}></i>Costo</span></span></div>
                <svg viewBox="0 0 420 116" role="img" aria-label="Ingresos y costos de junio a noviembre">
                  <g stroke="var(--line)" strokeWidth="1"><line x1="28" y1="14" x2="420" y2="14"/><line x1="28" y1="50" x2="420" y2="50"/><line x1="28" y1="86" x2="420" y2="86"/></g>
                  <g fontFamily="Inter, sans-serif" fontSize="9" fill="var(--ink-3)" textAnchor="end"><text x="22" y="17">500</text><text x="22" y="53">300</text><text x="22" y="89">100</text></g>
                  <g fill="var(--navy)"><rect x="42" y="46" width="20" height="58" rx="3" ry="3"/><rect x="106" y="40" width="20" height="64" rx="3" ry="3"/><rect x="170" y="43" width="20" height="61" rx="3" ry="3"/><rect x="234" y="30" width="20" height="74" rx="3" ry="3"/><rect x="298" y="22" width="20" height="82" rx="3" ry="3"/><rect x="362" y="18" width="20" height="86" rx="3" ry="3"/></g>
                  <g fill="var(--orange)"><rect x="66" y="64" width="20" height="40" rx="3" ry="3"/><rect x="130" y="60" width="20" height="44" rx="3" ry="3"/><rect x="194" y="62" width="20" height="42" rx="3" ry="3"/><rect x="258" y="54" width="20" height="50" rx="3" ry="3"/><rect x="322" y="50" width="20" height="54" rx="3" ry="3"/><rect x="386" y="48" width="20" height="56" rx="3" ry="3"/></g>
                  <g fontFamily="Inter, sans-serif" fontSize="9.5" fill="var(--ink-3)" textAnchor="middle"><text x="64" y="114">Jun</text><text x="128" y="114">Jul</text><text x="192" y="114">Ago</text><text x="256" y="114">Set</text><text x="320" y="114">Oct</text><text x="384" y="114">Nov</text></g>
                </svg>
              </div>
              <div className="tbl">
                <table>
                  <thead>
                    <tr>
                      <th style={{ width: '42%' }}>Orden y Cliente</th>
                      <th style={{ width: '30%' }}>Servicio</th>
                      <th style={{ width: '28%', textAlign: 'right' }}>Monto / Estado</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr>
                      <td>
                        <b className="m" style={{ color: 'var(--ink)' }}>OS-0891</b>
                        <small style={{ display: 'block', fontSize: '11px', color: 'var(--ink-3)' }}>Graña Ingeniería</small>
                      </td>
                      <td>
                        <span style={{ fontSize: '12px' }}>Bolsa 80 h redes</span>
                      </td>
                      <td className="r">
                        <b className="num" style={{ display: 'block', fontSize: '12px' }}>S/ 18,400.00</b>
                        <span className="chip blue" style={{ fontSize: '10px', padding: '1px 6px' }}>En curso</span>
                      </td>
                    </tr>
                    <tr>
                      <td>
                        <b className="m" style={{ color: 'var(--ink)' }}>OS-0892</b>
                        <small style={{ display: 'block', fontSize: '11px', color: 'var(--ink-3)' }}>Minera del Sur</small>
                      </td>
                      <td>
                        <span style={{ fontSize: '12px' }}>Auditoría cloud</span>
                      </td>
                      <td className="r">
                        <b className="num" style={{ display: 'block', fontSize: '12px' }}>US$ 9,250.00</b>
                        <span className="chip warn" style={{ fontSize: '10px', padding: '1px 6px' }}>Por facturar</span>
                      </td>
                    </tr>
                    <tr>
                      <td>
                        <b className="m" style={{ color: 'var(--ink)' }}>OS-0893</b>
                        <small style={{ display: 'block', fontSize: '11px', color: 'var(--ink-3)' }}>Banca Segura</small>
                      </td>
                      <td>
                        <span style={{ fontSize: '12px' }}>Soporte 24/7</span>
                      </td>
                      <td className="r">
                        <b className="num" style={{ display: 'block', fontSize: '12px' }}>S/ 42,100.00</b>
                        <span className="chip ok" style={{ fontSize: '10px', padding: '1px 6px' }}>Aceptado</span>
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        </div>
        <div className="toast">
          <span className="ms">verified</span>
          <div>
            <b>Factura aceptada por SUNAT</b>
            <small>F001-00004821 · S/ 21,712.00</small>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>

<div id="blocks">
{/* ================= STATS (navy block) ================= */}
<section data-block="cifras" data-name="Cifras clave" className="b-navy statband">
  <div className="wrap">
    <div className="s"><b className="num">17</b><p>módulos que comparten una sola base de datos</p></div>
    <div className="s"><b className="num">5<span>–</span>10</b><p>días hábiles para estar operativo con sus datos</p></div>
    <div className="s"><b className="num">0</b><p>cobros adicionales por comprobante emitido</p></div>
    <div className="s"><b className="num">490<span>+</span></b><p>endpoints de API para integrar otros sistemas</p></div>
  </div>
</section>

{/* ================= SECTORES (sand) ================= */}
<section data-block="sectores" data-name="Sectores" className="b-sand sectors">
  <div className="wrap sectors-in">
    <p>Diseñado para empresas que venden horas, proyectos y contratos de servicio</p>
    <div className="sector-list">
      <div className="sector"><span className="ms">lan</span><b>Integradores de TI y redes</b></div>
      <div className="sector"><span className="ms">architecture</span><b>Ingeniería y proyectos</b></div>
      <div className="sector"><span className="ms">build</span><b>Mantenimiento industrial</b></div>
      <div className="sector"><span className="ms">work</span><b>Consultoría y auditoría</b></div>
      <div className="sector"><span className="ms">shield</span><b>Seguridad y vigilancia</b></div>
      <div className="sector"><span className="ms">cleaning_services</span><b>Facility y limpieza</b></div>
    </div>
  </div>
</section>

{/* ================= PROBLEMA / SOLUCIÓN ================= */}
<section data-block="problema" data-name="Antes y después" className="sec">
  <div className="wrap">
    <div className="sec-head split">
      <div style={{ display: 'flex', flexDirection: 'column', gap: '14px' }}>
        <span className="eyebrow">Por qué cambiar</span>
        <h2>La operación y la contabilidad suelen hablar idiomas distintos</h2>
      </div>
      <p className="lead">Los técnicos registran en un formato, administración factura en otro sistema y contabilidad arma los libros en Excel. Cada traspaso es una oportunidad de error y de días perdidos.</p>
    </div>
    <div className="pain">
      <div className="pain-a">
        <h3>Hoy, en muchas empresas</h3>
        <ul>
          <li><span className="ms">close</span><span><b>Partes de trabajo en papel o WhatsApp</b> que alguien transcribe al cierre del mes.</span></li>
          <li><span className="ms">close</span><span><b>Horas extra y repuestos que no se facturan</b> porque no llegan a administración.</span></li>
          <li><span className="ms">close</span><span><b>Detracciones y tipo de cambio calculados a mano</b>, con observaciones en el SIRE.</span></li>
          <li><span className="ms">close</span><span><b>Margen por cliente desconocido</b> hasta que el contador cierra, semanas después.</span></li>
        </ul>
      </div>
      <div className="pain-b">
        <h3>Con IntelectaERP</h3>
        <ul>
          <li><span className="ms">check</span><span><b>El parte firmado en el celular del cliente</b> crea la pre-factura con las horas y materiales.</span></li>
          <li><span className="ms">check</span><span><b>El tarifario del contrato</b> aplica recargos nocturnos, guardias y excedentes de bolsa.</span></li>
          <li><span className="ms">check</span><span><b>El comprobante sale con detracción y TC del día</b> y llega a su sistema contable sin volver a digitarlo.</span></li>
          <li><span className="ms">check</span><span><b>La rentabilidad se ve en el panel</b> el mismo día que se cierra la orden.</span></li>
        </ul>
      </div>
    </div>
  </div>
</section>

{/* ================= VIDEO (blue block) ================= */}
<section data-block="video" data-name="Video demostración" className="sec b-blue" id="demo">
  <div className="wrap">
    <div className="sec-head">
      <span className="eyebrow">Video demostración</span>
      <h2>De la orden de servicio al cobro conciliado en menos de cuatro minutos</h2>
      <p>Recorrido real en el entorno de demostración: orden, parte firmado, factura con detracción, cobranza y envío a contabilidad.</p>
    </div>
    <DemoVideoPlayer />
    <div className="video-more">
      <button className="vcard" type="button" data-open="m-video"><span className="vthumb"><span className="ms">play_arrow</span></span><span><b>Tesorería y flujo de caja a 90 días</b><small>2:30 min</small></span></button>
      <button className="vcard" type="button" data-open="m-video"><span className="vthumb"><span className="ms">play_arrow</span></span><span><b>Inventario: almacén móvil y consumo por orden</b><small>3:10 min</small></span></button>
      <button className="vcard" type="button" data-open="m-video"><span className="vthumb"><span className="ms">play_arrow</span></span><span><b>Pagos masivos a proveedores</b><small>2:05 min</small></span></button>
    </div>
  </div>
</section>

{/* ================= PRECIOS ================= */}
<LandingPricing onSelectPlan={handleSelectPlan} />

{/* ================= PROCESO ================= */}
<section data-block="proceso" data-name="Cómo funciona" className="sec">
  <div className="wrap">
    <div className="sec-head">
      <span className="eyebrow">Cómo funciona</span>
      <h2>Un mismo dato recorre toda la empresa</h2>
      <p>Lo que registra el técnico en campo es lo que factura administración y lo que recibe contabilidad. Sin volver a digitar.</p>
    </div>
    <div className="flow">
      <div className="step"><span className="step-n">PASO 01</span><h3>Cotización y contrato</h3><p>Propuesta con perfiles, tarifas por hora y SLA pactado.</p><span className="doc"><span className="ms">description</span>COT-2026-0142</span></div>
      <div className="step"><span className="step-n">PASO 02</span><h3>Orden de servicio</h3><p>Se asigna el técnico según especialidad, zona y tiempo de respuesta.</p><span className="doc"><span className="ms">assignment</span>OS-2026-0891</span></div>
      <div className="step"><span className="step-n">PASO 03</span><h3>Parte firmado</h3><p>Horas, materiales y fotos. El cliente firma la conformidad.</p><span className="doc"><span className="ms">draw</span>PT-2026-3307</span></div>
      <div className="step"><span className="step-n">PASO 04</span><h3>Comprobante SUNAT</h3><p>Factura con detracción, enviada y validada con su CDR.</p><span className="doc"><span className="ms">receipt</span>F001-00004821</span></div>
      <div className="step"><span className="step-n">PASO 05</span><h3>Cobro y contabilidad</h3><p>Conciliación del abono y envío automático a su sistema contable.</p><span className="doc"><span className="ms">account_balance</span>REC-2026-0517</span></div>
    </div>
  </div>
</section>

{/* ================= MÓDULOS (sand) ================= */}
<section data-block="modulos" data-name="Módulos" className="sec b-sand" id="modulos">
  <div className="wrap">
    <div className="sec-head split">
      <div style={{ display: 'flex', flexDirection: 'column', gap: '14px' }}>
        <span className="eyebrow">Módulos</span>
        <h2>Todo lo que necesita una empresa de servicios, sin integraciones frágiles</h2>
      </div>
      <p className="lead">Doce módulos organizados en cuatro áreas. Active solo los que necesita hoy y sume los demás cuando crezca.</p>
    </div>
    <div className="mod-tabs" role="group" aria-label="Filtrar módulos">
      <button className="tab" type="button" aria-pressed="true" data-f="all">Todos <span>12</span></button>
      <button className="tab" type="button" aria-pressed="false" data-f="com">Comercial <span>2</span></button>
      <button className="tab" type="button" aria-pressed="false" data-f="ope">Operaciones <span>3</span></button>
      <button className="tab" type="button" aria-pressed="false" data-f="fin">Finanzas y SUNAT <span>5</span></button>
      <button className="tab" type="button" aria-pressed="false" data-f="per">Personas <span>2</span></button>
    </div>
    <div className="mods">
      <article className="mod" data-cat="com"><div className="mod-top"><span className="mod-ic"><span className="ms">contacts</span></span><span className="mod-cat">Comercial</span></div><h3>CRM y cotizaciones</h3><p>Oportunidades, propuestas y seguimiento comercial B2B.</p><ul><li>Cotización por perfiles y horas</li><li>Margen proyectado antes de enviar</li><li>Conversión directa a contrato</li></ul><div className="mod-foot"><small>Incluido en todos los planes</small><span className="chip">Core</span></div></article>
      <article className="mod" data-cat="com"><div className="mod-top"><span className="mod-ic"><span className="ms">handshake</span></span><span className="mod-cat">Comercial</span></div><h3>Contratos y SLA</h3><p>Condiciones pactadas que el sistema hace cumplir.</p><ul><li>Bolsas de horas con alerta al 80 %</li><li>Recargos nocturnos y feriados</li><li>Penalidades por respuesta tardía</li></ul><div className="mod-foot"><small>Plan Empresa</small><span className="chip orange">Nuevo</span></div></article>
      <article className="mod" data-cat="ope"><div className="mod-top"><span className="mod-ic"><span className="ms">engineering</span></span><span className="mod-cat">Operaciones</span></div><h3>Órdenes de servicio</h3><p>Del requerimiento al cierre con conformidad del cliente.</p><ul><li>Asignación por especialidad y zona</li><li>Checklist, fotos y geolocalización</li><li>Firma del cliente en su celular</li></ul><div className="mod-foot"><small>Incluido en todos los planes</small><span className="chip">Core</span></div></article>
      <article className="mod" data-cat="ope"><div className="mod-top"><span className="mod-ic"><span className="ms">inventory_2</span></span><span className="mod-cat">Operaciones</span></div><h3>Inventario y almacén</h3><p>Repuestos, consumibles y equipos por almacén o técnico.</p><ul><li>Kardex valorizado (promedio ponderado)</li><li>Almacenes móviles por técnico</li><li>Consumo cargado a cada orden</li></ul><div className="mod-foot"><small>Incluido en todos los planes</small><span className="chip">Core</span></div></article>
      <article className="mod" data-cat="ope"><div className="mod-top"><span className="mod-ic"><span className="ms">precision_manufacturing</span></span><span className="mod-cat">Operaciones</span></div><h3>Activos fijos y custodia</h3><p>Laptops, herramientas y vehículos asignados al personal.</p><ul><li>Actas de entrega y devolución</li><li>Depreciación mensual a su contabilidad</li><li>Historial por responsable</li></ul><div className="mod-foot"><small>Plan Empresa</small><span className="chip orange">Nuevo</span></div></article>
      <article className="mod" data-cat="fin"><div className="mod-top"><span className="mod-ic"><span className="ms">receipt</span></span><span className="mod-cat">Finanzas y SUNAT</span></div><h3>Facturación electrónica</h3><p>Comprobantes en UBL 2.1 enviados y validados.</p><ul><li>Factura, boleta y notas</li><li>Detracción y retención</li><li>CDR, PDF y envío al cliente</li></ul><div className="mod-foot"><small>Comprobantes ilimitados</small><span className="chip">Core</span></div></article>
      <article className="mod" data-cat="fin"><div className="mod-top"><span className="mod-ic"><span className="ms">payments</span></span><span className="mod-cat">Finanzas y SUNAT</span></div><h3>Cobranzas</h3><p>Seguimiento de cuentas por cobrar con recordatorios.</p><ul><li>Escalamiento a 30, 60 y 90 días</li><li>Avisos por correo y WhatsApp</li><li>Cobro en línea con tarjeta</li></ul><div className="mod-foot"><small>Incluido en todos los planes</small><span className="chip">Core</span></div></article>
      <article className="mod" data-cat="fin"><div className="mod-top"><span className="mod-ic"><span className="ms">account_balance</span></span><span className="mod-cat">Finanzas y SUNAT</span></div><h3>Tesorería</h3><p>Bancos, caja y flujo de efectivo en un solo lugar.</p><ul><li>Conciliación contra extracto</li><li>Pagos masivos a proveedores</li><li>Flujo de caja proyectado a 90 días</li></ul><div className="mod-foot"><small>Plan Empresa</small><span className="chip orange">Nuevo</span></div></article>
      <article className="mod" data-cat="fin"><div className="mod-top"><span className="mod-ic"><span className="ms">currency_exchange</span></span><span className="mod-cat">Finanzas y SUNAT</span></div><h3>Multimoneda</h3><p>Operaciones en soles y dólares sin hojas auxiliares.</p><ul><li>Tipo de cambio diario</li><li>Contratos en dólares con TC fijado</li><li>Diferencia de cambio automática</li></ul><div className="mod-foot"><small>Plan Empresa</small><span className="chip orange">Nuevo</span></div></article>
      <article className="mod" data-cat="fin"><div className="mod-top"><span className="mod-ic"><span className="ms">sync_alt</span></span><span className="mod-cat">Finanzas y SUNAT</span></div><h3>Integración contable</h3><p>Cada comprobante, cobro, compra y pago llega a su sistema contable.</p><ul><li>Envío automático de cada operación</li><li>Centro de costo y cuenta sugerida</li><li>Estado y reenvío de cada envío</li></ul><div className="mod-foot"><small>Plan Empresa</small><span className="chip orange">Nuevo</span></div></article>
      <article className="mod" data-cat="per"><div className="mod-top"><span className="mod-ic"><span className="ms">badge</span></span><span className="mod-cat">Personas</span></div><h3>Personal</h3><p>Trabajadores, costo por hora, vacaciones y ausencias.</p><ul><li>Costo hora para la rentabilidad</li><li>Vacaciones con aprobación</li><li>Envío mensual a su proveedor de planilla</li></ul><div className="mod-foot"><small>Incluido en todos los planes</small><span className="chip">Core</span></div></article>
      <article className="mod" data-cat="per"><div className="mod-top"><span className="mod-ic"><span className="ms">devices</span></span><span className="mod-cat">Personas</span></div><h3>Portales de cliente y técnico</h3><p>Acceso externo seguro con doble factor.</p><ul><li>El cliente descarga sus comprobantes</li><li>Seguimiento del avance de órdenes</li><li>El técnico actualiza partes en campo</li></ul><div className="mod-foot"><small>En hoja de ruta</small><span className="chip">Próximamente</span></div></article>
    </div>
  </div>
</section>

{/* ================= BENEFICIOS (color blocks) ================= */}
<section data-block="beneficios" data-name="Beneficios por área" className="sec" id="beneficios">
  <div className="wrap">
    <div className="sec-head">
      <span className="eyebrow">Beneficios por área</span>
      <h2>Cada responsable gana algo distinto, con el mismo dato</h2>
    </div>
    <div className="roles">
      <article className="role r1">
        <span className="role-k">Gerencia general</span>
        <h3>Sepa qué clientes y contratos le dejan dinero</h3>
        <ul>
          <li><span className="ms">check</span><span><b>Margen por proyecto</b> con horas reales, materiales y viáticos.</span></li>
          <li><span className="ms">check</span><span><b>Cumplimiento de SLA</b> por cliente, antes de la renovación.</span></li>
          <li><span className="ms">check</span><span><b>Varias empresas del grupo</b> en un panel consolidado.</span></li>
        </ul>
        <div className="role-m"><small>Panel ejecutivo</small><b>Diario</b></div>
      </article>
      <article className="role r2">
        <span className="role-k">Finanzas</span>
        <h3>Cierre el mes en días, no en semanas</h3>
        <ul>
          <li><span className="ms">check</span><span><b>Comprobantes y pagos</b> que nacen de la operación y llegan solos a contabilidad.</span></li>
          <li><span className="ms">check</span><span><b>Conciliación bancaria</b> y flujo de caja proyectado.</span></li>
          <li><span className="ms">check</span><span><b>Cobranza escalonada</b> con recordatorios automáticos.</span></li>
        </ul>
        <div className="role-m"><small>Pagos a proveedores</small><b>En lote</b></div>
      </article>
      <article className="role r3">
        <span className="role-k">Operaciones</span>
        <h3>Cumpla los tiempos que promete al cliente</h3>
        <ul>
          <li><span className="ms">check</span><span><b>Alertas antes del vencimiento</b> del tiempo de respuesta.</span></li>
          <li><span className="ms">check</span><span><b>Partes firmados</b> que llegan solos a facturación.</span></li>
          <li><span className="ms">check</span><span><b>Repuestos trazados</b> por orden, técnico y almacén.</span></li>
        </ul>
        <div className="role-m"><small>Del parte a la factura</small><b>Mismo día</b></div>
      </article>
    </div>
  </div>
</section>

{/* ================= COMPARATIVA ================= */}
<section data-block="comparativa" data-name="Comparativa" className="sec b-sand">
  <div className="wrap">
    <div className="sec-head">
      <span className="eyebrow">Comparativa</span>
      <h2>Frente a lo que usan hoy la mayoría de empresas de servicios</h2>
    </div>
    <div className="cmp">
      <table>
        <thead><tr><th>Necesidad</th><th className="us">IntelectaERP</th><th>Excel + sistema contable</th><th>ERP genérico</th></tr></thead>
        <tbody>
          <tr><td>Orden de servicio con parte firmado</td><td className="us"><span className="y"><span className="ms">check_circle</span>Nativo</span></td><td><span className="n"><span className="ms">cancel</span>No existe</span></td><td><span className="p"><span className="ms">error</span>Requiere desarrollo</span></td></tr>
          <tr><td>Tarifas, bolsas de horas y SLA por contrato</td><td className="us"><span className="y"><span className="ms">check_circle</span>Configurable</span></td><td><span className="n"><span className="ms">cancel</span>Manual</span></td><td><span className="p"><span className="ms">error</span>Parcial</span></td></tr>
          <tr><td>Facturación SUNAT con detracción</td><td className="us"><span className="y"><span className="ms">check_circle</span>Incluida</span></td><td><span className="p"><span className="ms">error</span>Otro proveedor</span></td><td><span className="p"><span className="ms">error</span>Conector de terceros</span></td></tr>
          <tr><td>Inventario con consumo por orden</td><td className="us"><span className="y"><span className="ms">check_circle</span>Incluido</span></td><td><span className="n"><span className="ms">cancel</span>Manual</span></td><td><span className="p"><span className="ms">error</span>Sin enlace a la orden</span></td></tr>
          <tr><td>Envío automático a contabilidad</td><td className="us"><span className="y"><span className="ms">check_circle</span>Integrado</span></td><td><span className="n"><span className="ms">cancel</span>Digitación doble</span></td><td><span className="p"><span className="ms">error</span>Conector de terceros</span></td></tr>
          <tr><td>Puesta en marcha</td><td className="us">5 a 10 días hábiles</td><td>Inmediata, sin control</td><td>3 a 9 meses</td></tr>
        </tbody>
      </table>
    </div>
  </div>
</section>

{/* ================= ARQUITECTURA (navy) ================= */}
<section data-block="arquitectura" data-name="Seguridad y arquitectura" className="sec b-navy on-dark" id="arquitectura">
  <div className="wrap">
    <div className="pillars-grid">
      <div>
        <div className="sec-head" style={{ marginBottom: '30px' }}>
          <span className="eyebrow">Seguridad y arquitectura</span>
          <h2>Construido para que sus datos financieros estén bien guardados</h2>
          <p>Las decisiones técnicas que su área de sistemas o su auditor querrán revisar.</p>
        </div>
        <div className="pillars">
          <div className="pillar"><span>01</span><div><h3>Aislamiento por empresa en la base de datos</h3><p>PostgreSQL con seguridad a nivel de fila: cada consulta solo ve los registros de su razón social, aun si la aplicación tuviera un error.</p></div></div>
          <div className="pillar"><span>02</span><div><h3>Ningún comprobante se pierde ni se duplica</h3><p>Los envíos a SUNAT, cobros y avisos se registran junto con la operación y se reintentan hasta confirmarse.</p></div></div>
          <div className="pillar"><span>03</span><div><h3>Actualizaciones normativas incluidas</h3><p>Cuando SUNAT cambia formatos o validaciones, actualizamos el sistema para todos los clientes sin costo extra.</p></div></div>
          <div className="pillar"><span>04</span><div><h3>Respaldos diarios cifrados</h3><p>Copias automáticas con recuperación a un punto en el tiempo y exportación de sus datos cuando lo necesite.</p></div></div>
          <div className="pillar"><span>05</span><div><h3>API abierta y documentada</h3><p>Más de 490 endpoints OpenAPI para conectar Power BI, su mesa de ayuda o su contabilidad actual.</p></div></div>
        </div>
      </div>
      <aside className="topo" aria-label="Arquitectura de la plataforma">
        <div className="topo-h"><b>Cómo viaja un comprobante</b><span className="chip ok"><span className="dot"></span>Operativo</span></div>
        <div className="topo-body">
          <div className="layer"><span className="ms">web</span><div><b>Aplicación web</b><small>Next.js · funciona en cualquier navegador</small></div></div>
          <div className="link">conexión cifrada TLS 1.3</div>
          <div className="layer"><span className="ms">dns</span><div><b>Servidor de aplicación</b><small>Laravel 12 · reglas de negocio y colas</small></div></div>
          <div className="link">sesión ligada a su empresa</div>
          <div className="layer core"><span className="ms">database</span><div><b>Base de datos PostgreSQL 17</b><small>Aislamiento por fila · respaldo continuo</small></div></div>
          <div className="link">bandeja de salida transaccional</div>
          <div className="ext">
            <div className="layer"><span className="ms">receipt_long</span><div><b>SUNAT / OSE</b><small>XML y CDR</small></div></div>
            <div className="layer"><span className="ms">account_balance</span><div><b>Bancos</b><small>Extractos y pagos</small></div></div>
            <div className="layer"><span className="ms">credit_card</span><div><b>Pasarelas</b><small>Niubiz · Izipay</small></div></div>
            <div className="layer"><span className="ms">forum</span><div><b>Mensajería</b><small>Correo · WhatsApp</small></div></div>
          </div>
        </div>
        <div className="topo-foot"><span className="ms">key</span><span>Clave SOL y certificado digital guardados cifrados; nunca se muestran en pantalla.</span></div>
      </aside>
    </div>
  </div>
</section>

{/* ================= IMPLEMENTACIÓN (orange) ================= */}
<section data-block="implementacion" data-name="Implementación" className="sec b-orange on-orange" id="implementacion">
  <div className="wrap">
    <div className="sec-head split">
      <div style={{ display: 'flex', flexDirection: 'column', gap: '14px' }}>
        <span className="eyebrow">Implementación</span>
        <h2>Operativo en dos semanas, acompañado de principio a fin</h2>
      </div>
      <p className="lead">Un consultor asignado guía la puesta en marcha con sus propios datos. Usted valida cada etapa antes de pasar a la siguiente.</p>
    </div>
    <div className="timeline">
      <div className="tl"><div className="tl-d"><b>Días 1–2</b><span className="ms">tune</span></div><h3>Configuración</h3><ul><li>Datos de la empresa y series</li><li>Certificado digital y clave SOL</li><li>Usuarios y permisos</li></ul><div className="tl-who">Responsable: consultor IntelectaERP</div></div>
      <div className="tl"><div className="tl-d"><b>Días 3–5</b><span className="ms">upload_file</span></div><h3>Migración</h3><ul><li>Clientes, proveedores y servicios</li><li>Saldos por cobrar y pagar</li><li>Activos y personal</li></ul><div className="tl-who">Responsable: equipo mixto</div></div>
      <div className="tl"><div className="tl-d"><b>Días 6–8</b><span className="ms">school</span></div><h3>Capacitación</h3><ul><li>Sesiones por rol (2 h cada una)</li><li>Guías y videos de apoyo</li><li>Pruebas con casos reales</li></ul><div className="tl-who">Responsable: usuarios clave</div></div>
      <div className="tl"><div className="tl-d"><b>Días 9–10</b><span className="ms">rocket_launch</span></div><h3>Salida en vivo</h3><ul><li>Primer comprobante en producción</li><li>Revisión del primer cierre</li><li>Soporte reforzado 30 días</li></ul><div className="tl-who">Responsable: consultor + gerencia</div></div>
    </div>
    <div className="impl-foot">
      <span><span className="ms">upload</span>Plantillas de importación en Excel</span>
      <span><span className="ms">compare_arrows</span>Conciliación con su balance anterior</span>
      <span><span className="ms">support_agent</span>Consultor asignado durante la puesta en marcha</span>
    </div>
  </div>
</section>

{/* ================= TESTIMONIOS (sand) ================= */}
<section data-block="casos" data-name="Casos" className="sec b-sand" id="casos">
  <div className="wrap">
    <div className="sec-head split">
      <div style={{ display: 'flex', flexDirection: 'column', gap: '14px' }}>
        <span className="eyebrow">Casos</span>
        <h2>Empresas de servicios que ordenaron su operación</h2>
      </div>
      <span className="sample"><span className="ms" style={{ fontSize: '16px' }}>info</span>Contenido de ejemplo · reemplazar con casos reales</span>
    </div>
    <div className="testis">
      <article className="testi big">
        <div className="testi-metric"><div><b>48→26</b><small>días de cobro</small></div><div><b>5 min</b><small>del parte a la pre-factura</small></div></div>
        <blockquote>“Cada acta firmada en campo genera la pre-factura en minutos. Antes la conciliación de horas nos tomaba casi dos semanas después del cierre.”</blockquote>
        <div className="testi-a"><span className="avatar">GG</span><div><b>Gerente general</b><small>Integrador de TI · Lima</small></div></div>
      </article>
      <article className="testi">
        <div className="testi-metric"><div><b>1 día</b><small>cierre mensual</small></div></div>
        <blockquote>“Cada factura, cobro y compra llega sola a nuestra contabilidad. Ya no digitamos dos veces y el cierre sale en un día.”</blockquote>
        <div className="testi-a"><span className="avatar">CP</span><div><b>Contadora principal</b><small>Ingeniería · Arequipa</small></div></div>
      </article>
      <article className="testi">
        <div className="testi-metric"><div><b>98%</b><small>SLA cumplido</small></div></div>
        <blockquote>“Controlamos repuestos por cuadrilla y prometemos tiempos que sí cumplimos. Los clientes renuevan porque ven el SLA medido.”</blockquote>
        <div className="testi-a"><span className="avatar">DO</span><div><b>Director de operaciones</b><small>Mantenimiento · Trujillo</small></div></div>
      </article>
    </div>
  </div>
</section>

{/* ================= FAQ ================= */}
<section data-block="faq" data-name="Preguntas frecuentes" className="sec b-sand" id="faq">
  <div className="wrap">
    <div className="faq-grid">
      <div className="faq-aside">
        <div className="sec-head" style={{ marginBottom: '0' }}>
          <span className="eyebrow">Preguntas frecuentes</span>
          <h2>Lo que nos preguntan antes de contratar</h2>
        </div>
        <div className="help">
          <b>¿Tiene otra consulta?</b>
          <p>Un consultor responde en horario hábil por chat, correo o en una llamada de 30 minutos.</p>
          <div className="help-row">
            <button className="btn btn-orange btn-sm" type="button" id="faq-chat"><span className="ms">chat</span>Abrir chat</button>
            <button className="btn btn-line-w btn-sm" type="button" data-open="m-demo">Agendar llamada</button>
          </div>
          <div className="help-contacts">
            <span><span className="ms">mail</span>ventas@intelectaerp.com</span>
            <span><span className="ms">schedule</span>Lunes a viernes, 8:00 a 18:00</span>
          </div>
        </div>
      </div>
      <div className="faq-list">
        <div className="faq-item open"><button className="faq-q" type="button" aria-expanded="true">¿Necesito contratar un OSE o proveedor de facturación aparte?<span className="ic"><span className="ms">add</span></span></button><div className="faq-a"><div><p>No. IntelectaERP genera el XML en formato UBL 2.1, lo firma, lo envía y recibe el CDR. La conexión está incluida en todos los planes y no cobramos por comprobante emitido.</p></div></div></div>
        <div className="faq-item"><button className="faq-q" type="button" aria-expanded="false">¿Cómo migramos desde Excel u otro sistema contable?<span className="ic"><span className="ms">add</span></span></button><div className="faq-a"><div><p>Entregamos plantillas de importación para clientes, proveedores, servicios, saldos y activos. Nuestro consultor acompaña la carga y la cuadra con los saldos de su sistema contable para que el corte quede limpio.</p></div></div></div>
        <div className="faq-item"><button className="faq-q" type="button" aria-expanded="false">¿Cómo funcionan las bolsas de horas y tarifas por perfil?<span className="ic"><span className="ms">add</span></span></button><div className="faq-a"><div><p>En cada contrato define bolsas mensuales o proyectos cerrados y la tarifa por nivel (junior, senior, especialista). El sistema descuenta las horas de los partes, alerta al 80 % de consumo y factura el excedente al cierre del periodo.</p></div></div></div>
        <div className="faq-item"><button className="faq-q" type="button" aria-expanded="false">¿Calcula detracciones y operaciones en dólares?<span className="ic"><span className="ms">add</span></span></button><div className="faq-a"><div><p>Sí. Identifica los servicios afectos a detracción según su código y porcentaje, y registra el tipo de cambio del día para operaciones en dólares, con el tipo de cambio de emisión y de cobro para que su contabilidad registre la diferencia.</p></div></div></div>
        <div className="faq-item"><button className="faq-q" type="button" aria-expanded="false">¿Mis datos están separados de los de otras empresas?<span className="ic"><span className="ms">add</span></span></button><div className="faq-a"><div><p>Sí. Cada consulta a la base de datos se limita a su empresa mediante seguridad a nivel de fila en PostgreSQL. Ningún usuario de otra empresa puede ver ni modificar su información.</p></div></div></div>
        <div className="faq-item"><button className="faq-q" type="button" aria-expanded="false">¿Cuánto tarda la implementación?<span className="ic"><span className="ms">add</span></span></button><div className="faq-a"><div><p>Entre 5 y 10 días hábiles para los planes Servicios y Empresa, incluida la migración y la capacitación. Los proyectos corporativos o de marca blanca toman de 2 a 4 semanas.</p></div></div></div>
        <div className="faq-item"><button className="faq-q" type="button" aria-expanded="false">¿Qué pasa con mi información si cancelo?<span className="ic"><span className="ms">add</span></span></button><div className="faq-a"><div><p>Puede exportar todo en Excel, CSV o JSON en cualquier momento. Después de la baja, mantenemos el acceso de exportación durante 90 días y luego eliminamos los datos de forma segura.</p></div></div></div>
      </div>
    </div>
  </div>
</section>

{/* ================= BLOG ================= */}
<section data-block="blog" data-name="Blog" className="sec" id="blog">
  <div className="wrap">
    <div className="sec-head split">
      <div style={{ display: 'flex', flexDirection: 'column', gap: '14px' }}>
        <span className="eyebrow">Blog</span>
        <h2>Guías prácticas para empresas de servicios en Perú</h2>
      </div>
      <div style={{ display: 'flex', justifyContent: 'flex-start' }}><Link className="btn btn-secondary" href="/blog">Ver todos los artículos <span className="ms">arrow_forward</span></Link></div>
    </div>
    <LandingBlogPosts />
    <div className="newsletter">
      <div><b>Boletín mensual para gerencia y finanzas</b><small>Cambios normativos y buenas prácticas, una vez al mes.</small></div>
      <form id="f-news" noValidate>
        <div className="news-row"><input type="email" name="email" required placeholder="correo@empresa.com.pe" aria-label="Correo electrónico" /><button className="btn btn-orange" type="submit">Suscribirme</button></div>
        <input type="text" name="website" tabIndex={-1} autoComplete="off" aria-hidden="true" className="hp" />
        <label className="news-consent"><input type="checkbox" name="consent" required /> <span>Acepto recibir el boletín mensual y que mi correo se use solo para eso. Puedo darme de baja cuando quiera.</span></label>
        <small className="news-msg" role="status" hidden></small>
      </form>
    </div>
  </div>
</section>

{/* ================= INTEGRACIONES ================= */}
<section data-block="integraciones" data-name="Integraciones" className="sec" style={{ borderTop: '1px solid var(--line)' }}>
  <div className="wrap">
    <div className="sec-head" style={{ marginBottom: '24px' }}>
      <span className="eyebrow">Integraciones</span>
      <h2 style={{ fontSize: 'clamp(1.4rem,2.2vw,1.8rem)' }}>Conectado con el ecosistema peruano</h2>
    </div>
    <div className="integ-row">
      <div><span className="ms">receipt_long</span><b>SUNAT</b><small>Comprobantes electrónicos y CDR</small></div>
      <div><span className="ms">account_balance</span><b>Bancos</b><small>Extractos y pagos masivos</small></div>
      <div><span className="ms">credit_card</span><b>Pagos</b><small>Niubiz e Izipay</small></div>
      <div><span className="ms">sync_alt</span><b>Contabilidad</b><small>Envío de cada operación</small></div>
      <div><span className="ms">forum</span><b>Mensajería</b><small>Correo y WhatsApp</small></div>
      <div><span className="ms">bar_chart</span><b>Analítica</b><small>Power BI vía API</small></div>
    </div>
  </div>
</section>

{/* ================= CTA (split) ================= */}
<section data-block="cta" data-name="Llamado final" className="cta">
  <div className="cta-a">
    <h2>Vea IntelectaERP con un caso de su propia empresa</h2>
    <p>En 30 minutos un consultor le muestra el recorrido completo con una orden típica de su sector y responde sus dudas sobre migración y precios.</p>
    <div className="cta-b">
      <button className="btn btn-orange" type="button" data-open="m-demo"><span className="ms">calendar_month</span>Agendar demo</button>
      <a className="btn btn-line-w" href="#precios">Ver planes</a>
    </div>
  </div>
  <div className="cta-o">
    <b>En la demo revisamos</b>
    <ul>
      <li><span className="ms">check</span>Su flujo actual de órdenes y facturación</li>
      <li><span className="ms">check</span>Qué datos se pueden migrar y cómo</li>
      <li><span className="ms">check</span>El plan que corresponde a su tamaño</li>
      <li><span className="ms">check</span>Fechas tentativas de implementación</li>
    </ul>
  </div>
</section>
</div>
</main>

{/* ================= FOOTER ================= */}
<footer>
  <div className="wrap">
    <div className="foot">
      <div className="foot-brand">
        <a className="logo" href="#top" aria-label="IntelectaERP inicio">
          <span className="logo-mark"><svg viewBox="0 0 24 24" fill="none" stroke="#fff" strokeWidth="2.4" strokeLinecap="square"><path d="M5 4v16M10 9v11M15 6v14"/></svg></span>
          <span className="logo-txt"><b>Intelecta<span>ERP</span></b><small>intelectaerp.com</small></span>
        </a>
        <p>ERP en la nube para consultoras, ingenierías, integradores y empresas de mantenimiento en Perú.</p>
        <div className="foot-legal">GRUPO DE SOLUCIONES CREATIVAS · RUC 20607431117<br />Lima, Perú</div>
        <div className="social">
          <a href="#" aria-label="LinkedIn"><svg viewBox="0 0 24 24"><path d="M4.98 3.5a2.5 2.5 0 1 1 0 5 2.5 2.5 0 0 1 0-5zM3 9h4v12H3zM9 9h3.8v1.7h.05c.53-1 1.83-2.05 3.77-2.05C20.6 8.65 21 11.2 21 14.5V21h-4v-5.8c0-1.4-.03-3.2-1.95-3.2-1.95 0-2.25 1.52-2.25 3.1V21H9z"/></svg></a>
          <a href="#" aria-label="YouTube"><svg viewBox="0 0 24 24"><path d="M23 7.2a3 3 0 0 0-2.1-2.1C19 4.6 12 4.6 12 4.6s-7 0-8.9.5A3 3 0 0 0 1 7.2 31 31 0 0 0 .5 12a31 31 0 0 0 .5 4.8 3 3 0 0 0 2.1 2.1c1.9.5 8.9.5 8.9.5s7 0 8.9-.5a3 3 0 0 0 2.1-2.1 31 31 0 0 0 .5-4.8 31 31 0 0 0-.5-4.8zM9.75 15.02V8.98L15.5 12z"/></svg></a>
          <a href="#" aria-label="Facebook"><svg viewBox="0 0 24 24"><path d="M14 8h3V4h-3c-2.8 0-4 1.7-4 4.3V10H7v4h3v8h4v-8h3l1-4h-4V8.6c0-.4.2-.6.6-.6z"/></svg></a>
          <a href="#" aria-label="X"><svg viewBox="0 0 24 24"><path d="M17.8 3h3.1l-6.8 7.7L22 21h-6.2l-4.9-6.3L5.3 21H2.2l7.3-8.3L2 3h6.4l4.4 5.8zm-1.1 16.2h1.7L7.4 4.7H5.6z"/></svg></a>
        </div>
      </div>
      <div><h4>Producto</h4><ul><li><a href="#modulos">Módulos</a></li><li><a href="#precios">Precios</a></li><li><a href="#demo">Videos</a></li><li><a href="#implementacion">Implementación</a></li><li><a href="#">Documentación API</a></li><li><a href="#">Novedades</a></li></ul></div>
      <div><h4>Empresa</h4><ul><li><a href="#">Nosotros</a></li><li><Link href="/blog">Blog</Link></li><li><a href="#casos">Casos</a></li><li><a href="#">Partners</a></li><li><a href="#">Contacto comercial</a></li></ul></div>
      <div><h4>Soporte</h4><ul><li><a href="#">Centro de ayuda</a></li><li><a href="#faq">Preguntas frecuentes</a></li><li><a href="#">Estado del servicio</a></li><li><button type="button" data-chat>Chat en línea</button></li></ul></div>
      <div><h4>Legal</h4><ul><li><button type="button" data-legal="terminos">Términos y condiciones</button></li><li><button type="button" data-legal="privacidad">Política de privacidad</button></li><li><button type="button" data-legal="cookies">Política de cookies</button></li><li><button type="button" data-legal="sla">Nivel de servicio</button></li></ul>
        <div style={{ marginTop: '18px' }}><button className="lr-badge" type="button" data-open="m-lr"><span className="ms">menu_book</span><span><b>Libro de Reclamaciones</b><small>Ley N° 29571 · Indecopi</small></span></button></div>
      </div>
    </div>
    <div className="foot-bot">
      <span className="status"><span className="dot"></span>Todos los sistemas operativos</span>
      <span>© 2026 IntelectaERP. Todos los derechos reservados.</span>
      <nav aria-label="Legal"><button type="button" data-legal="terminos">Términos</button><button type="button" data-legal="privacidad">Privacidad</button><button type="button" data-legal="cookies">Cookies</button><button type="button" data-open="m-lr">Libro de reclamaciones</button></nav>
    </div>
  </div>
</footer>

{/* ================= FLOATING ================= */}
<div className="fabs">
  <button className="fab-lr" type="button" data-open="m-lr" aria-label="Libro de reclamaciones"><span className="ms">menu_book</span><span className="t">Libro de reclamaciones</span></button>
  <button className="fab-chat" type="button" id="fab-chat" aria-label="Abrir chat" aria-expanded="false"><span className="ms" id="fab-ic">forum</span><span className="t" id="fab-t">¿Hablamos?</span></button>
</div>

<div className="chatbox" id="chatbox" hidden role="dialog" aria-label="Chat con IntelectaERP">
  <div className="chat-h">
    <span className="avatar">IE</span>
    <div><b>Equipo IntelectaERP</b><small>Respuestas al instante · una persona por WhatsApp</small></div>
    <button type="button" id="chat-x" aria-label="Cerrar chat"><span className="ms">close</span></button>
  </div>
  <div className="chat-body" id="chat-body">
    <div className="msg bot">Hola. Elija un tema para ver la respuesta al instante, o escriba su consulta y la continuamos por WhatsApp con una persona del equipo.</div>
    <div className="quick" id="quick">
      <button type="button">Quiero una demo</button>
      <button type="button">Precios y planes</button>
      <button type="button">Facturación SUNAT</button>
      <button type="button">Migrar mis datos</button>
    </div>
  </div>
  <a className="chat-wa" id="chat-wa" href="#" target="_blank" rel="noopener noreferrer" hidden><span className="ms">chat</span><span>Hablar con una persona por WhatsApp</span><span className="ms">open_in_new</span></a>
  <form className="chat-in" id="chat-form">
    <input id="chat-input" type="text" placeholder="Escriba su consulta…" autoComplete="off" aria-label="Mensaje" />
    <button type="submit" aria-label="Enviar"><span className="ms">send</span></button>
  </form>
  <div className="chat-alt" id="chat-alt" hidden><span id="chat-mail"></span><span id="chat-hours"></span></div>
</div>

<div className="cookie" id="cookie" hidden role="region" aria-label="Aviso de cookies">
  <b>Uso de cookies</b>
  <p>Usamos cookies necesarias para el funcionamiento del sitio y, con su consentimiento, cookies de analítica. <button type="button" data-legal="cookies">Ver política</button></p>
  <div><button className="btn btn-orange btn-sm" type="button" data-cookie="all">Aceptar todas</button><button className="btn btn-secondary btn-sm" type="button" data-cookie="min">Solo necesarias</button></div>
</div>


{/* ================= EDITOR DE BLOQUES (SUPERADMIN) ================= */}
<button className="edit-fab" type="button" id="edit-fab" hidden aria-expanded="false" aria-controls="drawer">
  <span className="ms">view_agenda</span>
  <span className="t">Editar bloques</span>
</button>
<aside className="drawer" id="drawer" hidden aria-label="Editor de bloques">
  <div className="drawer-h">
    <div>
      <h3>Bloques de la página</h3>
      <p>Arrastre o use las flechas para cambiar el orden. El ojo muestra u oculta cada bloque.</p>
    </div>
    <button className="x" type="button" id="drawer-x" aria-label="Cerrar editor">
      <span className="ms">close</span>
    </button>
  </div>
  <ul className="blist" id="blist"></ul>
  <div className="drawer-f">
    <small>Cabecera y pie fijos</small>
    <button className="btn btn-secondary btn-sm" type="button" id="b-reset">
      <span className="ms">restart_alt</span>Restablecer
    </button>
  </div>
</aside>

{/* ================= MODAL · CONTRATAR PLAN ================= */}
<div className="overlay" id="m-plan" hidden>
  <div className="modal" role="dialog" aria-modal="true" aria-labelledby="t-plan">
    <div className="modal-h"><div><h3 id="t-plan">Contratar plan</h3><p>Complete los datos y un asesor le enviará el contrato y la primera factura.</p></div><button className="x" type="button" data-close aria-label="Cerrar"><span className="ms">close</span></button></div>
    <form id="f-plan">
      <div className="modal-b" data-form>
        <div className="sum"><b id="p-name">Plan Empresa</b><strong id="p-price">$499 <span>/ mes + IGV</span></strong><small id="p-desc"></small></div>
        <fieldset>
          <legend><i>1</i>Plan y periodo</legend>
          <div className="fg"><label htmlFor="p-sel">Plan</label><select id="p-sel"><option value="Servicios">Servicios</option><option value="Empresa">Empresa</option><option value="Corporativo">Corporativo</option></select></div>
          <div className="seg" id="p-per"><label><input type="radio" name="per" value="m" defaultChecked /><span>Mensual<small>Sin permanencia</small></span></label><label><input type="radio" name="per" value="a" /><span>Anual<small>2 meses sin costo</small></span></label></div>
          <div className="fr">
            <div className="fg"><label htmlFor="p-users">Usuarios estimados</label><input id="p-users" type="number" min="1" max={500} defaultValue={10} /></div>
            <div className="fg"><label htmlFor="p-start">Inicio deseado</label><input id="p-start" type="date" /></div>
          </div>
        </fieldset>
        <fieldset>
          <legend><i>2</i>Datos de facturación</legend>
          <div className="fr">
            <div className="fg"><label htmlFor="p-ruc">RUC *</label><input id="p-ruc" required inputMode="numeric" pattern="\d{11}" maxLength={11} placeholder="20XXXXXXXXX" title="11 dígitos" /></div>
            <div className="fg"><label htmlFor="p-rs">Razón social *</label><input id="p-rs" required /></div>
          </div>
          <div className="fg"><label htmlFor="p-dir">Dirección fiscal</label><input id="p-dir" placeholder="Av., distrito, provincia" /></div>
        </fieldset>
        <fieldset>
          <legend><i>3</i>Contacto responsable</legend>
          <div className="fr">
            <div className="fg"><label htmlFor="p-nom">Nombre y cargo *</label><input id="p-nom" required /></div>
            <div className="fg"><label htmlFor="p-tel">Teléfono *</label><input id="p-tel" type="tel" required /></div>
          </div>
          <div className="fg"><label htmlFor="p-mail">Correo corporativo *</label><input id="p-mail" type="email" required /></div>
          <div className="fg"><label htmlFor="p-com">Comentarios</label><textarea id="p-com" style={{ height: '66px' }} placeholder="Sistema actual, número de sedes, módulos de interés…"></textarea></div>
        </fieldset>
        <label className="check"><input type="checkbox" required /> <span>Acepto los <a href="#" data-legal="terminos">términos del servicio</a> y la <a href="#" data-legal="privacidad">política de privacidad</a>.</span></label>
      </div>
      <div className="done" data-done hidden><span className="ms">task_alt</span><h4>Solicitud de contratación registrada</h4><code id="p-code">—</code><dl id="p-dl"></dl><p>Un asesor le enviará el contrato y la factura en las próximas horas hábiles. La prueba de 30 días se activa al confirmar el correo.</p></div>
      <div className="modal-f" data-foot><button className="btn btn-secondary" type="button" data-swap="m-cita">Prefiero agendar una cita</button><button className="btn btn-primary" type="submit">Enviar solicitud</button></div>
    </form>
  </div>
</div>

{/* ================= MODAL · AGENDAR CITA ================= */}
<div className="overlay" id="m-cita" hidden>
  <div className="modal" role="dialog" aria-modal="true" aria-labelledby="t-cita">
    <div className="modal-h"><div><h3 id="t-cita">Agendar cita</h3><p>Reunión de 30 minutos con un asesor. Horario de Lima (GMT−5).</p></div><button className="x" type="button" data-close aria-label="Cerrar"><span className="ms">close</span></button></div>
    <form id="f-cita">
      <div className="modal-b" data-form>
        <fieldset>
          <legend><i>1</i>Motivo y modalidad</legend>
          <div className="fr">
            <div className="fg"><label htmlFor="c-plan">Plan de interés</label><select id="c-plan"><option>Servicios</option><option>Empresa</option><option>Corporativo</option><option>Aún no lo sé</option></select></div>
            <div className="fg"><label htmlFor="c-tema">Tema</label><select id="c-tema"><option>Demostración del sistema</option><option>Resolver dudas de precio</option><option>Migración de datos</option><option>Marca blanca</option></select></div>
          </div>
          <div className="seg" style={{ "--n": 3 } as React.CSSProperties}><label><input type="radio" name="mod" value="Videollamada" defaultChecked /><span>Videollamada<small>Teams o Meet</small></span></label><label><input type="radio" name="mod" value="Llamada telefónica" /><span>Llamada<small>Teléfono</small></span></label><label><input type="radio" name="mod" value="Presencial (Lima)" /><span>Presencial<small>Solo Lima</small></span></label></div>
        </fieldset>
        <fieldset>
          <legend><i>2</i>Fecha y hora</legend>
          <div className="days" id="days" role="group" aria-label="Fecha"></div>
          <div className="slots" id="slots" role="group" aria-label="Hora"></div>
          <div className="pick-err" id="pick-err" hidden>Seleccione una fecha y una hora.</div>
        </fieldset>
        <fieldset>
          <legend><i>3</i>Sus datos</legend>
          <div className="fr">
            <div className="fg"><label htmlFor="c-nom">Nombre y cargo *</label><input id="c-nom" required /></div>
            <div className="fg"><label htmlFor="c-emp">Empresa *</label><input id="c-emp" required /></div>
          </div>
          <div className="fr">
            <div className="fg"><label htmlFor="c-mail">Correo *</label><input id="c-mail" type="email" required /></div>
            <div className="fg"><label htmlFor="c-tel">Teléfono *</label><input id="c-tel" type="tel" required /></div>
          </div>
        </fieldset>
        <label className="check"><input type="checkbox" required /> <span>Acepto la <a href="#" data-legal="privacidad">política de privacidad</a> para coordinar la reunión.</span></label>
      </div>
      <div className="done" data-done hidden><span className="ms">event_available</span><h4>Cita agendada</h4><dl id="c-dl"></dl><p>Le enviaremos la invitación y el enlace de la reunión a su correo.</p></div>
      <div className="modal-f" data-foot><button className="btn btn-secondary" type="button" data-close>Cancelar</button><button className="btn btn-primary" type="submit">Confirmar cita</button></div>
    </form>
  </div>
</div>

{/* ================= MODAL · DEMO ================= */}
<div className="overlay" id="m-demo" hidden>
  <div className="modal sm" role="dialog" aria-modal="true" aria-labelledby="t-demo">
    <div className="modal-h"><div><h3 id="t-demo">Agendar demo</h3><p>Videollamada de 30 minutos con un consultor.</p></div><button className="x" type="button" data-close aria-label="Cerrar"><span className="ms">close</span></button></div>
    <form id="f-demo">
      <div className="modal-b" data-form>
        <div className="fr">
          <div className="fg"><label htmlFor="d1">Nombre y cargo *</label><input id="d1" required placeholder="Ana Torres · Gerente de finanzas" /></div>
          <div className="fg"><label htmlFor="d2">RUC y razón social *</label><input id="d2" required placeholder="20XXXXXXXXX · Empresa S.A.C." /></div>
        </div>
        <div className="fr">
          <div className="fg"><label htmlFor="d3">Correo corporativo *</label><input id="d3" type="email" required placeholder="nombre@empresa.com.pe" /></div>
          <div className="fg"><label htmlFor="d4">Teléfono</label><input id="d4" type="tel" placeholder="9XX XXX XXX" /></div>
        </div>
        <div className="fr">
          <div className="fg"><label htmlFor="d5">Colaboradores</label><select id="d5"><option>1 a 15</option><option>16 a 50</option><option>51 a 200</option><option>Más de 200</option></select></div>
          <div className="fg"><label htmlFor="d6">Interés principal</label><select id="d6"><option>Operación y órdenes de servicio</option><option>Facturación y SUNAT</option><option>Tesorería y cobranzas</option><option>Inventario y almacén</option><option>Marca blanca</option></select></div>
        </div>
        <label className="check"><input type="checkbox" required /> <span>Acepto la <a href="#" data-legal="privacidad">política de privacidad</a> y el uso de mis datos para coordinar la demostración.</span></label>
      </div>
      <div className="done" data-done hidden><span className="ms">event_available</span><h4>Solicitud registrada</h4><p>Un consultor le escribirá en las próximas horas hábiles para confirmar fecha y hora.</p></div>
      <div className="modal-f" data-foot><button className="btn btn-secondary" type="button" data-close>Cancelar</button><button className="btn btn-orange" type="submit">Solicitar demo</button></div>
    </form>
  </div>
</div>

{/* ================= MODAL · VIDEO ================= */}
<div className="overlay" id="m-video" hidden>
  <div className="modal" style={{ maxWidth: '980px', width: '95vw' }} role="dialog" aria-modal="true" aria-labelledby="t-video">
    <div className="modal-h"><div><h3 id="t-video">Video demostración del flujo completo</h3><p>Recorrido guiado de 4 estaciones: de la orden al cobro conciliado con SUNAT.</p></div><button className="x" type="button" data-close aria-label="Cerrar"><span className="ms">close</span></button></div>
    <div className="modal-b" style={{ padding: '16px' }}>
      <DemoVideoPlayer isModal />
    </div>
    <div className="modal-f"><button className="btn btn-secondary" type="button" data-close>Cerrar</button><button className="btn btn-orange" type="button" data-swap="m-demo">Solicitar demo guiada con un especialista</button></div>
  </div>
</div>

{/* ================= MODAL · LIBRO DE RECLAMACIONES ================= */}
<div className="overlay" id="m-lr" hidden>
  <div className="modal" role="dialog" aria-modal="true" aria-labelledby="t-lr">
    <div className="modal-h"><div><h3 id="t-lr">Libro de Reclamaciones Virtual</h3><p>Conforme al Código de Protección y Defensa del Consumidor, Ley N° 29571.</p></div><button className="x" type="button" data-close aria-label="Cerrar"><span className="ms">close</span></button></div>
    <form id="f-lr">
      <div className="modal-b" data-form>
        <div className="lr-meta">
          <div><small>Proveedor</small><b id="lr-prov">GRUPO DE SOLUCIONES CREATIVAS</b></div>
          <div><small>RUC</small><b id="lr-ruc">20607431117</b></div>
          <div><small>Hoja N° · Fecha</small><b id="lr-num">—</b></div>
        </div>
        <fieldset>
          <legend><i>1</i>Identificación del consumidor</legend>
          <div className="fr">
            <div className="fg"><label htmlFor="l1">Nombres y apellidos *</label><input id="l1" required /></div>
            <div className="fg"><label htmlFor="l2">Tipo y N° de documento *</label><input id="l2" required placeholder="DNI / CE / RUC" /></div>
          </div>
          <div className="fr">
            <div className="fg"><label htmlFor="l3">Correo electrónico *</label><input id="l3" type="email" required /></div>
            <div className="fg"><label htmlFor="l4">Teléfono *</label><input id="l4" type="tel" required /></div>
          </div>
          <div className="fg"><label htmlFor="l5">Domicilio</label><input id="l5" placeholder="Dirección, distrito, provincia" /></div>
          <div className="fg"><label htmlFor="l5b">Padre, madre o apoderado (solo si es menor de edad)</label><input id="l5b" /></div>
        </fieldset>
        <fieldset>
          <legend><i>2</i>Identificación del bien contratado</legend>
          <div className="fr">
            <div className="fg"><label htmlFor="l6">Producto o servicio *</label><select id="l6" required><option value="">Seleccione</option><option>Suscripción plan Servicios</option><option>Suscripción plan Empresa</option><option>Plan Corporativo</option><option>Implementación o capacitación</option><option>Soporte técnico</option></select></div>
            <div className="fg"><label htmlFor="l7">Monto reclamado (S/)</label><input id="l7" inputMode="decimal" placeholder="0.00" /></div>
          </div>
          <div className="fg"><label htmlFor="l8">Descripción</label><input id="l8" placeholder="N° de contrato, factura u orden relacionada" /></div>
        </fieldset>
        <fieldset>
          <legend><i>3</i>Detalle de la reclamación</legend>
          <div className="radio-row">
            <label className="radio"><input type="radio" name="tipo" value="Reclamo" required defaultChecked /><span><b>Reclamo</b><small>Disconformidad con el producto o servicio.</small></span></label>
            <label className="radio"><input type="radio" name="tipo" value="Queja" /><span><b>Queja</b><small>Malestar con la atención recibida.</small></span></label>
          </div>
          <div className="fg"><label htmlFor="l9">Detalle *</label><textarea id="l9" required></textarea></div>
          <div className="fg"><label htmlFor="l10">Pedido del consumidor *</label><textarea id="l10" required style={{ height: '68px' }}></textarea></div>
        </fieldset>
        <div className="note">La respuesta se enviará al correo indicado en un plazo no mayor de 15 días hábiles. Presentar este reclamo no impide acudir a otras vías de solución ni es requisito previo para denunciar ante el Indecopi.</div>
        <input type="text" name="website" id="lr-hp" tabIndex={-1} autoComplete="off" aria-hidden="true" className="hp" />
        <p className="lr-err" id="lr-err" role="alert" hidden></p>
        <label className="check"><input type="checkbox" id="lr-ok" required /> <span>Declaro que los datos consignados son verdaderos y acepto su tratamiento para atender esta hoja, según la <a href="#" data-legal="privacidad">política de privacidad</a>.</span></label>
      </div>
      <div className="done" data-done hidden><span className="ms">task_alt</span><h4>Hoja de reclamación registrada</h4><code id="lr-code">—</code><p id="lr-copy">Conserve el código para el seguimiento.</p><button className="btn btn-secondary" type="button" data-lr-pdf><span className="ms">download</span>Descargar constancia (PDF)</button></div>
      <div className="modal-b" data-lookup hidden>
        <p>Consulte el estado y la respuesta de una hoja registrada con su código y su número de documento.</p>
        <div className="fr">
          <div className="fg"><label htmlFor="lr-q-code">Código de la hoja</label><input id="lr-q-code" placeholder="LR-2026-000001" /></div>
          <div className="fg"><label htmlFor="lr-q-doc">N° de documento</label><input id="lr-q-doc" placeholder="DNI / CE / RUC" /></div>
        </div>
        <p className="lr-err" id="lr-q-err" role="alert" hidden></p>
        <div id="lr-q-result" hidden></div>
      </div>
      <div className="modal-f" data-foot><button className="btn btn-secondary" type="button" data-close>Cancelar</button><button className="btn btn-orange" type="submit">Registrar hoja de reclamación</button></div>
    </form>
  </div>
</div>

{/* ================= MODAL · POLÍTICAS ================= */}
<div className="overlay" id="m-legal" hidden>
  <div className="modal" role="dialog" aria-modal="true" aria-labelledby="t-legal">
    <div className="modal-h"><div><h3 id="t-legal">Políticas y condiciones</h3><p>Resumen. El texto completo se publica en intelectaerp.com/legal.</p></div><button className="x" type="button" data-close aria-label="Cerrar"><span className="ms">close</span></button></div>
    <div className="tabs" role="tablist">
      <button type="button" role="tab" data-tab="terminos" aria-selected="true">Términos</button>
      <button type="button" role="tab" data-tab="privacidad" aria-selected="false">Privacidad</button>
      <button type="button" role="tab" data-tab="cookies" aria-selected="false">Cookies</button>
      <button type="button" role="tab" data-tab="sla" aria-selected="false">Nivel de servicio</button>
    </div>
    <div className="modal-b">
      <div className="legal" data-pane="terminos"><h4>Términos y condiciones del servicio</h4><p>El uso de IntelectaERP se rige por el contrato de suscripción entre el cliente y GRUPO DE SOLUCIONES CREATIVAS (RUC 20607431117).</p><ul><li>La suscripción es mensual o anual y se renueva automáticamente salvo aviso de baja.</li><li>El cliente es titular de sus datos y puede exportarlos en cualquier momento.</li><li>Los precios se expresan en dólares más IGV y se facturan electrónicamente.</li><li>Las controversias se someten a la legislación peruana.</li></ul></div>
      <div className="legal" data-pane="privacidad" hidden><h4>Política de privacidad</h4><p>Tratamos datos personales conforme a la Ley N° 29733, Ley de Protección de Datos Personales, y su reglamento.</p><ul><li>Finalidad: prestar el servicio, facturar, dar soporte y, con su consentimiento, enviar comunicaciones comerciales.</li><li>Los datos de los clientes de nuestros usuarios se tratan como encargado de tratamiento.</li><li>Puede ejercer sus derechos de acceso, rectificación, cancelación y oposición escribiendo a privacidad@intelectaerp.com.</li></ul></div>
      <div className="legal" data-pane="cookies" hidden><h4>Política de cookies</h4><ul><li><b>Necesarias:</b> sesión, seguridad y preferencia de idioma. No requieren consentimiento.</li><li><b>Analítica:</b> medición anónima de visitas, solo si usted la acepta.</li><li>Puede cambiar su elección en cualquier momento desde el pie de página.</li></ul></div>
      <div className="legal" data-pane="sla" hidden><h4>Nivel de servicio</h4><ul><li>Disponibilidad mensual objetivo publicada en la página de estado del servicio.</li><li>Mantenimientos programados y comunicados con anticipación.</li><li>Tiempos de respuesta de soporte según el plan contratado.</li></ul></div>
    </div>
    <div className="modal-f"><button className="btn btn-orange" type="button" data-close>Entendido</button></div>
  </div>
</div>

      {/* SaaS Live Registration Modal */}
      {registerModalOpen && (
        <TenantRegisterModal
          isOpen={registerModalOpen}
          onClose={() => setRegisterModalOpen(false)}
          selectedPlan={selectedPlan}
        />
      )}
    </div>
  );
}
