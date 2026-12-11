/**
 * Modelos de sección de la landing, tal como los valida la API (LandingContent.php): la consola
 * arma el formulario con esta lista. Si se agrega un campo allá, se agrega aquí.
 */

export type FieldKind = "text" | "textarea" | "rich" | "image" | "side" | "button" | "video" | "consent" | "icon" | "list";

export interface FieldDef {
  name: string;
  kind: FieldKind;
  label: string;
  max?: number;
  req?: boolean;
  hint?: string;
  /** Lista: elementos mínimos para publicar, máximos y campos de cada uno. */
  min?: number;
  maxItems?: number;
  item?: FieldDef[];
  itemLabel?: string;
}

export interface ModelDef { type: string; label: string; icon: string; description: string; fields: FieldDef[] }

const kicker: FieldDef = { name: "kicker", kind: "text", label: "Antetítulo", max: 60, hint: "Texto corto en mayúsculas sobre el título." };
const title: FieldDef = { name: "title", kind: "text", label: "Título", max: 160, req: true };

export const MODELS: ModelDef[] = [
  {
    type: "text_image", label: "Texto con imagen", icon: "image", description: "Un título, un texto y una imagen al lado (a la izquierda o a la derecha).",
    fields: [
      kicker, title,
      { name: "body", kind: "textarea", label: "Texto", max: 2000, hint: "Deja una línea en blanco para separar párrafos." },
      { name: "image", kind: "image", label: "Imagen", req: true },
      { name: "image_alt", kind: "text", label: "Descripción de la imagen", max: 160, hint: "Para lectores de pantalla y buscadores." },
      { name: "side", kind: "side", label: "Imagen a la" },
      { name: "button", kind: "button", label: "Botón" },
    ],
  },
  {
    type: "cards", label: "Tarjetas de beneficios", icon: "view_module", description: "De 2 a 6 tarjetas con ícono, título y texto.",
    fields: [
      kicker, title, { name: "subtitle", kind: "textarea", label: "Bajada", max: 400 },
      { name: "items", kind: "list", label: "Tarjetas", itemLabel: "Tarjeta", min: 2, maxItems: 6, item: [
        { name: "icon", kind: "icon", label: "Ícono" },
        { name: "title", kind: "text", label: "Título", max: 80, req: true },
        { name: "text", kind: "textarea", label: "Texto", max: 300 },
      ] },
    ],
  },
  {
    type: "testimonials", label: "Testimonios", icon: "format_quote", description: "Citas de clientes con nombre y cargo. Se publican solo con su autorización.",
    fields: [
      kicker, title,
      { name: "items", kind: "list", label: "Testimonios", itemLabel: "Testimonio", min: 1, maxItems: 6, item: [
        { name: "quote", kind: "textarea", label: "Testimonio", max: 600, req: true },
        { name: "name", kind: "text", label: "Quién lo dice", max: 120, req: true },
        { name: "detail", kind: "text", label: "Cargo y empresa", max: 160 },
      ] },
      { name: "consent", kind: "consent", label: "Los clientes autorizaron publicar estos testimonios.", req: true },
    ],
  },
  {
    type: "faq", label: "Preguntas frecuentes", icon: "quiz", description: "Preguntas que se abren y cierran, como las de la landing.",
    fields: [
      kicker, title,
      { name: "items", kind: "list", label: "Preguntas", itemLabel: "Pregunta", min: 1, maxItems: 12, item: [
        { name: "q", kind: "text", label: "Pregunta", max: 200, req: true },
        { name: "a", kind: "textarea", label: "Respuesta", max: 1200, req: true },
      ] },
    ],
  },
  {
    type: "cta", label: "Llamado a la acción", icon: "campaign", description: "Un título, un texto y uno o dos botones sobre un fondo de color.",
    fields: [
      title, { name: "text", kind: "textarea", label: "Texto", max: 400 },
      { name: "button", kind: "button", label: "Botón principal", req: true },
      { name: "button2", kind: "button", label: "Botón secundario" },
    ],
  },
  {
    type: "logos", label: "Logos de clientes", icon: "workspaces", description: "Hasta 16 logos. Se publican solo con la autorización de cada cliente.",
    fields: [
      kicker, { ...title, req: false },
      { name: "items", kind: "list", label: "Logos", itemLabel: "Logo", min: 1, maxItems: 16, item: [
        { name: "image", kind: "image", label: "Logo", req: true },
        { name: "name", kind: "text", label: "Empresa", max: 80, req: true },
      ] },
      { name: "consent", kind: "consent", label: "Los clientes autorizaron mostrar sus logos.", req: true },
    ],
  },
  {
    type: "video", label: "Video", icon: "smart_display", description: "Un video de YouTube o de Vimeo con su título.",
    fields: [kicker, title, { name: "text", kind: "textarea", label: "Texto", max: 400 }, { name: "video", kind: "video", label: "Enlace del video", req: true }],
  },
  {
    type: "rich", label: "Texto libre con formato", icon: "article", description: "Texto con subtítulos, listas, negritas y enlaces (el mismo editor del blog).",
    fields: [kicker, { ...title, req: false }, { name: "html", kind: "rich", label: "Texto", max: 20000, req: true }],
  },
];

export const MODEL_BY_TYPE: Record<string, ModelDef> = Object.fromEntries(MODELS.map((m) => [m.type, m]));

export const BACKGROUNDS: [string, string][] = [["white", "Blanco"], ["sand", "Gris claro"], ["blue", "Gris claro con líneas"], ["navy", "Azul de marca"]];

export const BUTTON_ACTIONS: [string, string][] = [
  ["none", "Sin botón"], ["demo", "Abrir «Agendar demo»"], ["register", "Ir a planes y registro"], ["link", "Ir a un enlace"],
];

/** Bloques fijos de la landing, en su orden de siempre (los data-block de page.tsx). */
export const FIXED_BLOCKS: [string, string][] = [
  ["cifras", "Cifras clave"], ["sectores", "Sectores"], ["problema", "Antes y después"], ["video", "Video demostración"],
  ["precios", "Precios"], ["proceso", "Cómo funciona"], ["modulos", "Módulos"], ["beneficios", "Beneficios por área"],
  ["comparativa", "Comparativa"], ["arquitectura", "Seguridad y arquitectura"], ["implementacion", "Implementación"],
  ["casos", "Casos"], ["faq", "Preguntas frecuentes"], ["blog", "Blog"], ["integraciones", "Integraciones"], ["cta", "Llamado final"],
];
