// Manual y autoayuda: arma el manual del sistema de la empresa y el de la consola con los textos de
// content/, y resuelve qué temas ve cada persona y cuál corresponde a la pantalla abierta.

import { COMERCIAL_SECTIONS } from "./content/comercial";
import { OPERACIONES_SECTIONS } from "./content/operaciones";
import { FINANZAS_SECTIONS } from "./content/finanzas";
import { COMPRAS_SECTIONS } from "./content/compras";
import { ADMIN_SECTIONS, GLOBAL_FAQS } from "./content/administracion";
import { CONSOLE_FAQS, CONSOLE_SECTIONS } from "./content/consola";
import type { HelpManual, HelpRole, HelpSection, HelpTopic } from "./types";

export * from "./types";

// --- Temas de las pantallas nuevas de esta tanda ----------------------------------------------

const BACKUP_TOPIC: HelpTopic = {
  id: "respaldo-y-mantenimiento",
  title: "Respaldo y mantenimiento",
  href: "/settings?tab=backup",
  permission: "tenant.manage",
  roles: ["ADMIN"],
  what: "Descargas una copia completa de los datos de tu empresa a tu equipo, revisas cuándo se descargó la última y exportas a Excel los reportes que más se usan.",
  actions: [
    { label: "Copia completa a este equipo", text: "Prepara un ZIP con todos los datos de tu empresa (un Excel por tabla) y los archivos subidos. Pide tu contraseña, avisa a los demás administradores y queda en la auditoría. Sin el permiso de copias, el botón sale con candado." },
    { label: "Descargar", text: "Baja a tu equipo una copia lista del historial. Cada copia queda disponible unas horas (lo indica la pantalla) y luego se borra del servidor." },
    { label: "Restaurar", text: "No se hace desde aquí: la restauración de datos la hace el equipo de soporte. Solicítala por sus canales de atención." },
    { label: "Exportar datos rápidos", text: "Cuatro tarjetas que descargan en Excel el reporte completo de Cotizaciones, Cuentas por cobrar, Órdenes de trabajo y Proyectos. Cada una pide el permiso de su módulo y el de exportar reportes." },
    { label: "Actualizar lista", text: "Vuelve a leer el historial de copias (mientras una copia se prepara, la pantalla lo hace sola cada pocos segundos)." },
  ],
  steps: [
    "Entra a Administración → Configuración y abre la pestaña «Respaldo y mantenimiento».",
    "Revisa la fecha de la última copia descargada; si el aviso dice «Conviene descargar una nueva», pide otra.",
    "Pulsa «Copia completa a este equipo», escribe tu contraseña y pulsa «Generar copia».",
    "Cuando llegue el aviso de que está lista, pulsa «Descargar» en el historial y guarda el ZIP en un lugar seguro.",
    "Para una descarga puntual, pulsa la tarjeta del reporte que necesitas en «Exportar datos rápidos».",
  ],
  faqs: [
    { q: "¿Qué trae la copia y qué no?", a: "Trae todas las tablas de tu empresa en Excel (o en CSV si una tabla es muy grande), la lista de usuarios con sus roles, los archivos subidos y el logo. No trae contraseñas, códigos de invitación ni los secretos del Credential Vault." },
    { q: "¿Por qué el botón está deshabilitado?", a: "Hay una copia preparándose, tu empresa ya generó su copia del día (se puede pedir otra al día siguiente; las fallidas no cuentan) o tu rol no tiene el permiso de copias completas." },
    { q: "¿Puedo sacar la copia si la suscripción venció?", a: "Sí. Aunque el sistema esté en solo lectura, el administrador puede llevarse los datos de su empresa." },
  ],
  keywords: ["backup", "respaldo", "copia de seguridad", "descargar datos", "exportar todo", "zip"],
};

const HELP_TOPIC: HelpTopic = {
  id: "manual-y-autoayuda",
  title: "Manual y autoayuda",
  href: "/help",
  permission: "",
  roles: ["ADMIN", "MANAGER", "SALES", "OPERATIONS", "TECHNICIAN", "FINANCE", "SUPPORT"],
  what: "Consultas cómo se usa cada pantalla del sistema: qué haces en ella, sus botones, los pasos más comunes y las dudas frecuentes.",
  actions: [
    { label: "Buscador", text: "Escribe lo que necesitas hacer (por ejemplo «anular comprobante» o «respaldo») y la lista se reduce a los módulos que lo mencionan." },
    { label: "Perfil", text: "«Lo que puedo usar» muestra solo las pantallas que tu cuenta abre. Los demás filtros muestran lo que usa cada rol base." },
    { label: "Ir a este módulo", text: "Abre la pantalla del tema. Sale con candado si tu empresa no la tiene en su plan o tu rol no la abre." },
    { label: "Descargar manual PDF", text: "Baja el manual con la marca de tu empresa, con los módulos que tu empresa tiene." },
    { label: "Botón «?» de la barra superior", text: "Abre la ayuda de la pantalla en la que estás, sin salir de ella." },
  ],
  steps: [
    "Pulsa «?» en la barra superior para ver la ayuda de la pantalla abierta, o entra a «Manual y autoayuda» desde el pie del menú.",
    "Busca por lo que quieres hacer o elige un módulo de la lista.",
    "Elige la pestaña del tema y sigue la guía paso a paso.",
    "Si lo necesitas impreso o para compartir, pulsa «Descargar manual PDF».",
  ],
  keywords: ["ayuda", "manual", "guía", "tutorial", "cómo se usa"],
};

const CONSOLE_MAINTENANCE_TOPIC: HelpTopic = {
  id: "consola-mantenimiento",
  title: "Respaldo y mantenimiento",
  href: "/superadmin/maintenance",
  roles: ["ADMIN"],
  what: "Revisas el estado del servidor, los respaldos del servidor y las copias que piden las empresas, ajustas cuánto duran esas copias y limpias la caché del sistema.",
  actions: [
    { label: "Estado del servidor", text: "Tamaño de la base y número de tablas, versiones de PostgreSQL, PHP y Laravel, versión publicada, disco libre, tareas en cola o fallidas y la última vez que corrieron las tareas programadas." },
    { label: "Respaldos del servidor", text: "Lista de los respaldos que deja el script del servidor (base completa, configuración y archivos). Desde la web no se descargan ni se restauran: traen los datos de todas las empresas y la configuración; se restauran por el acceso al servidor siguiendo su procedimiento." },
    { label: "Copias de las empresas", text: "Qué empresa pidió una copia, quién, cuándo, su tamaño, estado y descargas. Nunca su contenido." },
    { label: "Ajustes de las copias", text: "Cada cuántos días se recuerda a las empresas descargar una copia y cuántas horas queda disponible cada copia." },
    { label: "Limpiar caché", text: "Borra la caché de configuración, rutas, vistas y eventos. No cierra códigos de verificación pendientes ni reinicia los contadores de intentos de ingreso. Queda en la auditoría de plataforma." },
  ],
  steps: [
    "Revisa la fecha del último respaldo del servidor; si es antigua, avisa a quien administra el servidor.",
    "Mira las tareas programadas: si no corrieron en los últimos minutos, las copias de las empresas no se generan ni se borran.",
    "Si cambiaste la configuración del servidor y no ves el efecto, pulsa «Limpiar caché».",
    "Ajusta el recordatorio y la vigencia de las copias y pulsa «Guardar».",
  ],
  faqs: [
    { q: "¿Por qué no hay restauración desde la consola?", a: "Restaurar reemplaza los datos de todas las empresas a la vez. Es una operación del servidor, con su propio respaldo previo, y se hace por el acceso al servidor siguiendo el procedimiento documentado." },
  ],
  keywords: ["servidor", "backup", "caché", "estado", "versión", "disco"],
};

const CONSOLE_HELP_TOPIC: HelpTopic = {
  ...HELP_TOPIC,
  id: "consola-manual",
  href: "/superadmin/help",
  roles: ["ADMIN"],
  what: "Consultas cómo se usa cada pantalla de la consola de plataforma.",
  actions: HELP_TOPIC.actions.filter((action) => action.label !== "Perfil"),
};

/** Inserta un tema después de otro en la sección indicada. */
function withTopic(sections: HelpSection[], sectionId: string, topic: HelpTopic, afterId?: string): HelpSection[] {
  return sections.map((section) => {
    if (section.id !== sectionId) return section;
    const topics = [...section.topics];
    const at = afterId ? topics.findIndex((item) => item.id === afterId) : -1;
    topics.splice(at >= 0 ? at + 1 : topics.length, 0, topic);
    return { ...section, topics };
  });
}

let tenantSections: HelpSection[] = [...COMERCIAL_SECTIONS, ...OPERACIONES_SECTIONS, ...FINANZAS_SECTIONS, ...COMPRAS_SECTIONS, ...ADMIN_SECTIONS];
tenantSections = withTopic(tenantSections, "administracion", BACKUP_TOPIC, "configuracion");
tenantSections = withTopic(tenantSections, "cuenta", HELP_TOPIC);

let consoleSections: HelpSection[] = [...CONSOLE_SECTIONS];
consoleSections = withTopic(consoleSections, "consola-plataforma", CONSOLE_MAINTENANCE_TOPIC);
consoleSections = withTopic(consoleSections, "consola-plataforma", CONSOLE_HELP_TOPIC);

export const TENANT_MANUAL: HelpManual = {
  sections: tenantSections,
  featured: [
    { topicId: "respaldo-y-mantenimiento", title: "Respaldo y mantenimiento", text: "Copia completa de tus datos y exportaciones rápidas a Excel.", tone: "amber" },
    { topicId: "cotizaciones", title: "Cotizar y aprobar", text: "Cotizaciones con versiones, aprobación y envío al cliente.", tone: "blue" },
    { topicId: "ordenes-de-trabajo", title: "Órdenes de trabajo", text: "Planificar, asignar técnicos y cerrar con evidencias.", tone: "green" },
    { topicId: "roles-y-permisos", title: "Roles y permisos", text: "Qué puede ver y hacer cada persona de tu empresa.", tone: "violet" },
  ],
  faqs: GLOBAL_FAQS,
};

export const CONSOLE_MANUAL: HelpManual = {
  sections: consoleSections,
  featured: [
    { topicId: "consola-mantenimiento", title: "Respaldo y mantenimiento", text: "Estado del servidor, respaldos y copias de las empresas.", tone: "amber" },
    { topicId: "consola-aprovisionar", title: "Aprovisionar una empresa", text: "Alta de una empresa con su plan y su administrador.", tone: "blue" },
    { topicId: "consola-planes", title: "Planes SaaS", text: "Módulos, límites y precios de cada plan.", tone: "green" },
    { topicId: "consola-auditoria", title: "Auditoría de plataforma", text: "Quién hizo qué en la consola.", tone: "violet" },
  ],
  faqs: CONSOLE_FAQS,
};

// --- Lo que ve cada persona -------------------------------------------------------------------

export type HelpAccess = {
  /** Módulos activos de la empresa (null en la consola: no hay planes). */
  modules: string[] | null;
  modulesOff?: string[];
  permissions: string[] | null;
};

export type TopicState = "open" | "plan" | "off" | "role";

/** Si la persona puede abrir la pantalla del tema, o por qué no. */
export function topicState(topic: HelpTopic, access: HelpAccess): TopicState {
  if (access.modules && topic.module && !access.modules.includes(topic.module)) {
    return access.modulesOff?.includes(topic.module) ? "off" : "plan";
  }
  if (access.permissions && topic.permission && !access.permissions.includes(topic.permission)) return "role";
  return "open";
}

/**
 * Quién ve el manual entero (con los filtros de cada perfil): la consola y quien administra los
 * usuarios y roles de su empresa, para capacitar a su gente. Los demás ven solo lo que pueden usar.
 */
export const WHOLE_MANUAL_PERMISSION = "users.manage";

export function seesWholeManual(access: HelpAccess): boolean {
  return access.permissions === null || access.permissions.includes(WHOLE_MANUAL_PERMISSION);
}

function listTitles(topics: HelpTopic[]): string {
  const names = topics.map((topic) => topic.title);
  return `${names.length > 1 ? `${names.slice(0, -1).join(", ")} y ${names[names.length - 1]}` : names[0]}.`;
}

/** El manual que le toca a la persona: entero, o solo los temas de las pantallas que puede abrir. */
export function manualFor(manual: HelpManual, access: HelpAccess): HelpManual {
  if (seesWholeManual(access)) return manual;
  const sections = manual.sections
    .map((section) => {
      const topics = section.topics.filter((topic) => topicState(topic, access) === "open");
      // El resumen original nombra todas las pantallas del módulo: se rehace con las que quedan.
      return topics.length === section.topics.length ? section : { ...section, topics, summary: listTitles(topics) };
    })
    .filter((section) => section.topics.length > 0);
  return { ...manual, sections, featured: manual.featured.filter((item) => findTopic(sections, item.topicId)) };
}

export const ROLE_FILTER_ALL = "ALL";
export const ROLE_FILTER_MINE = "MINE";
export type RoleFilter = typeof ROLE_FILTER_ALL | typeof ROLE_FILTER_MINE | HelpRole;

const normalize = (text: string) => text.normalize("NFD").replace(/[̀-ͯ]/g, "").toLowerCase();

function topicText(topic: HelpTopic): string {
  return normalize([
    topic.title, topic.what, ...(topic.keywords ?? []), ...topic.steps,
    ...topic.actions.flatMap((action) => [action.label, action.text]),
    ...(topic.faqs ?? []).flatMap((faq) => [faq.q, faq.a]),
  ].join(" "));
}

/** Secciones con los temas que pasan el filtro de perfil y la búsqueda (cada palabra debe aparecer). */
export function filterSections(sections: HelpSection[], access: HelpAccess, role: RoleFilter, query: string): HelpSection[] {
  const words = normalize(query).split(/\s+/).filter((word) => word.length > 1);
  return sections.map((section) => ({
    ...section,
    topics: section.topics.filter((topic) => {
      if (role === ROLE_FILTER_MINE && topicState(topic, access) !== "open") return false;
      if (role !== ROLE_FILTER_MINE && role !== ROLE_FILTER_ALL && !topic.roles.includes(role)) return false;
      if (!words.length) return true;
      const text = normalize(section.title) + " " + topicText(topic);
      return words.every((word) => text.includes(word));
    }),
  })).filter((section) => section.topics.length > 0);
}

export function findTopic(sections: HelpSection[], topicId: string): { section: HelpSection; topic: HelpTopic } | null {
  for (const section of sections) {
    const topic = section.topics.find((item) => item.id === topicId);
    if (topic) return { section, topic };
  }
  return null;
}

/**
 * Tema de la pantalla abierta: el que la pantalla anunció (pestañas) o el de la ruta que más se
 * parece (la más larga que coincide, para que /tenants/new no abra la ayuda de la ficha /tenants/).
 */
export function topicForPath(sections: HelpSection[], pathname: string, announced?: string | null): { section: HelpSection; topic: HelpTopic } | null {
  if (announced) {
    const found = findTopic(sections, announced);
    if (found) return found;
  }
  let best: { section: HelpSection; topic: HelpTopic; length: number; exact: boolean } | null = null;
  for (const section of sections) {
    for (const topic of section.topics) {
      for (const route of [topic.href, ...(topic.match ?? [])]) {
        if (!route || route.includes("?") || route.includes("#")) continue;
        const exact = pathname === route;
        const prefix = pathname.startsWith(route.endsWith("/") ? route : `${route}/`);
        if (!exact && !prefix) continue;
        // Entre varios temas de una misma ruta (listado y ficha), gana el primero con ruta exacta.
        if (!best || route.length > best.length || (route.length === best.length && exact && !best.exact)) {
          best = { section, topic, length: route.length, exact };
        }
      }
    }
  }
  return best ? { section: best.section, topic: best.topic } : null;
}

export function topicCount(sections: HelpSection[]): number {
  return sections.reduce((total, section) => total + section.topics.length, 0);
}
