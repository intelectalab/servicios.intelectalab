import type { Metadata } from "next";
import Link from "next/link";
import { BlogChrome } from "@/components/blog/BlogChrome";
import { fetchProvider } from "@/lib/blog-server";

export const metadata: Metadata = {
  title: "Nosotros · IntelectaERP",
  description: "IntelectaERP es el ERP en la nube para consultoras, ingenierías, integradores y empresas de mantenimiento en Perú.",
  alternates: { canonical: "/nosotros" },
};

const PRINCIPLES: [string, string, string][] = [
  ["hub", "Un solo dato para toda la empresa", "La cotización se vuelve contrato, orden, trabajo en campo, comprobante, cobro y asiento contable sin volver a digitar nada."],
  ["flag", "Hecho para Perú", "Facturación electrónica SUNAT, detracciones, tipo de cambio oficial y feriados nacionales, en castellano."],
  ["shield_lock", "Sus datos, separados de los demás", "Cada empresa queda aislada en la propia base de datos: una consulta solo ve los registros de su razón social."],
  ["support_agent", "Acompañamiento en la puesta en marcha", "Un asistente guía la configuración inicial con plantillas por rubro, y un consultor acompaña la migración de sus datos."],
];

/** Nosotros: quiénes están detrás de IntelectaERP y qué resuelve. */
export default async function AboutPage() {
  const provider = await fetchProvider();

  return (
    <BlogChrome section="Nosotros">
      <section className="sec">
        <div className="wrap" style={{ maxWidth: "920px" }}>
          <div className="sec-head" style={{ marginBottom: "22px" }}>
            <span className="eyebrow">Nosotros</span>
            <h1 style={{ fontSize: "clamp(1.8rem,3vw,2.4rem)" }}>Un ERP pensado para las empresas de servicios en Perú</h1>
          </div>
          <p style={{ fontSize: "17px", lineHeight: 1.65, color: "var(--ink-2)" }}>
            IntelectaERP nace para consultoras, ingenierías, integradores y empresas de mantenimiento que hoy reparten su operación entre hojas de cálculo,
            el sistema de facturación y la contabilidad. Lo reunimos en un solo sistema en la nube: comercial, operaciones y técnicos en campo, inventario,
            facturación electrónica, tesorería y contabilidad.
          </p>

          <div style={{ display: "grid", gap: "14px", gridTemplateColumns: "repeat(auto-fit,minmax(300px,1fr))", margin: "32px 0" }}>
            {PRINCIPLES.map(([icon, title, text]) => (
              <article key={title} style={{ border: "1px solid var(--line)", borderRadius: "10px", padding: "18px", background: "var(--surface)" }}>
                <span className="ms" style={{ color: "var(--blue-ink)", fontSize: "26px" }}>{icon}</span>
                <h2 style={{ fontSize: "17px", margin: "8px 0 6px" }}>{title}</h2>
                <p style={{ margin: 0, color: "var(--ink-2)", lineHeight: 1.55, fontSize: "14.5px" }}>{text}</p>
              </article>
            ))}
          </div>

          {provider && (
            <div style={{ border: "1px solid var(--line)", borderRadius: "10px", padding: "18px 20px", background: "var(--sand)" }}>
              <h2 style={{ fontSize: "16px", margin: "0 0 8px" }}>Datos de la empresa</h2>
              <p style={{ margin: 0, lineHeight: 1.7, color: "var(--ink-2)" }}>
                IntelectaERP es un producto de <b>{provider.name}</b><br />RUC {provider.ruc} · {provider.address}
              </p>
            </div>
          )}

          <div style={{ display: "flex", flexWrap: "wrap", gap: "10px", marginTop: "28px" }}>
            <Link className="btn btn-orange" href="/#solicitar-demo"><span className="ms">calendar_month</span>Solicitar demo</Link>
            <Link className="btn btn-secondary" href="/contacto">Contacto comercial</Link>
          </div>
        </div>
      </section>
    </BlogChrome>
  );
}
