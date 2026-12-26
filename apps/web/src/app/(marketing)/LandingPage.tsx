"use client";

import { useEffect, useMemo, useState } from "react";
import Link from "next/link";
import { TenantRegisterModal } from "@/components/landing/TenantRegisterModal";
import { LandingVideos } from "@/components/landing/LandingVideos";
import { LandingPricing } from "@/components/landing/LandingPricing";
import { LandingBlogPosts } from "@/components/landing/LandingBlogPosts";
import { LandingCases } from "@/components/landing/LandingCases";
import { LandingSections, LandingTextsProvider, T, type LandingData } from "@/components/landing/LandingContent";
import { currentBlocks } from "@/components/landing/blocks";
import { LiveOverlay } from "@/components/landing/LiveOverlay";
import { isLiveMessage, type FromLanding, type ToLanding } from "@/components/landing/live";
import { apiFetch } from "@/lib/api";
import { APP_HEADERS } from "@/lib/auth";
import type { SaasPlan, SelectedPlan, BillingPeriod } from "@/types/saas-plan";
import { applyLandingLang, savedLandingLang, type LandingLang } from "./landing-i18n";
import { initLanding } from "./landing-init";
import "./landing-home.css";

/**
 * Orden y ocultos publicados ya en el HTML: sin esto se verían en su lugar de siempre hasta que el
 * navegador ejecuta la página y los mueve. Solo claves válidas (la API las valida igual).
 */
function initialBlocksCss(blocks: { order: string[]; hidden: string[] }): string {
  const ok = (k: string) => /^[a-z0-9-]{1,40}$/.test(k);
  const order = blocks.order.filter(ok).map((k, i) => `#blocks>[data-block="${k}"]{order:${i}}`).join("");
  const hidden = blocks.hidden.filter(ok).map((k) => `#blocks>[data-block="${k}"]{display:none}`).join("");
  // Lo que no está en el orden guardado (una sección nueva, un bloque agregado después) va antes del llamado final.
  const cta = blocks.order.indexOf("cta");
  return `#blocks{display:flex;flex-direction:column}#blocks>*{order:${cta >= 0 ? cta : blocks.order.length}}${order}${hidden}`;
}

/** Preguntas fijas. Al cambiar una, cambie también su traducción en landing-en.ts. */
const FAQ: [string, string][] = [
  ["¿Cómo migramos desde Excel u otro sistema contable?", "Entregamos plantillas para clientes, proveedores, servicios, saldos y activos. Un consultor acompaña la carga y la cuadra con los saldos de su sistema contable."],
  ["¿Necesito contratar un OSE o proveedor de facturación aparte?", "No. IntelectaERP genera el XML en formato UBL 2.1, lo envía y recibe el CDR. No cobramos por comprobante emitido."],
  ["¿Cómo funcionan las bolsas de horas?", "En cada contrato define la bolsa y la tarifa por nivel. El sistema descuenta las horas de los partes, avisa al 80 % de consumo y factura el excedente al cierre del periodo."],
  ["¿Calcula detracciones y operaciones en dólares?", "Sí. Identifica los servicios afectos por código y porcentaje, y guarda el tipo de cambio de emisión y de cobro para registrar la diferencia."],
  ["¿Qué pasa con mi información si cancelo?", "Puede exportar todo en Excel, CSV o JSON en cualquier momento. Después de la baja mantiene el acceso de exportación durante 90 días."],
];

/** El logo de siempre; en tema oscuro, su versión en blanco. */
function Logo() {
  return (
    <>
      <img className="on-light" src="/brand/intelectaerp-logo.png" width={176} height={33} alt="" />
      <img className="on-night" src="/brand/intelectaerp-logo-blanco.png" width={176} height={33} alt="" />
    </>
  );
}

/**
 * La landing. `initial` es el contenido publicado (textos, orden, ocultos y secciones nuevas) que
 * la página del servidor ya leyó: así llega con los textos editados desde el primer momento, sin
 * mostrar antes los de siempre. Con ?preview=1 (y en el editor en vivo) se cambia por el borrador.
 */
export function LandingPage({ initial }: { initial: LandingData | null }) {
  const [registerModalOpen, setRegisterModalOpen] = useState(false);
  const [selectedPlan, setSelectedPlan] = useState<SelectedPlan | null>(null);
  const [theme, setTheme] = useState<"light" | "dark">("light");
  const [lang, setLang] = useState<LandingLang>("es");
  // Textos, secciones nuevas y orden (Consola → Landing → Secciones). Con ?preview=1 y sesión de
  // superadmin, los borradores; si no, lo publicado.
  const [content, setContent] = useState<LandingData | null>(initial);
  // Editor en vivo: la consola tiene esta página en un iframe y le pasa el borrador sin guardar.
  const [live, setLive] = useState<{ names: Record<string, string>; selected: string | null } | null>(null);

  useEffect(() => {
    const q = new URLSearchParams(window.location.search);
    if (q.get("live") !== "1" || q.get("preview") !== "1" || window.parent === window) return;
    const parent = window.parent;
    const onMessage = (e: MessageEvent) => {
      if (!isLiveMessage<ToLanding>(e, parent)) return;
      const m = e.data;
      if (m.type === "landing-live:state") {
        setContent({ ...m.data, preview: true });
        setLive({ names: m.names, selected: m.selected });
        setLang((prev) => {
          if (prev !== m.lang) applyLandingLang(m.lang, false);
          return m.lang;
        });
        setTheme(m.theme);
        document.documentElement.dataset.theme = m.theme;
        document.documentElement.classList.toggle("dark", m.theme === "dark");
      } else if (m.type === "landing-live:scroll") {
        document.getElementById(m.key)?.scrollIntoView({ behavior: "smooth", block: "start" });
      }
    };
    window.addEventListener("message", onMessage);
    parent.postMessage({ type: "landing-live:ready" } satisfies FromLanding, window.location.origin);
    return () => window.removeEventListener("message", onMessage);
  }, []);

  const postToEditor = (m: FromLanding) => window.parent.postMessage(m, window.location.origin);

  useEffect(() => {
    let cancelled = false;
    async function load() {
      const q = new URLSearchParams(window.location.search);
      // En vivo el contenido llega de la consola.
      if (q.get("live") === "1" && q.get("preview") === "1" && window.parent !== window) return;
      // Lo publicado ya llegó con la página: solo se vuelve a pedir si el servidor no pudo leerlo.
      if (q.get("preview") !== "1" && initial) return;
      if (q.get("preview") === "1") {
        try {
          // fetch directo: sin sesión, apiFetch cerraría la sesión y llevaría al ingreso.
          const res = await fetch(`${process.env.NEXT_PUBLIC_API_URL ?? ""}/v1/superadmin/landing/preview`, { credentials: "include", headers: { Accept: "application/json", ...APP_HEADERS } });
          if (res.ok) {
            const data = (await res.json()) as LandingData;
            if (!cancelled) setContent(data);
            return;
          }
        } catch {
          // sin sesión o sin red: se muestra lo publicado
        }
      }
      try {
        const data = await apiFetch<LandingData>("/v1/public/landing");
        if (!cancelled) setContent(data);
      } catch {
        if (!cancelled) setContent({ blocks: null, sections: [], texts: {} });
      }
    }
    void load();
    return () => { cancelled = true; };
  }, []);

  // El orden guardado antes del rediseño nombra bloques que ya no existen: se lee con el orden nuevo.
  const shown = useMemo(() => (content ? { ...content, blocks: currentBlocks(content.blocks) } : null), [content]);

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
      // Sin elección propia, claro: es el tema con el que se diseñó la página pública.
      const initial = saved === "dark" ? "dark" : "light";
      setTheme(initial);
      document.documentElement.dataset.theme = initial;
      document.documentElement.classList.toggle("dark", initial === "dark");
    } catch {
      // sin almacenamiento: tema del sistema
    }

    initLanding();
    // El idioma elegido en una visita anterior.
    const liveMode = new URLSearchParams(window.location.search).get("live") === "1" && window.parent !== window;
    if (!liveMode && savedLandingLang() === "en") {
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
      } catch {
        // sin almacenamiento: el tema vale para esta visita
      }
    }
  };

  return (
    <LandingTextsProvider texts={content?.texts ?? {}} lang={lang} live={Boolean(live)}>
    <div className={`intelecta-landing-container${live ? " live" : ""}`} data-theme={theme}>
      {content === initial && shown?.blocks && <style>{initialBlocksCss(shown.blocks)}</style>}
      {live && <LiveOverlay names={live.names} selected={live.selected} post={postToEditor} />}
      {content?.preview && !live && (
        <div className="preview-bar" role="status">
          <span className="ms">visibility</span>
          <span><b>Vista previa: no publicada.</b> Así se verán los borradores; los visitantes siguen viendo lo publicado.</span>
          <a href="/superadmin/landing">Volver a la consola</a>
        </div>
      )}
      <LandingSections data={shown} lang={lang} />
      {/* ================= CABECERA ================= */}
<header className="lp-top">
  <div className="lp-wrap lp-top-in">
    <a className="lp-logo" href="#top" aria-label="IntelectaERP, inicio">
      <Logo />
    </a>
    <nav className="lp-nav" aria-label="Principal">
      <a href="#recorrido">Cómo funciona</a>
      <a href="#demo">Videos</a>
      <a href="#modulos">Módulos</a>
      <a href="#implementacion">Implementación</a>
      <a href="#precios">Planes</a>
      <a href="#faq">Preguntas</a>
    </nav>
    <div className="lp-top-r">
      <details className="login-menu lp-login">
        <summary>Ingresar</summary>
        <div className="login-menu-pop">
          <a href="/ingresar"><span><strong>Ingresar a mi empresa</strong><small>Para los equipos que usan el sistema</small></span></a>
          <a href="/clientes"><span><strong>Portal de clientes</strong><small>Cotizaciones, facturas y pagos</small></span></a>
        </div>
      </details>
      <button className="lp-btn lp-btn-solid lp-top-cta" type="button" data-open="m-demo">Agendar demo</button>
      <button className="lp-burger" type="button" aria-label="Abrir menú" aria-expanded="false" aria-controls="mnav" id="burger"><svg aria-hidden="true" width="20" height="20" viewBox="0 0 20 20" fill="none" stroke="currentColor" strokeWidth="2"><path d="M2 5h16M2 10h16M2 15h16" /></svg></button>
    </div>
  </div>
  <div className="lp-mnav" id="mnav" hidden>
    <div className="lp-wrap">
      <a href="#recorrido">Cómo funciona</a>
      <a href="#demo">Videos</a>
      <a href="#modulos">Módulos</a>
      <a href="#implementacion">Implementación</a>
      <a href="#precios">Planes</a>
      <a href="#faq">Preguntas</a>
      <Link href="/blog">Blog</Link>
      <a href="/ingresar">Ingresar a mi empresa</a>
      <a href="/clientes">Portal de clientes</a>
      <button className="lp-btn lp-btn-solid" type="button" data-open="m-demo">Agendar demo</button>
    </div>
  </div>
</header>

<main id="top">
{/* ================= PORTADA ================= */}
<section className="hero lp-hero">
  <div className="lp-wrap">
    <div className="lp-hero-copy">
      <h1><T k="hero.title">El ERP de las empresas que venden servicios</T></h1>
      <div>
        <p><T k="hero.sub">Órdenes de trabajo, facturación, cobranza y contabilidad en un solo sistema, para consultoras, ingenierías, integradores y empresas de mantenimiento del Perú.</T></p>
        <div className="lp-hero-cta">
          <button className="lp-btn lp-btn-white" type="button" data-open="m-demo"><T k="hero.cta1">Agendar demo de 30 minutos</T></button>
          <a href="#demo"><T k="hero.cta2">Ver el video de 4 minutos</T></a>
        </div>
      </div>
    </div>
    <figure>
      <img className="lp-shot-hero" src="/landing/flujo-de-caja.webp" width={1920} height={890} fetchPriority="high" alt="Flujo de caja proyectado a 13 semanas en IntelectaERP" />
      <figcaption><T k="hero.note">Pantalla real: flujo de caja a 13 semanas. Servicios Técnicos Andinos S.A.C. es una empresa de ejemplo.</T></figcaption>
    </figure>
  </div>
</section>

<div id="blocks">
{/* ================= RECORRIDO: una orden real, pantalla por pantalla ================= */}
<section data-block="proceso" data-name="Cómo funciona" className="lp-sec" id="recorrido">
  <div className="lp-wrap lp-tour">
    <div className="lp-head">
      <h2><T k="proceso.title">Una visita técnica, desde la orden hasta el asiento contable</T></h2>
      <p><T k="proceso.sub">Este es un mantenimiento de bombas de S/ 2,450.00 más IGV, tal como queda en el sistema. Nadie vuelve a digitar un dato: cada área continúa lo que dejó la anterior.</T></p>
    </div>
    <div className="lp-tour-pair">
      <div className="lp-step">
        <div>
          <h3><T k="proceso.s1-title">1. Operaciones asigna la orden</T></h3>
          <p><T k="proceso.s1-text">La orden nace del contrato, con su checklist. El sistema comprueba que el técnico tenga libre ese horario.</T></p>
        </div>
        <img className="lp-shot" src="/landing/orden-de-trabajo.webp" width={1032} height={707} loading="lazy" alt="Orden de trabajo OT-2026-0003 con sus estados y su checklist" />
      </div>
      <div className="lp-step lp-step-phone">
        <div>
          <h3><T k="proceso.s2-title">2. El técnico la atiende desde su celular</T></h3>
          <p><T k="proceso.s2-text">Ve su ruta, completa el checklist y registra repuestos, incluso sin señal.</T></p>
        </div>
        <div className="lp-phone"><img src="/landing/app-del-tecnico.webp" width={780} height={1560} loading="lazy" alt="App del técnico en el celular: la visita en el mapa y su checklist" /></div>
      </div>
    </div>
    <div className="lp-step lp-step-wide">
      <div>
        <h3><T k="proceso.s3-title">3. Finanzas factura lo que se ejecutó</T></h3>
        <p><T k="proceso.s3-text">Al cerrar la orden aparece en «Por facturar», con el monto pactado en el contrato y el IGV calculado.</T></p>
      </div>
      <img className="lp-shot lp-strip" src="/landing/por-facturar.webp" width={1551} height={403} loading="lazy" alt="Lista Por facturar con la orden OT-2026-0003 por S/ 2,891.00" />
    </div>
    <div className="lp-step lp-step-wide">
      <div>
        <h3><T k="proceso.s4-title">4. El abono se concilia con el banco</T></h3>
        <p><T k="proceso.s4-text">Se importa el extracto y cada línea se empareja con su cobro por monto y número de operación.</T></p>
      </div>
      <img className="lp-shot lp-strip" src="/landing/conciliacion.webp" width={1554} height={468} loading="lazy" alt="Extracto bancario con el abono de S/ 2,544.00 conciliado" />
    </div>
    <div className="lp-step lp-step-wide">
      <div>
        <h3><T k="proceso.s5-title">5. Contabilidad ya tiene los asientos</T></h3>
        <p><T k="proceso.s5-text">El repuesto, la venta, la detracción y el cobro quedan registrados con sus cuentas, listos para revisar.</T></p>
      </div>
      <img className="lp-shot lp-strip" src="/landing/libro-diario.webp" width={1551} height={382} loading="lazy" alt="Libro diario con los cuatro asientos de la orden" />
    </div>
  </div>
</section>

{/* ================= VIDEOS ================= */}
<section data-block="video" data-name="Videos" className="lp-sec lp-deep" id="demo">
  <div className="lp-wrap">
    <div className="lp-head">
      <h2><T k="video.title">Véalo funcionando</T></h2>
      <p><T k="video.sub">Grabado en el sistema real con una empresa de ejemplo. Los videos llevan subtítulos y no tienen sonido.</T></p>
    </div>
    <LandingVideos />
  </div>
</section>

{/* ================= MÓDULOS ================= */}
<section data-block="modulos" data-name="Módulos" className="lp-sec" id="modulos">
  <div className="lp-wrap">
    <div className="lp-head"><h2><T k="modulos.title">Lo que cubre el sistema, área por área</T></h2></div>
    <div className="lp-areas">
      <div>
        <h3>Comercial</h3>
        <dl>
          <div><dt>CRM y cotizaciones</dt><dd>Propuestas por perfiles y horas, con el margen proyectado antes de enviarlas.</dd></div>
          <div><dt>Contratos y SLA</dt><dd>Bolsas de horas con aviso al 80 %, recargos y tiempos de respuesta pactados.</dd></div>
        </dl>
      </div>
      <div>
        <h3>Operaciones</h3>
        <dl>
          <div><dt>Órdenes de servicio</dt><dd>Asignación, checklist, fotos, ubicación y conformidad del cliente.</dd></div>
          <div><dt>Inventario y almacén</dt><dd>Kárdex valorizado y almacén móvil por técnico. Cada consumo va a su orden.</dd></div>
          <div><dt>Activos fijos</dt><dd>Actas de entrega, custodia por responsable y depreciación mensual.</dd></div>
        </dl>
      </div>
      <div>
        <h3>Finanzas y SUNAT</h3>
        <dl>
          <div><dt>Facturación electrónica</dt><dd>Factura, boleta y notas en UBL 2.1, con detracción y retención.</dd></div>
          <div><dt>Cobranzas</dt><dd>Cuentas por cobrar con seguimiento a 30, 60 y 90 días.</dd></div>
          <div><dt>Tesorería</dt><dd>Conciliación, pagos masivos a proveedores y flujo de caja a 90 días.</dd></div>
          <div><dt>Soles y dólares</dt><dd>Tipo de cambio diario y diferencia de cambio calculada.</dd></div>
          <div><dt>Integración contable</dt><dd>Asientos listos para Concar, Siscont o Contasis.</dd></div>
        </dl>
      </div>
      <div>
        <h3>Personas</h3>
        <dl>
          <div><dt>Personal</dt><dd>Costo por hora, vacaciones y ausencias con aprobación.</dd></div>
          <div><dt>Portal del cliente y app del técnico</dt><dd>El cliente consulta sus órdenes y comprobantes. El técnico trabaja en campo.</dd></div>
        </dl>
      </div>
    </div>
  </div>
</section>

{/* ================= COMPARATIVA ================= */}
<section data-block="comparativa" data-name="Comparativa" className="lp-sec">
  <div className="lp-wrap">
    <div className="lp-head"><h2><T k="comparativa.title">Frente a lo que suele usarse hoy</T></h2></div>
    <div className="lp-scroll" tabIndex={0} role="region" aria-label="Comparativa">
      <table className="lp-cmp">
        <thead><tr><th scope="col">Lo que necesita</th><th scope="col" className="us">IntelectaERP</th><th scope="col">Excel y sistema contable</th><th scope="col">ERP genérico</th></tr></thead>
        <tbody>
          <tr><th scope="row">Orden de servicio con parte firmado</th><td className="us">Incluida</td><td>No existe</td><td>Requiere desarrollo</td></tr>
          <tr><th scope="row">Tarifas, bolsas de horas y SLA por contrato</th><td className="us">Configurables</td><td>A mano</td><td>Parcial</td></tr>
          <tr><th scope="row">Facturación con detracción</th><td className="us">Incluida</td><td>Con otro proveedor</td><td>Con un conector</td></tr>
          <tr><th scope="row">Repuestos cargados a cada orden</th><td className="us">Incluido</td><td>A mano</td><td>Sin enlace a la orden</td></tr>
          <tr><th scope="row">Puesta en marcha</th><td className="us">5 a 10 días hábiles</td><td>Inmediata, sin control</td><td>3 a 9 meses</td></tr>
        </tbody>
      </table>
    </div>
  </div>
</section>

{/* ================= IMPLEMENTACIÓN ================= */}
<section data-block="implementacion" data-name="Implementación" className="lp-sec" id="implementacion">
  <div className="lp-wrap">
    <div className="lp-head">
      <h2><T k="implementacion.title">Diez días hábiles para empezar a operar</T></h2>
      <p><T k="implementacion.sub">Un consultor asignado carga sus propios datos con usted. Cada etapa se valida antes de pasar a la siguiente.</T></p>
    </div>
    <ol className="lp-days">
      <li><b>Días 1 y 2</b><h3>Configuración</h3><p>Empresa y series, certificado digital, clave SOL, usuarios y permisos.</p></li>
      <li><b>Días 3 a 5</b><h3>Migración</h3><p>Clientes, proveedores, servicios, saldos por cobrar y pagar, activos y personal.</p></li>
      <li><b>Días 6 a 8</b><h3>Capacitación</h3><p>Sesiones de dos horas por rol y pruebas con casos reales de su empresa.</p></li>
      <li><b>Días 9 y 10</b><h3>Salida en vivo</h3><p>Primer comprobante en producción y 30 días de soporte reforzado.</p></li>
    </ol>
  </div>
</section>

{/* ================= PLANES ================= */}
<LandingPricing onSelectPlan={handleSelectPlan} />

{/* ================= SEGURIDAD ================= */}
<section data-block="arquitectura" data-name="Seguridad" className="lp-sec lp-deep" id="arquitectura">
  <div className="lp-wrap lp-split">
    <div className="lp-head">
      <h2><T k="arquitectura.title">Lo que preguntará su área de sistemas</T></h2>
      <p><T k="arquitectura.sub">Y también su auditor.</T></p>
    </div>
    <div className="lp-points">
      <div><h3>Datos separados por empresa</h3><p>El aislamiento está en la base de datos: cada consulta solo alcanza los registros de su razón social.</p></div>
      <div><h3>Permisos por rol y alcance</h3><p>Cada persona ve lo propio, lo de su equipo, su sede o toda la empresa.</p></div>
      <div><h3>Auditoría que no se altera</h3><p>Los movimientos quedan registrados y la aplicación no puede modificarlos ni borrarlos.</p></div>
      <div><h3>Respaldos diarios cifrados</h3><p>Copias automáticas y exportación de sus datos cuando los necesite.</p></div>
      <div><h3>Cambios de SUNAT incluidos</h3><p>Actualizamos formatos y validaciones para todos los clientes, sin costo extra.</p></div>
      <div><h3>API documentada</h3><p>Para conectar Power BI, su mesa de ayuda o su contabilidad actual.</p></div>
    </div>
  </div>
</section>

{/* ================= CASOS (Consola → Casos; sin casos publicados no se muestra) ================= */}
<section data-block="casos" data-name="Casos" className="lp-sec" id="casos">
  <div className="lp-wrap">
    <div className="lp-head"><h2><T k="casos.title">Empresas de servicios que ordenaron su operación</T></h2></div>
    <LandingCases />
  </div>
</section>

{/* ================= PREGUNTAS ================= */}
<section data-block="faq" data-name="Preguntas frecuentes" className="lp-sec" id="faq">
  <div className="lp-wrap lp-split">
    <div className="lp-head">
      <h2><T k="faq.title">Antes de contratar</T></h2>
      <p><T k="faq.help-text">Si su consulta no está aquí, escríbanos o abra el chat. Atendemos de lunes a viernes, de 8:00 a 18:00.</T></p>
      <div className="lp-faq-help">
        <a href="mailto:ventas@intelectaerp.com">ventas@intelectaerp.com</a>
        <button className="lp-btn lp-btn-line" type="button" id="faq-chat">Abrir chat</button>
        {/* Aparece solo si hay un WhatsApp en Consola → Configuración. */}
        <a href="#" data-wa target="_blank" rel="noopener noreferrer" hidden>Escribir por WhatsApp</a>
      </div>
    </div>
    <div className="faq-list">
      {FAQ.map(([q, a], i) => (
        <div key={q} className={`faq-item${i === 0 ? " open" : ""}`}>
          <button className="faq-q" type="button" aria-expanded={i === 0}>{q}<span className="ic"><span className="ms">add</span></span></button>
          <div className="faq-a"><div><p>{a}</p></div></div>
        </div>
      ))}
    </div>
  </div>
</section>

{/* ================= BLOG Y BOLETÍN ================= */}
<section data-block="blog" data-name="Blog y boletín" className="lp-sec" id="blog">
  <div className="lp-wrap lp-split lp-blog">
    <div>
      <h2><T k="blog.title">Guías para gerencia y finanzas</T></h2>
      <LandingBlogPosts />
      <Link className="lp-link" href="/blog">Ver todos los artículos</Link>
    </div>
    <div className="lp-news">
      <h3><T k="blog.news-title">Boletín mensual</T></h3>
      <p><T k="blog.news-sub">Cambios normativos y buenas prácticas, una vez al mes.</T></p>
      <form id="f-news" noValidate>
        <div className="news-row"><input type="email" name="email" required placeholder="correo@empresa.com.pe" aria-label="Correo electrónico" autoComplete="email" /><button className="lp-btn lp-btn-line" type="submit">Suscribirme</button></div>
        <input type="text" name="website" tabIndex={-1} autoComplete="off" aria-hidden="true" className="hp" />
        <label className="news-consent"><input type="checkbox" name="consent" required /> <span>Acepto recibir el boletín mensual y que mi correo se use solo para eso. Puedo darme de baja cuando quiera.</span></label>
        <small className="news-msg" role="status" hidden></small>
      </form>
    </div>
  </div>
</section>

{/* ================= LLAMADO FINAL ================= */}
<section data-block="cta" data-name="Llamado final" className="lp-final">
  <div className="lp-wrap">
    <div className="lp-head">
      <h2><T k="cta.title">Véalo con una orden de su propia empresa</T></h2>
      <p><T k="cta.text">En 30 minutos un consultor recorre un caso típico de su sector y responde sobre migración, plan y fechas.</T></p>
    </div>
    <button className="lp-btn lp-btn-white" type="button" data-open="m-demo"><T k="cta.btn1">Agendar demo de 30 minutos</T></button>
  </div>
</section>
</div>
</main>

{/* ================= PIE ================= */}
<footer className="lp-foot">
  <div className="lp-wrap">
    <div className="lp-foot-cols">
      <div className="lp-foot-brand">
        <img src="/brand/intelectaerp-logo-blanco.png" width={176} height={33} alt="IntelectaERP" loading="lazy" />
        <p><T k="foot.text">ERP en la nube para consultoras, ingenierías, integradores y empresas de mantenimiento en Perú.</T></p>
        <p>GRUPO DE SOLUCIONES CREATIVAS<br />RUC 20607431117<br />Lima, Perú</p>
      </div>
      <div><h2>Producto</h2><ul><li><a href="#modulos">Módulos</a></li><li><a href="#demo">Videos</a></li><li><a href="#precios">Planes</a></li><li><a href="#implementacion">Implementación</a></li></ul></div>
      <div><h2>Empresa</h2><ul><li><Link href="/nosotros">Nosotros</Link></li><li><Link href="/blog">Blog</Link></li><li><a href="#casos">Casos</a></li><li><Link href="/contacto">Contacto</Link></li></ul></div>
      <div><h2>Acceso y ayuda</h2><ul><li><a href="/ingresar">Mi empresa</a></li><li><a href="/clientes">Portal de clientes</a></li><li><button type="button" data-chat>Chat en línea</button></li><li hidden><a href="#" data-wa target="_blank" rel="noopener noreferrer">WhatsApp</a></li></ul></div>
      <div><button className="lp-lr" type="button" data-open="m-lr"><b>Libro de Reclamaciones</b><small>Ley N° 29571, Indecopi</small></button></div>
    </div>
    <div className="lp-foot-bot">
      <span>© 2026 IntelectaERP</span>
      <div className="lp-foot-legal">
        <button type="button" data-legal="terminos">Términos</button>
        <button type="button" data-legal="privacidad">Privacidad</button>
        <button type="button" data-legal="cookies">Cookies</button>
        <button type="button" data-legal="sla">Nivel de servicio</button>
      </div>
      <div className="lp-foot-prefs">
        <div className="lang" role="group" aria-label="Idioma">
          <button type="button" aria-pressed={lang === "es"} onClick={() => chooseLang("es")} lang="es" title="Español">ES</button>
          <button type="button" aria-pressed={lang === "en"} onClick={() => chooseLang("en")} lang="en" title="English">EN</button>
        </div>
        <button id="theme-toggle" type="button" onClick={toggleTheme}>{theme === "dark" ? "Tema claro" : "Tema oscuro"}</button>
      </div>
    </div>
  </div>
</footer>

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


{/* ================= MODAL · DEMO ================= */}
<div className="overlay" id="m-demo" hidden>
  <div className="modal" role="dialog" aria-modal="true" aria-labelledby="t-demo">
    <div className="modal-h"><div><h3 id="t-demo">Agendar demo</h3><p>Reunión de 30 minutos con un consultor. Horario de Lima (GMT−5).</p></div><button className="x" type="button" data-close aria-label="Cerrar"><span className="ms">close</span></button></div>
    <form id="f-demo">
      <div className="modal-b" data-form>
        <div className="fr">
          <div className="fg"><label htmlFor="d1">Nombre y cargo *</label><input id="d1" required maxLength={200} autoComplete="name" placeholder="Ana Torres, gerente de finanzas" /></div>
          <div className="fg"><label htmlFor="d2">Empresa o RUC *</label><input id="d2" required maxLength={250} autoComplete="organization" placeholder="Empresa S.A.C." /></div>
        </div>
        <div className="fr">
          <div className="fg"><label htmlFor="d3">Correo corporativo *</label><input id="d3" type="email" required maxLength={255} autoComplete="email" placeholder="nombre@empresa.com.pe" /></div>
          <div className="fg"><label htmlFor="d4">Celular</label><input id="d4" type="tel" maxLength={40} autoComplete="tel" placeholder="9XX XXX XXX" /></div>
        </div>
        {/* Lo opcional va plegado; sin abrirlo, nada de esto se envía como si la persona lo hubiera elegido. */}
        <details className="more">
          <summary>Elegir fecha y dar más detalles (opcional)</summary>
          <div>
            <div className="fr">
              <div className="fg"><label htmlFor="d7">Fecha preferida</label><input id="d7" type="date" /></div>
              <div className="fg"><label htmlFor="d8">Franja horaria</label><select id="d8"><option value="ANY">Cualquier hora</option><option value="MORNING">Mañana (9:00 a 13:00)</option><option value="AFTERNOON">Tarde (14:00 a 18:00)</option></select></div>
            </div>
            <div className="seg" role="radiogroup" aria-label="Modalidad" style={{ "--n": 3 } as React.CSSProperties}><label><input type="radio" name="dmod" value="VIDEO" defaultChecked /><span>Videollamada<small>Teams o Meet</small></span></label><label><input type="radio" name="dmod" value="PHONE" /><span>Llamada<small>Teléfono</small></span></label><label><input type="radio" name="dmod" value="ONSITE" /><span>Presencial<small>Solo Lima</small></span></label></div>
            <div className="fr">
              <div className="fg"><label htmlFor="d5">Colaboradores</label><select id="d5"><option value="">Sin indicar</option><option>1 a 15</option><option>16 a 50</option><option>51 a 200</option><option>Más de 200</option></select></div>
              <div className="fg"><label htmlFor="d6">Interés principal</label><select id="d6"><option value="">Sin indicar</option><option>Operación y órdenes de servicio</option><option>Facturación y SUNAT</option><option>Tesorería y cobranzas</option><option>Inventario y almacén</option><option>Marca blanca</option></select></div>
            </div>
            <div className="fg"><label htmlFor="d9">Comentarios</label><textarea id="d9" maxLength={2000} style={{ height: '66px' }} placeholder="Sistema actual, número de sedes, módulos de interés…"></textarea></div>
          </div>
        </details>
        <input type="text" name="website" id="d-hp" tabIndex={-1} autoComplete="off" aria-hidden="true" className="hp" />
        <p className="lr-err" id="d-err" role="alert" hidden></p>
        <label className="check"><input type="checkbox" id="d-ok" required /> <span>Acepto la <a href="#" data-legal="privacidad">política de privacidad</a> y el uso de mis datos para coordinar la demostración.</span></label>
      </div>
      <div className="done" data-done hidden><span className="ms">event_available</span><h4>Solicitud registrada</h4><p>Un consultor le escribirá en las próximas horas hábiles para confirmar fecha y hora.</p></div>
      <div className="modal-f" data-foot><button className="btn btn-secondary" type="button" data-close>Cancelar</button><button className="btn btn-orange" type="submit">Solicitar demo</button></div>
    </form>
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
    <div className="modal-h"><div><h3 id="t-legal">Políticas y condiciones</h3><p>Resumen. Abre cada documento para leer el texto completo vigente.</p></div><button className="x" type="button" data-close aria-label="Cerrar"><span className="ms">close</span></button></div>
    <div className="tabs" role="tablist">
      <button type="button" role="tab" data-tab="terminos" aria-selected="true">Términos</button>
      <button type="button" role="tab" data-tab="privacidad" aria-selected="false">Privacidad</button>
      <button type="button" role="tab" data-tab="cookies" aria-selected="false">Cookies</button>
      <button type="button" role="tab" data-tab="sla" aria-selected="false">Nivel de servicio</button>
    </div>
    <div className="modal-b">
      <div className="legal" data-pane="terminos"><h4>Términos y condiciones del servicio</h4><p>El uso de IntelectaERP se rige por el contrato de suscripción entre el cliente y GRUPO DE SOLUCIONES CREATIVAS (RUC 20607431117).</p><ul><li>La suscripción es mensual o anual y se renueva automáticamente salvo aviso de baja.</li><li>El cliente es titular de sus datos y puede exportarlos en cualquier momento.</li><li>Los precios se expresan en dólares más IGV y se facturan electrónicamente.</li><li>Las controversias se someten a la legislación peruana.</li></ul><p><a className="legal-full" href="/terminos" target="_blank" rel="noopener noreferrer">Leer el texto completo</a></p></div>
      <div className="legal" data-pane="privacidad" hidden><h4>Política de privacidad</h4><p>Tratamos datos personales conforme a la Ley N° 29733, Ley de Protección de Datos Personales, y su reglamento.</p><ul><li>Finalidad: prestar el servicio, facturar, dar soporte y, con su consentimiento, enviar comunicaciones comerciales.</li><li>Los datos de los clientes de nuestros usuarios se tratan como encargado de tratamiento.</li><li>Puede ejercer sus derechos de acceso, rectificación, cancelación y oposición escribiendo a privacidad@intelectaerp.com.</li></ul><p><a className="legal-full" href="/privacidad" target="_blank" rel="noopener noreferrer">Leer el texto completo</a></p></div>
      <div className="legal" data-pane="cookies" hidden><h4>Política de cookies</h4><ul><li><b>Necesarias:</b> sesión, seguridad y preferencia de idioma. No requieren consentimiento.</li><li><b>Analítica:</b> medición anónima de visitas, solo si usted la acepta.</li><li>Puede cambiar su elección en cualquier momento desde el pie de página.</li></ul><p><a className="legal-full" href="/cookies" target="_blank" rel="noopener noreferrer">Leer el texto completo</a></p></div>
      <div className="legal" data-pane="sla" hidden><h4>Nivel de servicio</h4><ul><li>Disponibilidad mensual objetivo publicada en la página de estado del servicio.</li><li>Mantenimientos programados y comunicados con anticipación.</li><li>Tiempos de respuesta de soporte según el plan contratado.</li></ul><p><a className="legal-full" href="/nivel-de-servicio" target="_blank" rel="noopener noreferrer">Leer el texto completo</a></p></div>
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
    </LandingTextsProvider>
  );
}
