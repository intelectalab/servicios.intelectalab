"use client";

import { useEffect, type CSSProperties, type ReactNode } from "react";
import Image from "next/image";
import { motion, type Variants } from "framer-motion";
import { ArrowLeft, FileText, Megaphone, Wrench, Receipt } from "lucide-react";
import { poppins } from "@/lib/fonts";
import { accentOnPanel, brandVars, fontStack, readableOnWhite, type Rgb } from "@/lib/branding";
import type { LoginBrand } from "@/lib/login-brand";
import { loginCardIcon } from "@/lib/login-cards";

/**
 * ─────────────────────────────────────────────────────────
 * Paleta del sistema — medida sobre el logo de Grupo de Soluciones Creativas (quien lo
 * desarrolla): azul de marca + negro cálido sobre blanco. El logo es el de IntelectaERP
 * (public/brand/intelectaerp-logo.png y …-logo-blanco.png); los colores se conservan.
 * BRAND_DARK / BRAND_DEEP son el mismo azul oscurecido, para hover
 * y para el fondo del panel de marca. Si el logo cambia, edita aquí.
 * ─────────────────────────────────────────────────────────
 */
export const BRAND = "#1B8FC9";
export const BRAND_DARK = "#1679AB";
export const BRAND_DEEP = "#0F5A82";
export const BRAND_SOFT = "var(--p-brand-soft)";
export const INK = "#1D1D1B";

/** Estilos de formulario compartidos por las pantallas de auth. */
export const authLabel = "mb-1.5 block text-[12.5px] font-medium text-[color:var(--app-muted)]";
export const authInput =
  "min-h-[42px] w-full rounded-[9px] border border-[color:var(--p-field-border)] bg-white px-3 py-2 pr-[42px] text-[14px] text-[color:var(--app-text)] transition-[border-color,box-shadow] placeholder:text-[#8A93A3] focus:border-[#1B8FC9] focus:shadow-[0_0_0_3px_var(--p-brand-soft)] focus:outline-none";
export const authInputIcon = "pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-[#8A93A3]";
export const authGhostButton =
  "flex h-9 w-full items-center justify-center rounded-[9px] text-[13.5px] font-medium text-[color:var(--app-muted)] transition-colors hover:bg-[var(--app-surface-muted)] hover:text-[color:var(--app-text)]";
export const authButton =
  "flex h-[46px] w-full items-center justify-center gap-2 rounded-[9px] bg-[#1B8FC9] text-[14px] font-semibold text-white transition-colors hover:bg-[#1679AB] disabled:cursor-not-allowed disabled:opacity-60";

export const container: Variants = {
  hidden: {},
  show: { transition: { staggerChildren: 0.07, delayChildren: 0.05 } },
};

export const item: Variants = {
  hidden: { opacity: 0, y: 12 },
  show: { opacity: 1, y: 0, transition: { duration: 0.4, ease: "easeOut" } },
};

/** Logo de IntelectaERP: el de color sobre fondo claro y el blanco sobre el panel oscuro (public/brand/). */
export function Logo({ variant = "dark" }: { variant?: "dark" | "light" }) {
  return (
    <div className="relative h-11 w-[200px]">
      <Image
        src={variant === "light" ? "/brand/intelectaerp-logo-blanco.png" : "/brand/intelectaerp-logo.png"} unoptimized
        alt="IntelectaERP"
        fill
        priority
        sizes="200px"
        className="object-contain object-left"
      />
    </div>
  );
}

const FEATURES = [
  { icon: FileText, title: "Cotiza y contrata", text: "Precios con snapshot y aprobación por roles" },
  { icon: Wrench, title: "Ejecuta con SLA", text: "OT, proyectos, checklists y evidencias" },
  { icon: Receipt, title: "Factura y cobra", text: "SUNAT, cuentas por cobrar y pagos en línea" },
];

/** Logo de la empresa (pantalla de ingreso propia) o, sin logo, sus iniciales y su nombre. */
function CompanyLogo({ brand }: { brand: LoginBrand }) {
  if (brand.logo) {
    // eslint-disable-next-line @next/next/no-img-element -- data URL del logo limpio de la empresa.
    return <img src={brand.logo} alt={brand.name} className="max-h-14 max-w-[220px] object-contain object-left" />;
  }
  const initials = brand.name.split(/\s+/).filter((w) => /^[\p{L}\d]/u.test(w)).slice(0, 2).map((w) => w[0]).join("").toUpperCase() || "E";
  return (
    <span className="flex items-center gap-2.5">
      <span className="grid h-11 w-11 place-items-center rounded-xl bg-[var(--p-accent,#1B8FC9)] text-[15px] font-bold text-[color:var(--p-on-accent,#fff)]">{initials}</span>
      <strong className="app-text text-[17px] font-semibold">{brand.name}</strong>
    </span>
  );
}

const css = (rgb: Rgb) => `rgb(${rgb.map(Math.round).join(" ")})`;
const rgba = (rgb: Rgb, alpha: number) => `rgb(${rgb.map(Math.round).join(" ")} / ${alpha})`;

// Ondas del fondo «Ondas»: líneas blancas suaves dibujadas en SVG (vienen en el sistema).
const WAVES = `url("data:image/svg+xml,${encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="600" height="300" viewBox="0 0 600 300"><g fill="none" stroke="white" stroke-opacity=".09" stroke-width="2"><path d="M0 60 Q150 10 300 60 T600 60"/><path d="M0 110 Q150 60 300 110 T600 110"/><path d="M0 160 Q150 110 300 160 T600 160"/><path d="M0 210 Q150 160 300 210 T600 210"/><path d="M0 260 Q150 210 300 260 T600 260"/></g></svg>')}")`;

/**
 * Fondo del panel de color (Configuración → Página de ingreso): un patrón incluido sobre el color,
 * el color liso, o una imagen con el color encima para que el texto blanco se lea.
 */
function panelBackground(brand: LoginBrand | null | undefined): string {
  if (!brand) {
    return [
      "radial-gradient(circle at 80% 15%, rgba(142,205,235,.55), transparent 40%)",
      "radial-gradient(circle at 10% 90%, rgba(27,143,201,.45), transparent 45%)",
      "repeating-linear-gradient(135deg, rgba(255,255,255,.04) 0 2px, transparent 2px 22px)",
      `linear-gradient(150deg, ${BRAND} 0%, ${BRAND_DARK} 40%, ${BRAND_DEEP} 100%)`,
    ].join(", ");
  }
  const base = readableOnWhite(brand.primary_color);
  const deep = base.map((v) => v * 0.6) as Rgb;
  const gradient = `linear-gradient(150deg, ${css(base)} 0%, ${css(base.map((v) => v * 0.8) as Rgb)} 45%, ${css(deep)} 100%)`;
  const glow = ["radial-gradient(circle at 80% 15%, rgba(255,255,255,.18), transparent 40%)", "radial-gradient(circle at 10% 90%, rgba(255,255,255,.10), transparent 45%)"];
  switch (brand.background) {
    case "plain":
      return css(base);
    case "grid":
      return [...glow, "linear-gradient(rgba(255,255,255,.08) 1px, transparent 1px) 0 0 / 28px 28px", "linear-gradient(90deg, rgba(255,255,255,.08) 1px, transparent 1px) 0 0 / 28px 28px", gradient].join(", ");
    case "dots":
      return [...glow, "radial-gradient(rgba(255,255,255,.18) 1.3px, transparent 1.8px) 0 0 / 18px 18px", gradient].join(", ");
    case "waves":
      return [...glow, `${WAVES} center / 600px 300px repeat`, gradient].join(", ");
    case "image":
      // Con el 90 % del color encima, el texto blanco llega a 4.5 : 1 aun sobre la zona más clara de la foto.
      return brand.background_image
        ? [`linear-gradient(160deg, ${rgba(base, 0.9)} 0%, ${rgba(deep, 0.94)} 100%)`, `url("${brand.background_image}") center / cover no-repeat`, css(base)].join(", ")
        : [...glow, gradient].join(", ");
    default:
      return [...glow, "repeating-linear-gradient(135deg, rgba(255,255,255,.04) 0 2px, transparent 2px 22px)", gradient].join(", ");
  }
}

/** Aviso temporal de la empresa sobre el formulario (mantenimiento, horarios…). */
function LoginNotice({ text }: { text: string }) {
  return (
    <div role="status" className="mb-5 flex items-start gap-2.5 rounded-[9px] border border-[color:var(--p-notice-line)] bg-[var(--p-notice-bg)] px-3 py-2.5 text-[13px] text-[color:var(--p-notice-text)]">
      <Megaphone size={16} aria-hidden="true" className="mt-px shrink-0" />
      <span className="whitespace-pre-line">{text}</span>
    </div>
  );
}

export default function AuthShell({
  title,
  subtitle,
  children,
  footer,
  back,
  brand,
  pending = false,
  preview = false,
}: {
  title: string;
  subtitle: ReactNode;
  children: ReactNode;
  footer?: ReactNode;
  /** Enlace discreto sobre el logo para salir de la pantalla (p. ej. a la página pública). */
  back?: { href: string; label: string };
  /** Marca de la empresa (pantalla de ingreso por su enlace /e/…). Sin ella, la de IntelectaERP. */
  brand?: LoginBrand | null;
  /** Mientras se consulta la marca: panel sin logo ni textos, para no mostrar otra marca un instante. */
  pending?: boolean;
  /** Vista previa de Configuración: no toca el tema ni el ícono de la pestaña de quien la mira. */
  preview?: boolean;
}) {
  // La empresa fija el modo con el que abre (si la persona no eligió uno) y el ícono de la pestaña.
  useEffect(() => {
    if (!brand || preview) return;
    try {
      const own = window.localStorage.getItem("theme");
      if (own !== "light" && own !== "dark" && (brand.default_theme === "light" || brand.default_theme === "dark")) {
        document.documentElement.dataset.theme = brand.default_theme;
      }
    } catch { /* sin almacenamiento: el modo del equipo */ }
    if (!brand.favicon) return;
    const links = Array.from(document.querySelectorAll<HTMLLinkElement>('link[rel~="icon"]'));
    const before = links.map((link) => link.getAttribute("href"));
    links.forEach((link) => link.setAttribute("href", brand.favicon as string));
    return () => links.forEach((link, i) => link.setAttribute("href", before[i] ?? ""));
  }, [brand, preview]);

  const right = brand?.panel_side === "right";
  const notice = brand?.notice?.trim();
  const style = brand
    ? ({ ...brandVars(brand.primary_color, brand.accent_color), ...(brand.font && brand.font !== "poppins" ? { "--app-font": fontStack(brand.font) } : {}) } as CSSProperties)
    : undefined;

  return (
    <div
      className={`${poppins.className} app-surface grid min-h-screen w-full grid-rows-[auto_1fr] lg:grid-rows-1 ${right ? "lg:grid-cols-[minmax(0,1fr)_minmax(0,1.1fr)]" : "lg:grid-cols-[minmax(0,1.1fr)_minmax(0,1fr)]"} ${brand ? "tenant-brand" : ""}`}
      style={style}
    >
      {/* Panel de marca: columna izquierda en escritorio; bajo lg queda como franja superior con solo logo y titular */}
      <aside
        className={`relative flex flex-col justify-between gap-4 overflow-hidden px-[22px] py-[26px] text-white lg:gap-8 lg:px-12 lg:py-10 ${right ? "lg:order-2" : ""}`}
        // Los brillos azules son de GsCreativas; con la marca de una empresa, su fondo elegido.
        style={{ background: panelBackground(brand) }}
      >
        {pending ? <span className="h-11" /> : brand ? (
          brand.logo_dark ? (
            // eslint-disable-next-line @next/next/no-img-element -- data URL del logo limpio (versión para fondo oscuro).
            <img src={brand.logo_dark} alt={brand.name} className="max-h-12 max-w-[220px] object-contain object-left" />
          ) : <span className="text-[13px] font-semibold uppercase tracking-[.08em] text-white/80">Acceso de la empresa</span>
        ) : <Logo variant="light" />}

        {pending ? <span /> : brand ? (
          <div>
            <h1 className="max-w-[18ch] text-[24px] font-bold leading-[1.12] tracking-[-0.02em] lg:text-[clamp(28px,3.2vw,40px)]">
              {brand.title?.trim() || brand.name}
              {brand.highlight?.trim() && (
                <>
                  {" "}
                  <span style={{ color: css(accentOnPanel(brand.primary_color, brand.accent_color ?? null)) }}>{brand.highlight.trim()}</span>
                </>
              )}
            </h1>
            {/* La bienvenida de la empresa se ve también en el teléfono (el texto general del SaaS, no). */}
            <p className="mt-2 line-clamp-3 max-w-[46ch] whitespace-pre-line text-[13px] leading-relaxed text-white/90 lg:mt-3.5 lg:line-clamp-none lg:text-[14.5px]">
              {brand.welcome || "Ingresa con tu usuario para continuar."}
            </p>
            {/* Tarjetas informativas de la empresa: como las del ingreso general, solo en pantallas anchas. */}
            {(brand.cards?.length ?? 0) > 0 && (
              <div className="mt-6 hidden max-w-[620px] gap-3 lg:grid" style={{ gridTemplateColumns: `repeat(${brand.cards!.length}, minmax(0, 1fr))` }}>
                {brand.cards!.map((card, i) => {
                  const Icon = loginCardIcon(card.icon);
                  return (
                    <div key={i} className="min-w-0 rounded-xl border border-white/20 bg-[rgba(255,255,255,.07)] p-3 text-[12px] leading-[1.35]">
                      <Icon size={20} className="mb-1.5" style={{ color: css(accentOnPanel(brand.primary_color, brand.accent_color ?? null)) }} aria-hidden="true" />
                      <strong className="block break-words text-[12.5px]">{card.title}</strong>
                      {card.text && <span className="block break-words text-white/85">{card.text}</span>}
                    </div>
                  );
                })}
              </div>
            )}
          </div>
        ) : (
        <div>
          <h1 className="max-w-[16ch] text-[24px] font-bold lg:text-[clamp(28px,3.2vw,40px)] leading-[1.12] tracking-[-0.02em]">
            Servicios bajo control, <span className="text-[#BFE6F8]">clientes satisfechos.</span>
          </h1>
          <p className="mt-3.5 hidden max-w-[46ch] text-[14.5px] leading-relaxed text-white/90 lg:block">
            Plataforma SaaS para empresas de servicios: CRM, cotizaciones, contratos,
            órdenes de trabajo, facturación electrónica, cobranza, soporte y portal de
            clientes en un solo lugar.
          </p>

          <div className="mt-6 hidden max-w-[620px] grid-cols-3 gap-3 lg:grid">
            {FEATURES.map(({ icon: Icon, title, text }) => (
              <div
                key={title}
                className="rounded-xl border border-white/20 bg-[rgba(255,255,255,.07)] p-3 text-[12px] leading-[1.35]"
              >
                <Icon size={20} className="mb-1.5 text-[#BFE6F8]" />
                <strong className="block text-[12.5px]">{title}</strong>
                <span className="text-white/85">{text}</span>
              </div>
            ))}
          </div>
        </div>
        )}

        <p className="hidden text-[12px] text-white/70 lg:block">
          {pending ? " " : `© ${new Date().getFullYear()} · ${brand ? brand.name : "IntelectaERP"}`}
        </p>
      </aside>

      {/* Panel derecho — contenido de la pantalla */}
      <main className="flex flex-col items-center justify-center gap-[18px] px-6 pb-6 pt-10">
        <motion.div
          className="my-auto w-full max-w-[400px]"
          variants={container}
          initial="hidden"
          animate="show"
        >
          {back && (
            <motion.a
              variants={item}
              href={back.href}
              className="app-muted mb-5 inline-flex items-center gap-1.5 text-[12.5px] font-medium transition-colors hover:text-[color:var(--p-brand-text)]"
            >
              <ArrowLeft size={15} aria-hidden="true" />
              {back.label}
            </motion.a>
          )}
          <motion.div variants={item} className="mb-7">
            {pending ? (
              <span className="block h-11" />
            ) : brand ? (
              <CompanyLogo brand={brand} />
            ) : (
              <>
                <span className="logo-light block"><Logo variant="dark" /></span>
                <span className="logo-dark"><Logo variant="light" /></span>
              </>
            )}
          </motion.div>

          {notice && <LoginNotice text={notice} />}
          <motion.div variants={item}>
            <h2 className="app-text text-[24px] font-bold tracking-[-0.01em]">{title}</h2>
            <p className="app-muted mt-1 text-[13px]">{subtitle}</p>
          </motion.div>

          <div className="mt-[18px]">
            {children}
          </div>

          {footer && (
            <motion.p variants={item} className="app-muted mt-3.5 text-[12.5px]">
              {footer}
            </motion.p>
          )}
        </motion.div>

        <p className="text-[12px] text-[#8A93A3]">Desarrollado por GSCREATIVAS</p>
      </main>
    </div>
  );
}
