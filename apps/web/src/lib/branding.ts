import { apiFetch } from "@/lib/api";

/** Marca de la empresa (Configuración → Marca de la empresa), tal como la entrega la API. */
export type Branding = {
  name: string;
  trade_name: string | null;
  tax_identifier: string | null;
  /** Logo limpio como data URL PNG, o null si la empresa no subió uno. */
  logo: string | null;
  has_logo: boolean;
  logo_width: number | null;
  logo_height: number | null;
  primary_color: string;
  secondary_color: string | null;
  /** Colores propios de los documentos (Marca); null = usan los de la apariencia. */
  doc_primary_color?: string | null;
  doc_secondary_color?: string | null;
  /** Los que usan de verdad los PDF y los Excel (los propios o, si no hay, los de la apariencia). */
  document_primary_color?: string;
  document_secondary_color?: string | null;
  /** Colores principales detectados en el logo. */
  palette: string[];
  address: string | null;
  phone: string | null;
  email: string | null;
  website: string | null;
  customized: boolean;
  /** Enlace de ingreso con la marca: /e/{login_slug}. */
  login_slug: string | null;
  /** Su subdominio; null si este servidor no los da. `ready`: ya abre con su certificado. */
  subdomain?: { root: string; url: string; ready: boolean } | null;
  /** Texto de bienvenida de esa pantalla. */
  login_welcome: string | null;
  /** Apariencia (Configuración → Apariencia). */
  font: FontKey;
  default_theme: ThemeChoice;
  /** Logo para fondo oscuro (barra lateral, cabecera del portal, panel del ingreso), o null. */
  logo_dark: string | null;
  logo_dark_width: number | null;
  logo_dark_height: number | null;
  /** Ícono de la pestaña (PNG 64 × 64), o null. */
  favicon: string | null;
  /** Panel de la página de ingreso. */
  login_title: string | null;
  login_highlight: string | null;
  login_background: LoginBackground;
  login_has_image: boolean;
  /** Solo si se pidió con ?with_login_image=1 (pesa). */
  login_bg_image: string | null;
  login_panel_side: "left" | "right";
  login_notice: string | null;
  login_notice_until: string | null;
  /** Tarjetas informativas del panel de ingreso (hasta 3; las marcas en caché antiguas pueden no traerlas). */
  login_cards?: import("@/lib/login-cards").LoginCard[];
  updated_at: string | null;
};

export type FontKey = "poppins" | "inter" | "source_sans" | "nunito_sans" | "system";
export type ThemeChoice = "system" | "light" | "dark";
export type LoginBackground = "lines" | "grid" | "dots" | "waves" | "plain" | "image";

/*
 * La clave «poppins» es la de fábrica que ya está guardada en todas las empresas: se conserva para no
 * tocar sus datos, pero desde el rediseño (2026-12-23) muestra Libre Franklin, la letra del sistema.
 */
/** Tipografías incluidas en el sistema (lib/fonts.ts): su nombre y lo que va en --app-font. */
export const FONTS: { key: FontKey; label: string; stack: string }[] = [
  { key: "poppins", label: "Libre Franklin (la del sistema)", stack: "var(--font-franklin)" },
  { key: "inter", label: "Inter", stack: "var(--font-inter)" },
  { key: "source_sans", label: "Source Sans 3", stack: "var(--font-source-sans)" },
  { key: "nunito_sans", label: "Nunito Sans", stack: "var(--font-nunito-sans)" },
  { key: "system", label: "Fuente del equipo", stack: "system-ui, -apple-system, \"Segoe UI\", Roboto" },
];

export const fontStack = (key: string | null | undefined) => (FONTS.find((font) => font.key === key) ?? FONTS[0]).stack;

/**
 * Temas listos: color principal y de acento, elegidos para leerse en claro y en oscuro (el sistema
 * igual ajusta lo que haga falta). El primero es el diseño de fábrica.
 */
export const PRESETS: { key: string; label: string; primary: string; accent: string | null; swatch?: [string, string] }[] = [
  // La muestra enseña lo que se ve en pantalla: el menú y los botones del diseño de fábrica.
  { key: "fabrica", label: "IntelectaERP", primary: "#1B8FC9", accent: null, swatch: ["#0B2F45", "#13688F"] },
  { key: "institucional", label: "Institucional", primary: "#1D4F91", accent: "#D97706" },
  { key: "esmeralda", label: "Esmeralda", primary: "#0F8A5F", accent: "#F2C14E" },
  { key: "bosque", label: "Bosque", primary: "#2F6B3B", accent: "#C9A227" },
  { key: "vino", label: "Vino", primary: "#8E1F3A", accent: "#E0A458" },
  { key: "terracota", label: "Terracota", primary: "#C2410C", accent: "#0E7490" },
  { key: "violeta", label: "Violeta", primary: "#6D28D9", accent: "#F59E0B" },
  { key: "grafito", label: "Grafito", primary: "#374151", accent: "#10B981" },
];

export type Rgb = [number, number, number];


export const DEFAULT_PRIMARY = "#1B8FC9";
const INK = "#1D1D1B";

let cache: Promise<Branding | null> | null = null;

/**
 * La marca de la empresa de la sesión, leída una vez por pestaña. En el portal de clientes sale
 * de su propia ruta (las rutas internas no le responden). Si no se puede leer, los documentos
 * salen con los colores de siempre.
 */
export function loadBranding(): Promise<Branding | null> {
  const path = typeof window === "undefined" ? "" : window.location.pathname;
  // La consola de plataforma no es de ninguna empresa: no hay marca que pedir.
  if (/^\/superadmin(\/|$)/.test(path)) return Promise.resolve(null);
  const portal = /^\/portal(\/|$)/.test(path);
  cache ??= apiFetch<Branding>(portal ? "/v1/portal/branding" : "/v1/branding").catch(() => {
    cache = null;
    return null;
  });
  return cache;
}

const BRANDING_EVENT = "erp-branding-change";

/**
 * Tras guardar la marca: lo siguiente que se genere ya la usa, y la barra lateral se actualiza al instante.
 * Con una prueba de apariencia en curso, guardar otra cosa (una imagen, el logo, el ingreso) no la corta:
 * lo guardado pasa a ser la base de la prueba y la pantalla sigue con los colores que se están probando.
 */
export function setBranding(branding: Branding) {
  cache = Promise.resolve(branding);
  if (typeof window === "undefined") return;
  if (trial) {
    trial = { saved: branding, draft: trial.draft };
    window.dispatchEvent(new CustomEvent<Branding>(BRANDING_EVENT, { detail: { ...branding, ...trial.draft, customized: true } }));
    return;
  }
  window.dispatchEvent(new CustomEvent<Branding>(BRANDING_EVENT, { detail: branding }));
}

/*
 * «Probar en el sistema»: la apariencia del formulario se aplica en esta pestaña sin guardarse.
 * No cambia la marca que usan los documentos (la caché sigue con lo guardado); la barra de prueba
 * del armazón permite guardarla o descartarla desde cualquier pantalla.
 */
/** Colores de los documentos (PDF y Excel): los propios de Marca o, si no se eligieron, los de la apariencia. */
export function documentColors(b: Branding | null | undefined): { primary: string; secondary: string | null } {
  if (!b) return { primary: "#1B8FC9", secondary: null };
  if (b.document_primary_color) return { primary: b.document_primary_color, secondary: b.document_secondary_color ?? null };
  if (b.doc_primary_color) return { primary: b.doc_primary_color, secondary: b.doc_secondary_color ?? null };
  return { primary: b.primary_color, secondary: b.secondary_color };
}

/** Principal y acento sugeridos por la paleta del logo (el primer color con tono y el siguiente). */
export function logoColors(palette: string[]): { primary: string; accent: string } | null {
  const sat = (hex: string) => { const rgb = hexToRgb(hex); return (Math.max(...rgb) - Math.min(...rgb)) / 255; };
  const primary = palette.find((hex) => sat(hex) > 0.18) ?? palette[0];
  if (!primary) return null;
  return { primary, accent: palette.find((hex) => hex !== primary && sat(hex) > 0.18) ?? "" };
}

export type AppearanceDraft = { primary_color: string; secondary_color: string | null; font: FontKey; default_theme: ThemeChoice };
let trial: { saved: Branding; draft: AppearanceDraft } | null = null;
const TRIAL_EVENT = "erp-branding-trial";

export function brandingTrial() {
  return trial;
}

export function startBrandingTrial(saved: Branding, draft: AppearanceDraft) {
  trial = { saved, draft };
  window.dispatchEvent(new CustomEvent<Branding>(BRANDING_EVENT, { detail: { ...saved, ...draft, customized: true } }));
  window.dispatchEvent(new Event(TRIAL_EVENT));
}

/** Termina la prueba: vuelve a lo guardado (o a lo recién guardado, si se pasa). */
export function endBrandingTrial(next?: Branding) {
  if (!trial) return;
  const saved = next ?? trial.saved;
  trial = null;
  if (next) cache = Promise.resolve(next);
  window.dispatchEvent(new CustomEvent<Branding>(BRANDING_EVENT, { detail: saved }));
  window.dispatchEvent(new Event(TRIAL_EVENT));
}

export function subscribeToTrial(onChange: () => void) {
  window.addEventListener(TRIAL_EVENT, onChange);
  return () => window.removeEventListener(TRIAL_EVENT, onChange);
}

/*
 * Una pantalla con su propia barra de guardar (Apariencia) se anuncia aquí mientras está abierta:
 * así la barra de prueba del armazón no se repite encima con los mismos botones.
 */
let trialBarHosts = 0;

export function hostTrialBar() {
  trialBarHosts += 1;
  window.dispatchEvent(new Event(TRIAL_EVENT));
  return () => {
    trialBarHosts -= 1;
    window.dispatchEvent(new Event(TRIAL_EVENT));
  };
}

export function trialBarHosted() {
  return trialBarHosts > 0;
}

/**
 * Lo que la empresa fija para todos en este navegador: el modo con el que abre (si la persona no
 * eligió uno), la tipografía y el ícono de la pestaña. Devuelve cómo deshacerlo.
 */
export function applyCompanyLook(brand: Branding): () => void {
  const root = document.documentElement;
  const body = document.body;
  try {
    if (brand.default_theme === "light" || brand.default_theme === "dark") window.localStorage.setItem("erp.company-theme", brand.default_theme);
    else window.localStorage.removeItem("erp.company-theme");
    const own = window.localStorage.getItem("theme");
    if (own !== "light" && own !== "dark") {
      root.dataset.theme = brand.default_theme === "system"
        ? (window.matchMedia("(prefers-color-scheme: dark)").matches ? "dark" : "light")
        : brand.default_theme;
    }
  } catch { /* sin almacenamiento: queda el modo del equipo */ }

  if (brand.font && brand.font !== "poppins") body.style.setProperty("--app-font", fontStack(brand.font));
  else body.style.removeProperty("--app-font");

  let icon: HTMLLinkElement | null = null;
  const previous = Array.from(document.querySelectorAll<HTMLLinkElement>('link[rel~="icon"]'));
  if (brand.favicon) {
    previous.forEach((link) => link.setAttribute("data-erp-hidden", link.getAttribute("href") ?? ""));
    previous.forEach((link) => link.setAttribute("href", brand.favicon as string));
    icon = previous[0] ?? null;
    if (!icon) {
      icon = document.createElement("link");
      icon.rel = "icon";
      icon.href = brand.favicon;
      icon.setAttribute("data-erp-added", "1");
      document.head.appendChild(icon);
    }
  }
  return () => {
    body.style.removeProperty("--app-font");
    document.querySelectorAll<HTMLLinkElement>("link[data-erp-hidden]").forEach((link) => {
      link.setAttribute("href", link.getAttribute("data-erp-hidden") ?? "");
      link.removeAttribute("data-erp-hidden");
    });
    document.querySelectorAll("link[data-erp-added]").forEach((link) => link.remove());
  };
}

export function subscribeToBranding(onChange: (branding: Branding) => void) {
  const handler = (event: Event) => onChange((event as CustomEvent<Branding>).detail);
  window.addEventListener(BRANDING_EVENT, handler);
  return () => window.removeEventListener(BRANDING_EVENT, handler);
}

export function hexToRgb(hex: string): Rgb {
  const clean = /^#[0-9a-f]{6}$/i.test(hex) ? hex.slice(1) : DEFAULT_PRIMARY.slice(1);
  return [parseInt(clean.slice(0, 2), 16), parseInt(clean.slice(2, 4), 16), parseInt(clean.slice(4, 6), 16)];
}

export function rgbToHex([r, g, b]: Rgb) {
  return `#${[r, g, b].map((v) => Math.round(Math.max(0, Math.min(255, v))).toString(16).padStart(2, "0")).join("").toUpperCase()}`;
}

/** Luminancia relativa (WCAG). */
function luminance([r, g, b]: Rgb) {
  const lin = (v: number) => {
    const c = v / 255;
    return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
  };
  return 0.2126 * lin(r) + 0.7152 * lin(g) + 0.0722 * lin(b);
}

export function contrast(a: Rgb, b: Rgb) {
  const [l1, l2] = [luminance(a), luminance(b)].sort((x, y) => y - x);
  return (l1 + 0.05) / (l2 + 0.05);
}

/** Texto que se lee sobre un fondo de ese color: blanco o la tinta del documento. */
export function textOn(hex: string): Rgb {
  const bg = hexToRgb(hex);
  return contrast(bg, [255, 255, 255]) >= contrast(bg, hexToRgb(INK)) ? [255, 255, 255] : hexToRgb(INK);
}

/** El color, oscurecido lo justo para leerse como texto o línea sobre blanco (contraste 4.5:1). */
export function readableOnWhite(hex: string): Rgb {
  let rgb = hexToRgb(hex);
  for (let i = 0; i < 20 && contrast(rgb, [255, 255, 255]) < 4.5; i++) rgb = rgb.map((v) => v * 0.88) as Rgb;
  return rgb;
}

/** Mezcla de dos colores: `amount` = cuánto del primero. */
export function mix(a: Rgb, b: Rgb, amount: number): Rgb {
  return a.map((v, i) => Math.round(v * amount + b[i] * (1 - amount))) as Rgb;
}

/** Oscurece el color lo justo para llegar a ese contraste sobre un fondo claro. */
function darkOn(rgb: Rgb, bg: Rgb, ratio: number): Rgb {
  let color = rgb;
  for (let i = 0; i < 30 && contrast(color, bg) < ratio; i++) color = color.map((v) => v * 0.9) as Rgb;
  return color;
}

/** Ajusta el color hacia el negro o el blanco (según el fondo) hasta llegar al contraste pedido. */
export function ensureContrast(rgb: Rgb, bg: Rgb, ratio: number): Rgb {
  if (contrast(rgb, bg) >= ratio) return rgb;
  return contrast(bg, [0, 0, 0]) > contrast(bg, [255, 255, 255]) ? darkOn(rgb, bg, ratio) : lightOn(rgb, bg, ratio);
}

/** Aclara el color hacia el blanco lo justo para leerse sobre ese fondo oscuro. */
function lightOn(rgb: Rgb, bg: Rgb, ratio: number): Rgb {
  let color = rgb;
  for (let i = 0; i < 20 && contrast(color, bg) < ratio; i++) color = mix(color, [255, 255, 255], 0.85);
  return color;
}

// Superficie base del tema oscuro (gris pizarra neutro, para teñirse suavemente con la marca sin chocar con cian).
const DARK_BASE: Rgb = [22, 26, 34];
const DARK_PAGE_BASE: Rgb = [14, 17, 23];
const DARK_MUTED_BASE: Rgb = [32, 37, 48];
const DARK_BORDER_BASE: Rgb = [52, 60, 76];
const css = (rgb: Rgb) => `rgb(${rgb.map(Math.round).join(" ")})`;

/** El color guardado de fábrica: la empresa no eligió otro, aunque haya subido su logo. */
export const isFactoryPrimary = (hex: string) => hex.toUpperCase() === DEFAULT_PRIMARY;

/*
 * El diseño de fábrica no se calcula a partir del celeste del logo: son los colores del sistema, los
 * mismos de :root y [data-theme="dark"] en globals.css. Si cambian allí, se cambian también aquí.
 */
const FACTORY_ACCENT = { light: "#13688F", dark: "#1C7AA6" };
const FACTORY_SIDE = { light: "#0B2F45", dark: "#0A151D" };
const FACTORY_VARS: Record<string, string> = {
  "--bl-brand": "#13688F", "--bl-brand-text": "#13688F", "--bl-brand-soft": "#E6F1F6", "--bl-brand-soft-text": "#0B4766", "--bl-brand-line": "#B9D7E4",
  "--bl-page": "#F4F6F8", "--bl-surface-muted": "#F3F6F8", "--bl-border": "#DBE2E8", "--bl-chart-1": "#13688F", "--bl-chart-2": "#8FA9B8",
  "--bd-brand": "#6DB9DA", "--bd-brand-text": "#86C8E4", "--bd-brand-soft": "#1A3646", "--bd-brand-soft-text": "#BFE0EF", "--bd-brand-line": "#2E5669",
  "--bd-page": "#0E1A22", "--bd-surface": "#15242E", "--bd-surface-muted": "#1C2E3A", "--bd-border": "#2A3E4B", "--bd-field-border": "#3D5462",
  "--bd-muted": "#9FB2BE", "--bd-toast-bg": "#2C4C5B", "--bd-toast-line": "#5A8194", "--bd-chart-1": "#4FA3C7", "--bd-chart-2": "#6F8796",
  "--bl-side-bg": FACTORY_SIDE.light, "--bl-side-flyout": FACTORY_SIDE.light, "--bl-side-ring": FACTORY_SIDE.light,
  "--bd-side-bg": FACTORY_SIDE.dark, "--bd-side-flyout": "#13212B", "--bd-side-ring": FACTORY_SIDE.dark,
  "--bd-side-active": "rgb(255 255 255 / 0.10)", "--bd-side-group-active": "rgb(255 255 255 / 0.10)",
};

/** Color de los botones y enlaces sobre fondo claro. */
export function buttonColor(primaryHex: string): Rgb {
  return isFactoryPrimary(primaryHex) ? hexToRgb(FACTORY_ACCENT.light) : readableOnWhite(primaryHex);
}

/**
 * Variables de color de la marca para el ERP y el portal del cliente: las mismas
 * que usan las piezas de interfaz (--p-brand…, --p-accent…, --app-page, --app-surface…),
 * en claro (--bl-…) y en oscuro (--bd-…). La regla `.tenant-brand` de globals.css elige las del tema activo.
 */
export function brandVars(primaryHex: string, accentHex?: string | null): Record<string, string> {
  if (isFactoryPrimary(primaryHex)) {
    // Sin --p-accent: los botones toman los del sistema, que ya cambian entre claro y oscuro.
    const sides = { lightSide: hexToRgb(FACTORY_SIDE.light), darkSide: hexToRgb(FACTORY_SIDE.dark), darkSurface: hexToRgb(FACTORY_VARS["--bd-surface"]) };
    return { ...FACTORY_VARS, ...accentVars(accentHex ?? null, sides) };
  }
  const primary = hexToRgb(primaryHex);
  const accent = readableOnWhite(primaryHex);
  const accentHover = accent.map((v) => v * 0.85) as Rgb;
  const darkSurface = mix(primary, DARK_BASE, 0.08);
  const darkPage = mix(primary, DARK_PAGE_BASE, 0.06);
  const darkSurfaceMuted = mix(primary, DARK_MUTED_BASE, 0.11);
  const darkBorder = mix(primary, DARK_BORDER_BASE, 0.16);
  const darkBrand = lightOn(primary, darkSurface, 4.5);
  // Barra lateral de un solo tono, teñida con el color de la empresa (oscurecido para garantizar contraste con texto blanco).
  const sideMid = accent.map((v) => v * 0.85) as Rgb;
  const sideBot = accent.map((v) => v * 0.63) as Rgb;
  const darkMid = mix(accent, DARK_BASE, 0.52);
  const darkBot = mix(accent, DARK_PAGE_BASE, 0.36);
  return {
    "--bl-brand": css(primary),
    "--bl-brand-text": css(accent),
    "--bl-brand-soft": css(tint(primaryHex, 0.12)),
    "--bl-brand-soft-text": css(accent.map((v) => v * 0.78) as Rgb),
    "--bl-brand-line": css(tint(primaryHex, 0.32)),
    "--bl-page": css(tint(primaryHex, 0.035)),
    "--bl-surface-muted": css(tint(primaryHex, 0.035)),
    "--bl-border": css(mix(primary, [212, 218, 226], 0.16)),
    "--bl-chart-1": css(accent),
    "--bl-chart-2": css(accent.map((v) => v * 0.68) as Rgb),
    "--bd-brand": css(darkBrand),
    "--bd-brand-text": css(lightOn(primary, darkSurface, 6.5)),
    "--bd-brand-soft": css(mix(primary, darkSurface, 0.26)),
    "--bd-brand-soft-text": css(lightOn(mix(primary, [255, 255, 255], 0.35), mix(primary, darkSurface, 0.26), 7)),
    "--bd-brand-line": css(mix(primary, darkSurface, 0.45)),
    "--bd-page": css(darkPage),
    "--bd-surface": css(darkSurface),
    "--bd-surface-muted": css(darkSurfaceMuted),
    "--bd-border": css(darkBorder),
    "--bd-field-border": css(mix(primary, [74, 84, 100], 0.18)),
    "--bd-muted": css(mix(primary, [168, 178, 192], 0.12)),
    "--bd-toast-bg": css(mix(primary, [38, 44, 56], 0.18)),
    "--bd-toast-line": css(mix(primary, [86, 98, 118], 0.25)),
    "--bd-chart-1": css(darkBrand),
    "--bd-chart-2": css(mix(darkBrand, DARK_BASE, 0.65)),
    "--bl-side-bg": css(sideBot),
    "--bl-side-flyout": css(sideBot),
    "--bl-side-ring": css(sideMid),
    "--bd-side-bg": css(darkBot),
    "--bd-side-flyout": css(darkBot),
    "--bd-side-active": `rgb(${accent.map(Math.round).join(" ")} / 0.55)`,
    "--bd-side-group-active": `rgb(${accent.map(Math.round).join(" ")} / 0.38)`,
    "--bd-side-ring": css(darkMid),
    "--p-accent": css(accent),
    "--p-accent-hover": css(accentHover),
    "--p-on-accent": css(textOn(rgbToHex(accent))),
    ...accentVars(accentHex ?? null, { lightSide: sideMid, darkSide: darkMid, darkSurface }),
  };
}

/**
 * Color de acento: segunda serie de los gráficos y marca del menú activo, ajustado para verse
 * (3 : 1, el mínimo de iconos y gráficos) en claro, en oscuro y sobre la barra lateral.
 */
function accentVars(accentHex: string | null, bg: { lightSide: Rgb; darkSide: Rgb; darkSurface: Rgb }): Record<string, string> {
  if (!accentHex || !/^#[0-9a-f]{6}$/i.test(accentHex)) return {};
  const accent = hexToRgb(accentHex);
  return {
    "--bl-chart-2": css(ensureContrast(accent, [255, 255, 255], 3)),
    "--bd-chart-2": css(ensureContrast(accent, bg.darkSurface, 3)),
    "--bl-side-indicator": css(ensureContrast(accent, bg.lightSide, 3)),
    "--bd-side-indicator": css(ensureContrast(accent, bg.darkSide, 3)),
  };
}

/** El fondo del panel de color de la pantalla de ingreso: el principal oscurecido para el texto blanco. */
export function loginPanelColor(primaryHex: string): Rgb {
  if (isFactoryPrimary(primaryHex)) return [11, 58, 85];
  return readableOnWhite(primaryHex);
}

/** El acento como se usa sobre el panel del ingreso (título resaltado): al menos 3 : 1. */
export function accentOnPanel(primaryHex: string, accentHex: string | null): Rgb {
  if (!accentHex) return [191, 230, 248];
  return ensureContrast(hexToRgb(accentHex), loginPanelColor(primaryHex), 3);
}

export type ContrastRow = {
  key: string;
  label: string;
  hint: string;
  fg: Rgb;
  bg: Rgb;
  ratio: number;
  min: number;
  /** Color que el sistema usa en su lugar (ajustado), si es otro. */
  used?: string;
  /** Si el elegido no llega: el color a proponer con «Usar …». */
  suggest?: { field: "primary_color" | "secondary_color"; hex: string };
};

/**
 * Contraste de lo que se ve con estos colores (WCAG AA: texto 4.5 : 1, iconos y títulos grandes 3 : 1).
 * Lo que no llega se ajusta solo en el sistema; aquí se muestra y se puede elegir el ajustado.
 */
export function contrastReport(primaryHex: string, accentHex: string | null): ContrastRow[] {
  const white: Rgb = [255, 255, 255];
  const vars = brandVars(primaryHex, accentHex);
  const darkSurface = parseCss(vars["--bd-surface"]);
  const button = buttonColor(primaryHex);
  const darkText = parseCss(vars["--bd-brand-text"]);
  const rows: ContrastRow[] = [
    {
      key: "button", label: "Botones y enlaces (modo claro)", hint: "Texto blanco sobre el principal, y el principal sobre blanco.",
      fg: white, bg: button, ratio: contrast(white, button), min: 4.5,
      used: rgbToHex(button) !== primaryHex.toUpperCase() ? rgbToHex(button) : undefined,
    },
    {
      key: "dark", label: "Enlaces y títulos (modo oscuro)", hint: "El principal, aclarado sobre las tarjetas oscuras.",
      fg: darkText, bg: darkSurface, ratio: contrast(darkText, darkSurface), min: 4.5, used: rgbToHex(darkText),
    },
  ];
  if (accentHex && /^#[0-9a-f]{6}$/i.test(accentHex)) {
    const accent = hexToRgb(accentHex);
    const panel = loginPanelColor(primaryHex);
    const onLight = ensureContrast(accent, white, 3);
    const onPanel = ensureContrast(accent, panel, 3);
    const onDark = ensureContrast(accent, darkSurface, 3);
    const raw = (fg: Rgb, bg: Rgb) => contrast(fg, bg);
    // Se propone un color solo si sirve en los tres usos: si no, cada uso se ajusta por su lado
    // (proponer uno que arregla un uso y rompe otro llevaría a un ida y vuelta).
    const fitsAll = (hex: string) => {
      const rgb = hexToRgb(hex);
      return raw(rgb, white) >= 3 && raw(rgb, panel) >= 3 && raw(rgb, darkSurface) >= 3;
    };
    const offer = (hex: string) => (fitsAll(hex) ? { suggest: { field: "secondary_color" as const, hex } } : {});
    rows.push(
      {
        key: "accent-light", label: "Acento sobre fondo claro", hint: "Gráficos y marca del menú activo.",
        fg: accent, bg: white, ratio: raw(accent, white), min: 3,
        ...(raw(accent, white) < 3 ? { used: rgbToHex(onLight), ...offer(rgbToHex(onLight)) } : {}),
      },
      {
        key: "accent-panel", label: "Acento sobre el principal", hint: "Título resaltado de la página de ingreso.",
        fg: accent, bg: panel, ratio: raw(accent, panel), min: 3,
        ...(raw(accent, panel) < 3 ? { used: rgbToHex(onPanel), ...offer(rgbToHex(onPanel)) } : {}),
      },
      {
        key: "accent-dark", label: "Acento en modo oscuro", hint: "Gráficos sobre las tarjetas oscuras.",
        fg: accent, bg: darkSurface, ratio: raw(accent, darkSurface), min: 3,
        ...(raw(accent, darkSurface) < 3 ? { used: rgbToHex(onDark), ...offer(rgbToHex(onDark)) } : {}),
      },
    );
  }
  return rows;
}

/** "rgb(1 2 3)" o "#010203" → [1, 2, 3]. */
function parseCss(value: string): Rgb {
  if (value.startsWith("#")) return hexToRgb(value);
  const parts = value.match(/\d+(\.\d+)?/g)?.slice(0, 3).map(Number) ?? [0, 0, 0];
  return [parts[0], parts[1], parts[2]];
}

/**
 * Los colores de un tema ya resueltos para claro u oscuro, como variables: para la vista previa
 * (una caja que no depende del tema de la página).
 */
export function themeTokens(primaryHex: string, accentHex: string | null, mode: "light" | "dark"): Record<string, string> {
  const vars = brandVars(primaryHex, accentHex);
  const pick = (name: string) => vars[`--${mode === "light" ? "bl" : "bd"}-${name}`];
  const light = mode === "light";
  return {
    "--p-brand": pick("brand"),
    "--p-brand-text": pick("brand-text"),
    "--p-brand-soft": pick("brand-soft"),
    "--p-brand-soft-text": pick("brand-soft-text"),
    "--p-brand-line": pick("brand-line"),
    "--app-page": pick("page"),
    "--app-surface": light ? "#ffffff" : pick("surface"),
    "--app-surface-muted": pick("surface-muted"),
    "--app-border": pick("border"),
    "--app-text": light ? "#171717" : "#f4fbfd",
    "--app-muted": light ? "#526778" : pick("muted"),
    "--p-chart-1": pick("chart-1"),
    "--p-chart-2": pick("chart-2") ?? (light ? "#0B5C92" : "#1E6A9B"),
    "--side-bg": pick("side-bg"),
    "--side-active": light ? "rgb(255 255 255 / 0.16)" : pick("side-active"),
    "--side-indicator": pick("side-indicator") ?? "#fff",
    "--p-accent": vars["--p-accent"] ?? FACTORY_ACCENT[mode],
    "--p-on-accent": vars["--p-on-accent"] ?? "#fff",
  };
}

/** Un tono muy suave del color (mezclado con blanco), para fondos de recuadros y filas. */
export function tint(hex: string, amount: number): Rgb {
  const rgb = hexToRgb(hex);
  return rgb.map((v) => Math.round(255 - (255 - v) * amount)) as Rgb;
}
