"use client";

import { useRef, useState } from "react";

interface Clip { key: string; title: string; note: string; time: string; src: string; poster: string }

/** Videos grabados en el sistema real con una empresa de ejemplo. No tienen sonido: llevan subtítulos. */
const CLIPS: Clip[] = [
  { key: "recorrido", title: "De la orden al cobro conciliado", note: "Recorrido completo", time: "3:56", src: "/demo-intelectaerp.mp4", poster: "/demo-poster.jpg" },
  { key: "tesoreria", title: "Tesorería y flujo de caja", note: "Proyección a 90 días", time: "1:24", src: "/videos/tesoreria.mp4", poster: "/videos/tesoreria.jpg" },
  { key: "inventario", title: "Inventario y almacén móvil", note: "Consumo por orden", time: "1:43", src: "/videos/inventario.mp4", poster: "/videos/inventario.jpg" },
  { key: "pagos-masivos", title: "Pagos masivos a proveedores", note: "Del lote al banco", time: "2:21", src: "/videos/pagos-masivos.mp4", poster: "/videos/pagos-masivos.jpg" },
];

/** Capítulos del recorrido completo: segundo en que empieza cada uno. */
const CHAPTERS = [
  { start: 4.52, label: "0:04", title: "Orden y asignación" },
  { start: 65.56, label: "1:05", title: "Trabajo en campo" },
  { start: 114.28, label: "1:54", title: "Factura y detracción" },
  { start: 139.24, label: "2:19", title: "Cobro y conciliación" },
];

export function LandingVideos() {
  const video = useRef<HTMLVideoElement | null>(null);
  const [current, setCurrent] = useState(0);
  const [chapter, setChapter] = useState(-1);
  // Los controles del navegador aparecen al empezar; antes, un solo botón grande.
  const [started, setStarted] = useState(false);
  const clip = CLIPS[current];

  const play = (el: HTMLVideoElement) => { void el.play().catch(() => undefined); };

  const choose = (i: number) => {
    const el = video.current;
    if (!el) return;
    setStarted(true);
    if (i !== current) {
      setCurrent(i);
      setChapter(-1);
      // Se cambia aquí mismo, dentro del clic, para que el navegador permita reproducir.
      el.src = CLIPS[i].src;
      el.poster = CLIPS[i].poster;
      el.load();
    }
    play(el);
  };

  const jump = (i: number) => {
    const el = video.current;
    if (!el) return;
    setStarted(true);
    setChapter(i);
    const go = () => { el.currentTime = CHAPTERS[i].start; play(el); };
    if (el.readyState > 0) go();
    else {
      el.addEventListener("loadedmetadata", go, { once: true });
      el.load();
    }
  };

  const onTime = () => {
    if (current !== 0) return;
    const t = video.current?.currentTime ?? 0;
    const active = CHAPTERS.reduce((found, ch, i) => (t >= Math.floor(ch.start) ? i : found), -1);
    if (active !== chapter) setChapter(active);
  };

  return (
    <div className="lp-videos">
      <div className="lp-videos-main">
        <div className="lp-player">
          <video
            ref={video}
            // Fijos a propósito: al elegir otro video se cambian en choose(). Si dependieran del estado,
            // React volvería a poner la dirección y el navegador cortaría la reproducción.
            src={CLIPS[0].src}
            poster={CLIPS[0].poster}
            controls={started}
            playsInline
            preload="none"
            onPlay={() => setStarted(true)}
            onTimeUpdate={onTime}
            aria-label={clip.title}
          >
            Su navegador no puede reproducir este video.
          </video>
          {!started && (
            <button type="button" className="lp-play" onClick={() => choose(current)} aria-label="Reproducir el video">
              <svg aria-hidden="true" width="26" height="30" viewBox="0 0 12 14" fill="currentColor"><path d="M0 0l12 7-12 7z" /></svg>
            </button>
          )}
        </div>
        {current === 0 && (
          <div className="lp-chapters" role="group" aria-label="Capítulos del video">
            {CHAPTERS.map((ch, i) => (
              <button key={ch.label} type="button" onClick={() => jump(i)} aria-current={chapter === i ? "true" : undefined}>
                <time>{ch.label}</time>
                <span>{ch.title}</span>
              </button>
            ))}
          </div>
        )}
      </div>
      <div className="lp-clips">
        {CLIPS.map((c, i) => (
          <button key={c.key} type="button" onClick={() => choose(i)} aria-pressed={i === current}>
            <span className="lp-clip-img" style={{ backgroundImage: `url(${c.poster})` }} />
            <span className="lp-clip-txt"><b>{c.title}</b><small><span>{c.note}</span> <span>{c.time}</span></small></span>
          </button>
        ))}
      </div>
    </div>
  );
}
