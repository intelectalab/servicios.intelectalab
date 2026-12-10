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
    { label: "Pedir una restauración", text: "Tu empresa no restaura por su cuenta: indicas a qué fecha y hora volver (hasta 30 días atrás), qué recuperar y qué pasó, con tu contraseña. Soporte lo hace con el respaldo del servidor y te responde por correo; el estado se ve en «Pedidos de restauración». Hay un pedido abierto a la vez." },
    { label: "Huella", text: "Código SHA-256 de cada copia en el historial. Pulsándolo se copia: compáralo con el del archivo descargado para comprobar que no se alteró. Dentro del ZIP, manifiesto.json trae la huella de cada archivo." },
    { label: "Exportar datos rápidos", text: "Cuatro tarjetas que descargan en Excel el reporte completo de Cotizaciones, Cuentas por cobrar, Órdenes de trabajo y Proyectos. Cada una pide el permiso de su módulo y el de exportar reportes." },
    { label: "Actualizar lista", text: "Vuelve a leer el historial de copias (mientras una copia se prepara, la pantalla lo hace sola cada pocos segundos)." },
  ],
  steps: [
    "Entra a Administración → Configuración y abre la pestaña «Respaldo y mantenimiento».",
    "Revisa la fecha de la última copia descargada; si el aviso dice «Conviene descargar una nueva», pide otra.",
    "Pulsa «Copia completa a este equipo», escribe tu contraseña y pulsa «Generar copia».",
    "Cuando llegue el aviso de que está lista, pulsa «Descargar» en el historial y guarda el ZIP en un lugar seguro.",
    "Para una descarga puntual, pulsa la tarjeta del reporte que necesitas en «Exportar datos rápidos».",
    "Si se borró o dañó algo, pulsa «Pedir una restauración», indica la fecha y hora a la que volver, qué recuperar y qué pasó, y envía el pedido.",
  ],
  faqs: [
    { q: "¿Qué trae la copia y qué no?", a: "Trae todas las tablas de tu empresa en Excel (o en CSV si una tabla es muy grande), la lista de usuarios con sus roles, los archivos subidos y el logo. No trae contraseñas, códigos de invitación ni los secretos del Credential Vault." },
    { q: "¿Por qué el botón está deshabilitado?", a: "Hay una copia preparándose, tu empresa ya generó su copia del día (se puede pedir otra al día siguiente; las fallidas no cuentan) o tu rol no tiene el permiso de copias completas." },
    { q: "¿Puedo sacar la copia si la suscripción venció?", a: "Sí. Aunque el sistema esté en solo lectura, el administrador puede llevarse los datos de su empresa." },
    { q: "¿Qué pasa con lo que registré después de la fecha que pedí?", a: "Al restaurar, los datos de tu empresa vuelven a cómo estaban en ese momento: lo registrado después se pierde. Descarga antes una copia completa si la necesitas; soporte te lo confirma antes de restaurar." },
    { q: "¿Cómo compruebo la huella?", a: "En Windows: certutil -hashfile archivo.zip SHA256. En Mac o Linux: shasum -a 256 archivo.zip. Debe coincidir con la del historial." },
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

const ASSISTANT_TOPIC: HelpTopic = {
  id: "asistente",
  title: "Asistente (Alt+K)",
  permission: "",
  roles: ["ADMIN", "MANAGER", "SALES", "OPERATIONS", "TECHNICIAN", "FINANCE", "SUPPORT"],
  what: "Le preguntas con tus palabras por tus pendientes, por un documento por su código o cómo hacer algo, y te responde con los datos que tu cuenta puede ver.",
  actions: [
    { label: "Botón redondo (abajo a la derecha) o Alt+K", text: "Abre y cierra el asistente en cualquier pantalla; Esc también lo cierra." },
    { label: "Preguntas de ejemplo", text: "Las que salen al abrirlo dependen de lo que tu rol puede usar." },
    { label: "Respuestas", text: "Cada fila lleva a su registro y «Ver en el módulo» abre la lista completa. Si preguntas algo que tu rol no ve, responde con un candado y sin cifras." },
    { label: "¿Cómo hago...?", text: "Busca en este manual (solo los temas de tu rol) y te muestra los pasos, «Ir a este módulo» y «Ver en el manual»." },
    { label: "¿Te sirvió?", text: "Marca si la respuesta te ayudó; sirve para mejorarlo." },
    { label: "Enseñar palabras (birrete)", text: "Solo quien administra la empresa: le enseña palabras propias («guía» = «orden de trabajo») y ve lo que no entendió, sin números ni códigos." },
  ],
  steps: [
    "Pulsa el botón redondo de abajo a la derecha o Alt+K.",
    "Escribe tu pregunta, por ejemplo «¿Qué vence esta semana?», «¿Cómo va la OT-2026-0004?» o «¿Cuánto me debe Minera Prueba?», o elige una de ejemplo.",
    "Pulsa una fila de la respuesta para abrir el registro.",
    "Si no te entiende, prueba con otras palabras; quien administra puede enseñarle las de tu empresa.",
  ],
  faqs: [
    { q: "¿Usa inteligencia artificial?", a: "No. Reconoce palabras clave y códigos, y responde con las mismas consultas que las pantallas del sistema, con tus permisos y tu alcance. Tus datos no salen del sistema." },
    { q: "¿Se guardan mis preguntas?", a: "La conversación queda solo en tu navegador mientras la pestaña esté abierta. El sistema registra qué consulta se respondió y, si no entendió la pregunta, su texto sin números, por 90 días, para mejorarlo." },
  ],
  keywords: ["asistente", "chat", "preguntar", "alt k", "bot", "sinónimos", "enseñar palabras"],
};

const CONSOLE_ASSISTANT_TOPIC: HelpTopic = {
  ...ASSISTANT_TOPIC,
  id: "consola-asistente",
  roles: ["ADMIN"],
  what: "Le preguntas por la plataforma: pendientes, pruebas y suscripciones por vencer, ingresos, empresas nuevas, salud, demos, reclamos, copias de las empresas o los datos de una empresa.",
  actions: ASSISTANT_TOPIC.actions.filter((action) => !action.label.startsWith("Enseñar")),
  steps: ["Pulsa el botón redondo de abajo a la derecha o Alt+K.", "Escribe tu pregunta, por ejemplo «¿Qué hay pendiente?» o «¿Hay reclamos por responder?».", "Pulsa una fila para abrir la pantalla."],
  faqs: [{ q: "¿Ve los datos de las empresas?", a: "No. Usa el usuario de base de la consola: solo datos de control (empresa, plan, fechas, estados), nunca los registros de una empresa." }],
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
    { label: "Pedidos de restauración", text: "Lo que piden las empresas desde su Configuración: a qué fecha y hora volver, qué recuperar y qué pasó. «Atender» lo pasa a En curso, Restaurado o Rechazado con una respuesta (obligatoria al cerrarlo), que le llega por correo a quien lo pidió." },
    { label: "Copias de las empresas", text: "Qué empresa pidió una copia, quién, cuándo, su tamaño, estado y descargas. Nunca su contenido." },
    { label: "Ajustes de las copias", text: "Cada cuántos días se recuerda a las empresas descargar una copia y cuántas horas queda disponible cada copia." },
    { label: "Limpiar caché", text: "Borra la caché de configuración, rutas, vistas y eventos. No cierra códigos de verificación pendientes ni reinicia los contadores de intentos de ingreso. Queda en la auditoría de plataforma." },
  ],
  steps: [
    "Revisa la fecha del último respaldo del servidor; si es antigua, avisa a quien administra el servidor.",
    "Mira las tareas programadas: si no corrieron en los últimos minutos, las copias de las empresas no se generan ni se borran.",
    "Si cambiaste la configuración del servidor y no ves el efecto, pulsa «Limpiar caché».",
    "Ajusta el recordatorio y la vigencia de las copias y pulsa «Guardar».",
    "Si hay pedidos de restauración sin cerrar, pulsa «Atender», pásalo a En curso, restaura por el acceso al servidor y ciérralo con la respuesta.",
  ],
  faqs: [
    { q: "¿Por qué no hay restauración desde la consola?", a: "Un respaldo del servidor trae a todas las empresas. Restaurar una sola es una operación del servidor, con su propio respaldo previo, y se hace por el acceso al servidor siguiendo el procedimiento documentado; aquí solo se lleva el estado del pedido." },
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
tenantSections = withTopic(tenantSections, "cuenta", ASSISTANT_TOPIC);

let consoleSections: HelpSection[] = [...CONSOLE_SECTIONS];
consoleSections = withTopic(consoleSections, "consola-plataforma", CONSOLE_MAINTENANCE_TOPIC);
consoleSections = withTopic(consoleSections, "consola-plataforma", CONSOLE_HELP_TOPIC);
consoleSections = withTopic(consoleSections, "consola-plataforma", CONSOLE_ASSISTANT_TOPIC);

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

const SEARCH_STOPWORDS = new Set([
  "como", "cual", "cuales", "donde", "para", "por", "que", "una", "uno", "unos", "unas", "los", "las", "del", "con", "sin", "hago",
  "puedo", "debo", "quiero", "necesito", "tengo", "esta", "este", "esto", "hay", "mis", "sus", "pasos", "sistema", "manera", "forma",
]);

/**
 * Temas del manual que mejor responden una pregunta escrita con palabras propias (para el asistente):
 * cada palabra suma más si está en el título, luego en los sinónimos, luego en el resto del tema.
 */
export function searchTopics(sections: HelpSection[], question: string, limit = 3): { section: HelpSection; topic: HelpTopic }[] {
  const words = normalize(question).replace(/[^a-z0-9 ]+/g, " ").split(/\s+/)
    .filter((word) => word.length > 2 && !SEARCH_STOPWORDS.has(word))
    .map((word) => (word.length > 4 ? word.slice(0, -1) : word));
  if (!words.length) return [];
  const scored: { section: HelpSection; topic: HelpTopic; score: number }[] = [];
  for (const section of sections) {
    for (const topic of section.topics) {
      const title = normalize(topic.title);
      const keys = normalize((topic.keywords ?? []).join(" "));
      const rest = topicText(topic);
      let score = 0;
      for (const word of words) {
        if (title.includes(word)) score += 3;
        else if (keys.includes(word)) score += 2;
        else if (rest.includes(word)) score += 1;
      }
      if (score >= 2) scored.push({ section, topic, score });
    }
  }
  return scored.sort((a, b) => b.score - a.score).slice(0, limit).map(({ section, topic }) => ({ section, topic }));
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
