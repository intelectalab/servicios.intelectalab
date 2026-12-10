// Estructura del Manual y autoayuda (ayuda del sistema de la empresa y de la consola).
//
// Una sección es un grupo del menú (Comercial, Finanzas…); cada tema es una pantalla.
// El tema lleva el módulo del plan y el permiso con que se abre la pantalla (los mismos
// de MENU_ITEMS en AppShell): así el manual muestra a cada persona solo lo que su empresa
// tiene, con candado lo que está fuera del plan, y "Aplica a" sale de los roles base.

/** Roles base que crea el sistema en cada empresa (BaseRoles.php) más el administrador. */
export type HelpRole = "ADMIN" | "MANAGER" | "SALES" | "OPERATIONS" | "TECHNICIAN" | "FINANCE" | "SUPPORT";

export const HELP_ROLE_LABELS: Record<HelpRole, string> = {
  ADMIN: "Administrador",
  MANAGER: "Gerencia",
  SALES: "Ventas",
  OPERATIONS: "Operaciones",
  TECHNICIAN: "Técnico",
  FINANCE: "Finanzas",
  SUPPORT: "Soporte",
};

/** Un botón o acción de la pantalla y qué hace. */
export type HelpAction = { label: string; text: string };

export type HelpFaq = { q: string; a: string };

export type HelpTopic = {
  /** Identificador único en todo el manual (kebab-case). */
  id: string;
  /** Título de la pestaña del tema (normalmente el nombre de la pantalla). */
  title: string;
  /** Ruta de la pantalla ("Ir a este módulo" y ayuda contextual). */
  href?: string;
  /** Otras rutas que abren este tema en la ayuda contextual (prefijos). */
  match?: string[];
  /** Código del módulo del plan (module_catalog); sin él, la pantalla no depende del plan. */
  module?: string;
  /** Permiso con que se abre la pantalla; vacío = cualquier usuario. */
  permission?: string;
  /** Roles base que usan esta pantalla. */
  roles: HelpRole[];
  /** "¿Qué estás haciendo en …?": una o dos frases. */
  what: string;
  /** "Acciones clave y botones". */
  actions: HelpAction[];
  /** "Guía operativa paso a paso". */
  steps: string[];
  /** "Dudas frecuentes de esta pantalla" (opcional). */
  faqs?: HelpFaq[];
  /** Palabras extra para el buscador (sinónimos). */
  keywords?: string[];
};

export type HelpSection = {
  id: string;
  title: string;
  /** Resumen de una línea bajo el título en la lista de módulos. */
  summary: string;
  /** Nombre del ícono de lucide-react (p. ej. "Coins"); se resuelve en HelpCenter. */
  icon: string;
  topics: HelpTopic[];
};

/** Tarjeta de "Áreas de ayuda destacadas": salta a un tema. */
export type HelpFeatured = { topicId: string; title: string; text: string; tone: "amber" | "blue" | "green" | "violet" };

export type HelpManual = {
  sections: HelpSection[];
  featured: HelpFeatured[];
  faqs: HelpFaq[];
};
