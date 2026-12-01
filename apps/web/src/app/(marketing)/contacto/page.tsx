import type { Metadata } from "next";
import Link from "next/link";
import { BlogChrome } from "@/components/blog/BlogChrome";
import { fetchProvider, fetchPublicContact } from "@/lib/blog-server";

export const metadata: Metadata = {
  title: "Contacto comercial · IntelectaERP",
  description: "Hable con un asesor de IntelectaERP por WhatsApp o correo, o solicite una demo de 30 minutos.",
  alternates: { canonical: "/contacto" },
};

const card: React.CSSProperties = { border: "1px solid var(--line)", borderRadius: "10px", padding: "18px", background: "var(--surface)", display: "grid", gap: "6px", alignContent: "start" };

/** Contacto comercial: los canales que el superadmin define en Consola → Configuración. */
export default async function ContactPage() {
  const [contact, provider] = await Promise.all([fetchPublicContact(), fetchProvider()]);
  const phone = (contact?.whatsapp ?? "").replace(/\D/g, "");
  const wa = phone ? `https://wa.me/${phone}?text=${encodeURIComponent("Hola, quiero información sobre IntelectaERP.")}` : null;

  return (
    <BlogChrome section="Contacto">
      <section className="sec">
        <div className="wrap" style={{ maxWidth: "920px" }}>
          <div className="sec-head" style={{ marginBottom: "22px" }}>
            <span className="eyebrow">Contacto comercial</span>
            <h1 style={{ fontSize: "clamp(1.8rem,3vw,2.4rem)" }}>Hable con un asesor</h1>
          </div>
          <p style={{ fontSize: "17px", lineHeight: 1.65, color: "var(--ink-2)", marginTop: 0 }}>
            Resolvemos sus dudas sobre planes, migración de datos e implementación. Si prefiere verlo funcionando, agende una demo de 30 minutos con un caso de su propia empresa.
          </p>

          <div style={{ display: "grid", gap: "14px", gridTemplateColumns: "repeat(auto-fit,minmax(230px,1fr))", margin: "28px 0" }}>
            <div style={card}>
              <span className="ms" style={{ color: "var(--blue-ink)", fontSize: "26px" }}>calendar_month</span>
              <h2 style={{ fontSize: "17px", margin: 0 }}>Demo de 30 minutos</h2>
              <p style={{ margin: 0, color: "var(--ink-2)", fontSize: "14.5px" }}>Un consultor le muestra el recorrido completo y responde sus preguntas.</p>
              <Link className="btn btn-orange btn-sm" style={{ justifySelf: "start", marginTop: "6px" }} href="/#solicitar-demo">Solicitar demo</Link>
            </div>
            {wa && (
              <div style={card}>
                <span className="ms" style={{ color: "var(--blue-ink)", fontSize: "26px" }}>chat</span>
                <h2 style={{ fontSize: "17px", margin: 0 }}>WhatsApp</h2>
                <p style={{ margin: 0, color: "var(--ink-2)", fontSize: "14.5px" }}>+{phone}</p>
                <a className="btn btn-secondary btn-sm" style={{ justifySelf: "start", marginTop: "6px" }} href={wa} target="_blank" rel="noopener noreferrer">Escribir por WhatsApp</a>
              </div>
            )}
            {contact?.email && (
              <div style={card}>
                <span className="ms" style={{ color: "var(--blue-ink)", fontSize: "26px" }}>mail</span>
                <h2 style={{ fontSize: "17px", margin: 0 }}>Correo</h2>
                <p style={{ margin: 0, color: "var(--ink-2)", fontSize: "14.5px", overflowWrap: "anywhere" }}>{contact.email}</p>
                <a className="btn btn-secondary btn-sm" style={{ justifySelf: "start", marginTop: "6px" }} href={`mailto:${contact.email}`}>Escribir un correo</a>
              </div>
            )}
          </div>

          {contact?.schedule && <p style={{ color: "var(--ink-2)" }}><span className="ms" style={{ verticalAlign: "-5px", marginRight: "6px" }}>schedule</span>Atención: {contact.schedule} (hora de Lima).</p>}
          {!contact && <p style={{ color: "var(--ink-3)" }}>No se pudieron cargar los canales de contacto. Puede solicitar una demo y le escribiremos.</p>}

          {provider && (
            <p style={{ color: "var(--ink-3)", fontSize: "13.5px", marginTop: "24px" }}>
              {provider.name} · RUC {provider.ruc} · {provider.address}
            </p>
          )}
        </div>
      </section>
    </BlogChrome>
  );
}
