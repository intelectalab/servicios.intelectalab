import { NextResponse } from "next/server";
import type { NextRequest } from "next/server";
import { SCOPE_COOKIE, TOKEN_COOKIE } from "@/lib/auth";
import { TENANT_HOST_HEADER, tenantOfHost } from "@/lib/tenant-host";

// La landing ("/") es pública: se ve con o sin sesión.
// "/e/{empresa}": ingreso con la marca de una empresa.
// "/ingresar" (empresas), "/clientes" (portal de clientes) y "/consola" (plataforma): un ingreso por acceso.
const AUTH_ROUTES = ["/login", "/ingresar", "/clientes", "/consola", "/forgot-password", "/reset-password", "/e"];

// "/instalar" (el enlace para poner la app en el celular) abre con o sin sesión, en el dominio del sistema.
// Cada tipo de cuenta tiene su propia consola y no entra a la otra.
const TENANT_PREFIXES = ["/dashboard", "/notifications", "/customers", "/suppliers", "/employees", "/actors", "/crm", "/services", "/quotations", "/contracts", "/hour-banks", "/rate-cards", "/orders", "/portal-requests", "/contracted-services", "/work-orders", "/checklist-templates", "/projects", "/timesheets", "/hr", "/agenda", "/campo", "/billable-events", "/invoices", "/receivables", "/payments", "/recurring", "/collections", "/banks", "/cash-flow", "/assets", "/inventory", "/fiscal", "/exchange-rates", "/purchase-orders", "/supplier-invoices", "/payables", "/journal", "/ledger", "/financial-statements", "/budgets", "/chart-of-accounts", "/tickets", "/warranty-claims", "/sla-calendar", "/sla-rules", "/documents", "/credentials", "/reports", "/workflows", "/imports", "/messaging", "/approval-rules", "/security", "/integrations", "/audit", "/plan", "/roles", "/users", "/portal-users", "/settings", "/login-preview", "/profile", "/help"];
const PLATFORM_PREFIXES = ["/superadmin"];
// Portal de clientes: experiencia aparte. "/portal" no coincide con "/portal-requests" ni "/portal-users".
const PORTAL_PREFIXES = ["/portal"];
// Activar la invitación al portal: sin sesión, como el inicio de sesión.
const PORTAL_PUBLIC = ["/portal/activate"];
const PORTAL_HOME = "/portal";
const TENANT_HOME = "/dashboard";
// Módulos desconectados: sus pantallas siguen en el repo, pero las reemplaza Clientes y contactos.
// Para reconectarlos, vaciar esta lista y devolver sus ítems al menú (AppShell.tsx).
const RETIRED_PREFIXES = ["/customers", "/suppliers", "/employees"];
const PLATFORM_HOME = "/superadmin/dashboard";
// Términos, privacidad, cookies y nivel de servicio: públicos, en el dominio de la página.
const LEGAL_PAGES = ["/terminos", "/privacidad", "/cookies", "/nivel-de-servicio"];

// Dos dominios, como "midominio.com" (página pública) y "app.midominio.com" (el sistema).
// Se activa al definir SITE_URL y APP_URL; sin ellas todo vive en un solo dominio.
const SITE_URL = process.env.SITE_URL?.replace(/\/+$/, "");
const APP_URL = process.env.APP_URL?.replace(/\/+$/, "");
const hostOf = (url?: string) => (url ? new URL(url).host.toLowerCase() : null);
const SITE_HOST = hostOf(SITE_URL);
const APP_HOST = hostOf(APP_URL);
const SPLIT_DOMAINS = Boolean(SITE_HOST && APP_HOST && SITE_HOST !== APP_HOST);

// Dirección general del sistema: ahí viven la consola y, desde ahí, cada empresa va a su subdominio.
const GENERAL_URL = APP_URL || process.env.TENANT_URL?.replace(/\/+$/, "");
// Páginas del SaaS: en el subdominio de una empresa se abren en el sitio público.
const MARKETING = ["/blog", "/nosotros", "/contacto", ...LEGAL_PAGES];
// En el subdominio hay un solo ingreso, con la marca, para el equipo y para los clientes del portal.
const TENANT_LOGIN = ["/login", "/ingresar", "/clientes", "/e"];

const homeOf = (scope?: string) => (scope === "platform" ? PLATFORM_HOME : scope === "portal" ? PORTAL_HOME : TENANT_HOME);

const matches = (pathname: string, routes: string[]) =>
  routes.some((route) => pathname === route || pathname.startsWith(`${route}/`));

export function proxy(request: NextRequest) {
  const { pathname, search } = request.nextUrl;
  const tenant = tenantOfHost(request.headers.get("host"));
  if (tenant) return tenantProxy(request, tenant);
  const host = SPLIT_DOMAINS ? request.headers.get("host")?.toLowerCase() : null;

  // En el dominio público viven la landing, el blog, Nosotros, Contacto y los documentos legales: lo demás se abre en el del sistema.
  const isPublicSite = pathname === "/" || pathname === "/blog" || pathname.startsWith("/blog/") || pathname === "/nosotros" || pathname === "/contacto"
    || LEGAL_PAGES.includes(pathname);
  if (SPLIT_DOMAINS && host === SITE_HOST && !isPublicSite) {
    return NextResponse.redirect(new URL(`${pathname}${search}`, APP_URL));
  }

  // En el dominio del sistema no hay landing: la raíz lleva al login o a la consola.
  if (SPLIT_DOMAINS && host === APP_HOST && pathname === "/") {
    const hasToken = Boolean(request.cookies.get(TOKEN_COOKIE)?.value);
    const scope = request.cookies.get(SCOPE_COOKIE)?.value;
    // «Modificar Landing»: el superadmin edita la landing aquí, donde está su sesión (las cookies son de
    // este dominio); lo que guarda lo ven los visitantes en el dominio público. Sin esa sesión, a la landing.
    // La vista previa (?preview=1) también: muestra los borradores con esa sesión.
    if (request.nextUrl.searchParams.get("edit") === "1" || request.nextUrl.searchParams.get("preview") === "1") {
      if (hasToken && scope === "platform") return NextResponse.next();
      return NextResponse.redirect(new URL("/", SITE_URL));
    }
    const target = !hasToken ? "/ingresar" : homeOf(scope);
    return NextResponse.redirect(new URL(target, APP_URL));
  }

  return guard(request);
}

/** Subdominio de una empresa: su ingreso con la marca, su sistema y su portal; lo demás, en la dirección general. */
function tenantProxy(request: NextRequest, tenant: string) {
  const { pathname, search } = request.nextUrl;
  if (matches(pathname, MARKETING)) return NextResponse.redirect(new URL(`${pathname}${search}`, SITE_URL || GENERAL_URL));
  if (matches(pathname, ["/consola", ...PLATFORM_PREFIXES])) return NextResponse.redirect(new URL(`${pathname}${search}`, GENERAL_URL));

  const hasToken = Boolean(request.cookies.get(TOKEN_COOKIE)?.value);
  if (pathname === "/") {
    const portal = request.cookies.get(SCOPE_COOKIE)?.value === "portal";
    return NextResponse.redirect(new URL(!hasToken ? "/ingresar" : portal ? PORTAL_HOME : TENANT_HOME, request.url));
  }
  if (!hasToken && matches(pathname, TENANT_LOGIN)) {
    // Una sola dirección de ingreso; la página es la de la marca (/e/{nombre-corto}).
    if (pathname !== "/ingresar") return NextResponse.redirect(new URL(`/ingresar${search}`, request.url));
    const headers = new Headers(request.headers);
    headers.set(TENANT_HOST_HEADER, tenant);
    // El cambio a /e/{nombre-corto} lo hace next.config.ts según este encabezado. Hacerlo aquí con
    // NextResponse.rewrite falla detrás de nginx: con «-H 127.0.0.1» y https, Next se llama a sí mismo cifrado.
    return NextResponse.next({ request: { headers } });
  }
  return guard(request);
}

/** A dónde puede ir cada quien según tenga sesión y de qué tipo. */
function guard(request: NextRequest) {
  const { pathname } = request.nextUrl;
  const hasToken = Boolean(request.cookies.get(TOKEN_COOKIE)?.value);
  // Solo decide a dónde redirigir; los permisos reales los valida la API.
  const scope = request.cookies.get(SCOPE_COOKIE)?.value;
  const inTenantArea = matches(pathname, TENANT_PREFIXES);
  const inPlatformArea = matches(pathname, PLATFORM_PREFIXES);
  const inPortalPublic = matches(pathname, PORTAL_PUBLIC);
  const inPortalArea = matches(pathname, PORTAL_PREFIXES) && !inPortalPublic;
  const home = homeOf(scope);

  if (!hasToken) {
    // Cada área a su propia página de ingreso.
    const login = inPlatformArea ? "/consola" : inPortalArea ? "/clientes" : "/ingresar";
    return inTenantArea || inPlatformArea || inPortalArea
      ? NextResponse.redirect(new URL(login, request.url))
      : NextResponse.next();
  }

  if (matches(pathname, AUTH_ROUTES)) {
    return NextResponse.redirect(new URL(home, request.url));
  }

  // Una cuenta del portal solo entra a su portal; las del sistema y la plataforma, no al portal.
  if (scope === "portal" && (inTenantArea || inPlatformArea)) {
    return NextResponse.redirect(new URL(PORTAL_HOME, request.url));
  }
  if (scope !== "portal" && inPortalArea) {
    return NextResponse.redirect(new URL(home, request.url));
  }

  if (scope === "platform" && inTenantArea) {
    return NextResponse.redirect(new URL(PLATFORM_HOME, request.url));
  }

  if (scope === "tenant" && inPlatformArea) {
    return NextResponse.redirect(new URL(TENANT_HOME, request.url));
  }

  if (matches(pathname, RETIRED_PREFIXES)) {
    return NextResponse.redirect(new URL(TENANT_HOME, request.url));
  }

  return NextResponse.next();
}

export const config = {
  matcher: [
    "/",
    "/blocked/:path*",
    "/login/:path*",
    "/ingresar/:path*",
    "/instalar",
    "/blog/:path*",
    "/nosotros",
    "/contacto",
    "/terminos",
    "/privacidad",
    "/cookies",
    "/nivel-de-servicio",
    "/clientes/:path*",
    "/consola/:path*",
    "/forgot-password/:path*",
    "/reset-password/:path*",
    "/e/:path*",
    "/dashboard/:path*",
    "/notifications/:path*",
    "/settings/:path*",
    "/login-preview/:path*",
    "/customers/:path*",
    "/suppliers/:path*",
    "/employees/:path*",
    "/actors/:path*",
    "/crm/:path*",
    "/services/:path*",
    "/quotations/:path*",
    "/contracts/:path*",
    "/hour-banks/:path*",
    "/rate-cards/:path*",
    "/orders/:path*",
    "/portal-requests/:path*",
    "/contracted-services/:path*",
    "/work-orders/:path*",
    "/checklist-templates/:path*",
    "/projects/:path*",
    "/timesheets/:path*",
    "/agenda/:path*",
    "/campo/:path*",
    "/billable-events/:path*",
    "/invoices/:path*",
    "/receivables/:path*",
    "/payments/:path*",
    "/recurring/:path*",
    "/collections/:path*",
    "/cash-flow/:path*",
    "/assets/:path*",
    "/inventory/:path*",
    "/banks/:path*",
    "/fiscal/:path*",
    "/exchange-rates/:path*",
    "/purchase-orders/:path*",
    "/supplier-invoices/:path*",
    "/payables/:path*",
    "/journal/:path*",
    "/ledger/:path*",
    "/financial-statements/:path*",
    "/budgets/:path*",
    "/chart-of-accounts/:path*",
    "/tickets/:path*",
    "/warranty-claims/:path*",
    "/documents/:path*",
    "/credentials/:path*",
    "/reports/:path*",
    "/workflows/:path*",
    "/imports/:path*",
    "/messaging/:path*",
    "/approval-rules/:path*",
    "/security/:path*",
    "/integrations/:path*",
    "/plan/:path*",
    "/sla-calendar/:path*",
    "/sla-rules/:path*",
    "/audit/:path*",
    "/roles/:path*",
    "/users/:path*",
    "/portal-users/:path*",
    "/portal/:path*",
    "/portal",
    "/profile/:path*",
    "/help/:path*",
    "/superadmin/:path*",
  ],
};
