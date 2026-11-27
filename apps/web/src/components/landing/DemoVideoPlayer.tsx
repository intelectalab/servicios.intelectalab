"use client";

import React from "react";

interface Chapter {
  id: number;
  timeStr: string;
  title: string;
  subtitle: string;
}

const CHAPTERS: Chapter[] = [
  {
    id: 1,
    timeStr: "00:00",
    title: "Orden y asignación del técnico",
    subtitle: "Contrato marco, tarifario y SLA aplicados desde el inicio."
  },
  {
    id: 2,
    timeStr: "00:58",
    title: "Parte de trabajo con firma",
    subtitle: "App móvil offline, consumo de repuestos y firma táctil."
  },
  {
    id: 3,
    timeStr: "01:52",
    title: "Factura con detracción SUNAT",
    subtitle: "XML UBL 2.1, cálculo SPOT del 12% y validación con CDR."
  },
  {
    id: 4,
    timeStr: "02:47",
    title: "Cobranza y conciliación",
    subtitle: "Abono bancario, margen bruto real y envío a contabilidad."
  }
];

export function DemoVideoPlayer({ isModal = false }: { isModal?: boolean }) {
  const openDemoModal = () => {
    const modal = document.getElementById("m-demo");
    if (modal) {
      modal.hidden = false;
      document.body.classList.add("modal-open");
    }
  };

  return (
    <div className={`demo-player-container ${isModal ? "is-modal" : ""}`}>
      <div className="demo-player-main">
        {/* Screen Showcase Window */}
        <div className="demo-screen-window">
          {/* Top Window Bar */}
          <div className="demo-window-bar">
            <div className="demo-dots">
              <span className="dot dot-red" />
              <span className="dot dot-yellow" />
              <span className="dot dot-green" />
            </div>
            <div className="demo-url">
              <span className="ms" style={{ fontSize: "14px", color: "#f59e0b" }}>schedule</span>
              <span>app.intelectaerp.com/video-demostracion</span>
            </div>
            <div className="demo-live-badge" style={{ background: "rgba(245, 158, 11, 0.1)", borderColor: "rgba(245, 158, 11, 0.3)", color: "#d97706" }}>
              <span className="live-pulsing-dot" style={{ background: "#f59e0b" }} />
              <span>PRÓXIMAMENTE</span>
            </div>
          </div>

          {/* Coming Soon Canvas */}
          <div
            style={{
              position: "relative",
              background: "linear-gradient(135deg, #0b1220 0%, #111d35 100%)",
              minHeight: isModal ? "340px" : "380px",
              padding: "40px 24px",
              display: "flex",
              flexDirection: "column",
              alignItems: "center",
              justifyContent: "center",
              textAlign: "center",
              color: "#ffffff"
            }}
          >
            {/* Ambient Glow */}
            <div
              style={{
                position: "absolute",
                top: "50%",
                left: "50%",
                transform: "translate(-50%, -50%)",
                width: "280px",
                height: "280px",
                background: "radial-gradient(circle, rgba(37, 99, 235, 0.25) 0%, rgba(242, 115, 33, 0.1) 60%, transparent 100%)",
                borderRadius: "50%",
                pointerEvents: "none"
              }}
            />

            {/* Play/Coming Soon Icon */}
            <div
              style={{
                width: "68px",
                height: "68px",
                borderRadius: "50%",
                background: "rgba(255, 255, 255, 0.08)",
                border: "1px solid rgba(255, 255, 255, 0.2)",
                display: "flex",
                alignItems: "center",
                justifyContent: "center",
                marginBottom: "18px",
                boxShadow: "0 10px 25px rgba(0, 0, 0, 0.3)"
              }}
            >
              <span className="ms" style={{ fontSize: "36px", color: "#f27321" }}>
                play_circle
              </span>
            </div>

            <span
              style={{
                display: "inline-block",
                background: "rgba(242, 115, 33, 0.15)",
                border: "1px solid rgba(242, 115, 33, 0.4)",
                color: "#f27321",
                fontSize: "11px",
                fontWeight: 800,
                letterSpacing: "1px",
                padding: "4px 12px",
                borderRadius: "999px",
                marginBottom: "12px",
                textTransform: "uppercase"
              }}
            >
              Video en producción &middot; Próximamente
            </span>

            <h3
              style={{
                fontSize: "22px",
                fontWeight: 800,
                color: "#ffffff",
                margin: "0 0 10px",
                maxWidth: "520px"
              }}
            >
              Recorrido guiado de 4 minutos por el ERP
            </h3>

            <p
              style={{
                fontSize: "14px",
                color: "#94a3b8",
                maxWidth: "480px",
                margin: "0 0 24px",
                lineHeight: "1.5"
              }}
            >
              Estamos preparando la grabación oficial en alta resolución con casos de uso reales de empresas de servicios en Perú.
            </p>

            <button
              type="button"
              className="btn btn-orange"
              onClick={openDemoModal}
              style={{
                padding: "10px 24px",
                fontSize: "13px",
                fontWeight: 700,
                display: "inline-flex",
                alignItems: "center",
                gap: "8px",
                boxShadow: "0 8px 20px rgba(242, 115, 33, 0.35)",
                cursor: "pointer"
              }}
            >
              <span className="ms" style={{ fontSize: "18px" }}>
                calendar_month
              </span>
              <span>Solicitar una demo guiada en vivo</span>
            </button>
          </div>
        </div>
      </div>

      {/* Chapters Sidebar */}
      <div className="demo-chapters-sidebar">
        <div className="chapters-h">
          <b>Capítulos del video</b>
          <span className="chip orange">Próximamente</span>
        </div>

        {CHAPTERS.map((ch) => (
          <div
            key={ch.id}
            className="chap-item"
            style={{ cursor: "default" }}
          >
            <div className="chap-time-badge">
              <time>{ch.timeStr}</time>
            </div>
            <div className="chap-texts">
              <b>{ch.title}</b>
              <small>{ch.subtitle}</small>
            </div>
          </div>
        ))}
      </div>
    </div>
  );
}
