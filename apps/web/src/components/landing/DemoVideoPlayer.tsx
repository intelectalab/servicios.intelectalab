"use client";

import { useRef, useState } from "react";

interface Chapter {
  id: number;
  /** Segundo del video en que empieza. */
  start: number;
  title: string;
  subtitle: string;
}

/** Recorrido real grabado en el sistema (public/demo-intelectaerp.mp4). */
const VIDEO_SRC = "/demo-intelectaerp.mp4";
const POSTER_SRC = "/demo-poster.jpg";

const CHAPTERS: Chapter[] = [
  { id: 1, start: 4.52, title: "Orden y asignación del técnico", subtitle: "Del contrato a la orden de trabajo, asignada en minutos." },
  { id: 2, start: 67.4, title: "Parte de trabajo en campo", subtitle: "El técnico ejecuta la visita desde su teléfono." },
  { id: 3, start: 117.64, title: "Factura con detracción SUNAT", subtitle: "La orden completada se factura con su detracción calculada." },
  { id: 4, start: 142.56, title: "Cobranza y conciliación", subtitle: "Cobro, conciliación bancaria y asiento contable, sin digitar dos veces." },
];

const clock = (seconds: number) => `${String(Math.floor(seconds / 60)).padStart(2, "0")}:${String(Math.floor(seconds % 60)).padStart(2, "0")}`;

export function DemoVideoPlayer({ isModal = false }: { isModal?: boolean }) {
  const video = useRef<HTMLVideoElement | null>(null);
  const [current, setCurrent] = useState(1);

  const openDemoModal = () => {
    const modal = document.getElementById("m-demo");
    if (modal) {
      modal.hidden = false;
      document.body.classList.add("modal-open");
    }
  };

  // Ir al capítulo y reproducir desde ahí.
  const jump = (chapter: Chapter) => {
    const el = video.current;
    if (!el) return;
    el.currentTime = chapter.start;
    setCurrent(chapter.id);
    void el.play().catch(() => undefined);
  };

  // El capítulo que se está viendo, para resaltarlo en la lista.
  const onTime = () => {
    const t = video.current?.currentTime ?? 0;
    const active = [...CHAPTERS].reverse().find((ch) => t >= Math.floor(ch.start))?.id ?? 1;
    if (active !== current) setCurrent(active);
  };

  return (
    <div className={`demo-player-container ${isModal ? "is-modal" : ""}`}>
      <div className="demo-player-main">
        <div className="demo-screen-window">
          <div className="demo-window-bar">
            <div className="demo-dots">
              <span className="dot dot-red" />
              <span className="dot dot-yellow" />
              <span className="dot dot-green" />
            </div>
            <div className="demo-url">
              <span className="ms" style={{ fontSize: "14px" }}>lock</span>
              <span>Recorrido real del sistema · empresa de ejemplo</span>
            </div>
          </div>
          <video
            ref={video}
            className="demo-video"
            src={VIDEO_SRC}
            poster={POSTER_SRC}
            controls
            playsInline
            preload="metadata"
            onTimeUpdate={onTime}
            aria-label="Video demostración de IntelectaERP: de la orden de servicio al cobro conciliado"
            style={{ display: "block", width: "100%", aspectRatio: "16 / 9", background: "#0b1220" }}
          >
            Su navegador no puede reproducir este video.
          </video>
        </div>
      </div>

      <div className="demo-chapters-sidebar">
        <div className="chapters-h">
          <b>Capítulos del video</b>
        </div>

        {CHAPTERS.map((ch) => (
          <button
            key={ch.id}
            type="button"
            className={`chap-item${current === ch.id ? " active-chap" : ""}`}
            aria-current={current === ch.id ? "true" : undefined}
            onClick={() => jump(ch)}
            style={{ width: "100%", textAlign: "left", border: 0, background: "transparent", font: "inherit", color: "inherit", cursor: "pointer" }}
          >
            <span className="chap-time-badge">
              <time>{clock(ch.start)}</time>
            </span>
            <span className="chap-texts">
              <b>{ch.title}</b>
              <small>{ch.subtitle}</small>
            </span>
          </button>
        ))}

        <button type="button" className="btn btn-orange btn-sm" onClick={openDemoModal} style={{ marginTop: "12px", width: "100%", justifyContent: "center" }}>
          <span className="ms" style={{ fontSize: "18px" }}>calendar_month</span>
          <span>Solicitar una demo guiada en vivo</span>
        </button>
      </div>
    </div>
  );
}
