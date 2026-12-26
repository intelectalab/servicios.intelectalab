"use client";

import { useEffect, useRef, useState, type ReactNode } from "react";
import { usePathname, useRouter } from "next/navigation";
import { Building2, CreditCard, Eye, Globe, Home, LayoutDashboard, Plus, Receipt, Settings, ShieldCheck, Newspaper, BookOpen, CalendarCheck2, Quote, UserCog, HardDriveDownload, Scale, Bug } from "lucide-react";
import { apiFetch } from "@/lib/api";
import { PROFILE_NAME_EVENT, clearSession } from "@/lib/auth";
import Header, { type UserProfile } from "@/components/layout/Header";
import { HelpDrawer } from "@/components/help/HelpDrawer";
import { AssistantPanel } from "@/components/assistant/AssistantPanel";
import { CONSOLE_MANUAL } from "@/lib/help";
import Sidebar, { type BuiltMenuItem } from "@/components/layout/Sidebar";

const INICIO = "Inicio";
const EMPRESAS = "Empresas y planes";
// Lo que se ve en la web pública: la landing, lo que llega desde ella y su contenido.
const LANDING = "Landing";
const PLATAFORMA = "Plataforma";
const PLATFORM_NAME = "Plataforma SaaS";
const PROFILE_HREF = "/superadmin/profile";
const HELP_HREF = "/superadmin/help";

// La consola de plataforma usa la misma barra lateral y cabecera que el ERP.
// Aquí no hay módulos por plan ni permisos por rol (el acceso lo decide
// is_super_admin), así que "module" y "requiredPermission" son solo de relleno.

const ADMIN_MENU_ITEMS: BuiltMenuItem[] = [
  { href: "/superadmin/dashboard", label: "Dashboard", icon: LayoutDashboard, superModule: INICIO, module: "PLATAFORMA", requiredPermission: "platform" },

  { href: "/superadmin/tenants", label: "Tenants / Empresas", icon: Building2, superModule: EMPRESAS, module: "PLATAFORMA", requiredPermission: "platform" },
  { href: "/superadmin/tenants/new", label: "Aprovisionar tenant", icon: Plus, superModule: EMPRESAS, module: "PLATAFORMA", requiredPermission: "platform" },
  { href: "/superadmin/plans", label: "Planes SaaS", icon: CreditCard, superModule: EMPRESAS, module: "PLATAFORMA", requiredPermission: "platform" },
  { href: "/superadmin/subscriptions", label: "Suscripciones", icon: Receipt, superModule: EMPRESAS, module: "PLATAFORMA", requiredPermission: "platform" },

  { href: "/superadmin/landing", label: "Modificar Landing", icon: Globe, superModule: LANDING, module: "PLATAFORMA", requiredPermission: "platform" },
  { href: "/superadmin/demos", label: "Solicitudes de demo", icon: CalendarCheck2, superModule: LANDING, module: "PLATAFORMA", requiredPermission: "platform" },
  { href: "/superadmin/reclamaciones", label: "Libro de Reclamaciones", icon: BookOpen, superModule: LANDING, module: "PLATAFORMA", requiredPermission: "platform" },
  { href: "/superadmin/casos", label: "Casos", icon: Quote, superModule: LANDING, module: "PLATAFORMA", requiredPermission: "platform" },
  { href: "/superadmin/blog", label: "Blog", icon: Newspaper, superModule: LANDING, module: "PLATAFORMA", requiredPermission: "platform" },
  { href: "/superadmin/legal", label: "Documentos legales", icon: Scale, superModule: LANDING, module: "PLATAFORMA", requiredPermission: "platform" },

  { href: "/superadmin/users", label: "Usuarios SuperAdmin", icon: UserCog, superModule: PLATAFORMA, module: "PLATAFORMA", requiredPermission: "platform" },
  { href: "/superadmin/settings", label: "Configuración", icon: Settings, superModule: PLATAFORMA, module: "PLATAFORMA", requiredPermission: "platform" },
  { href: "/superadmin/maintenance", label: "Respaldo y mantenimiento", icon: HardDriveDownload, superModule: PLATAFORMA, module: "PLATAFORMA", requiredPermission: "platform" },
  { href: "/superadmin/errores", label: "Errores del sistema", icon: Bug, superModule: PLATAFORMA, module: "PLATAFORMA", requiredPermission: "platform" },
  { href: "/superadmin/audit", label: "Auditoría de plataforma", icon: Eye, superModule: PLATAFORMA, module: "PLATAFORMA", requiredPermission: "platform" },
];

const GROUP_ICONS = {
  [INICIO]: Home,
  [EMPRESAS]: Building2,
  [LANDING]: Globe,
  [PLATAFORMA]: ShieldCheck,
};

const SEARCH_SCREENS = [
  ...ADMIN_MENU_ITEMS.map((item) => ({ label: item.label, href: item.href, group: item.superModule })),
  { label: "Mi perfil", href: PROFILE_HREF, group: "Cuenta" },
  { label: "Manual y autoayuda", href: HELP_HREF, group: "Cuenta" },
];

const SIDEBAR_STATE_KEY = "erp-superadmin-sidebar-open";
// En la consola el manual trae todas las pantallas: no hay planes ni roles.
const CONSOLE_ACCESS = { modules: null, permissions: null };

export default function SuperAdminLayout({ children }: { children: ReactNode }) {
  const pathname = usePathname();
  const router = useRouter();
  const [sidebarOpen, setSidebarOpen] = useState(true);
  const sidebarPreferenceLoaded = useRef(false);
  const [mobileOpen, setMobileOpen] = useState(false);
  const [loggingOut, setLoggingOut] = useState(false);
  const [helpOpen, setHelpOpen] = useState(false);
  const [currentUser, setCurrentUser] = useState<UserProfile | null>(null);

  useEffect(() => {
    const frameId = window.requestAnimationFrame(() => {
      const stored = window.localStorage.getItem(SIDEBAR_STATE_KEY);
      if (stored !== null) setSidebarOpen(stored === "true");
      sidebarPreferenceLoaded.current = true;
    });

    return () => window.cancelAnimationFrame(frameId);
  }, []);

  useEffect(() => {
    if (!sidebarPreferenceLoaded.current) return;
    window.localStorage.setItem(SIDEBAR_STATE_KEY, String(sidebarOpen));
  }, [sidebarOpen]);

  useEffect(() => {
    let cancelled = false;

    async function loadUserData() {
      try {
        const userResponse = await apiFetch<{ name: string; email: string }>("/v1/me");
        if (!cancelled && userResponse) {
          setCurrentUser({
            name: userResponse.name,
            email: userResponse.email,
            role: "Super Administrador",
          });
        }
      } catch (err) {
        console.error("Error al cargar datos de sesión de superadmin", err);
      }
    }

    loadUserData();
    // Mi perfil avisa cuando la persona cambia su nombre: la cabecera lo toma sin recargar.
    const renamed = (event: Event) => {
      const name = (event as CustomEvent<string>).detail;
      setCurrentUser((current) => (current ? { ...current, name } : current));
    };
    window.addEventListener(PROFILE_NAME_EVENT, renamed);
    return () => {
      cancelled = true;
      window.removeEventListener(PROFILE_NAME_EVENT, renamed);
    };
  }, []);

  async function handleLogout() {
    setLoggingOut(true);
    try {
      await apiFetch("/v1/logout", { method: "POST" });
    } catch {
      // Ignorar error de red y limpiar localmente
    } finally {
      clearSession();
      router.push("/consola");
    }
  }

  const currentItem = [...ADMIN_MENU_ITEMS].sort((a, b) => b.href.length - a.href.length).find((item) => pathname?.startsWith(item.href));
  const onProfile = Boolean(pathname?.startsWith(PROFILE_HREF));
  const onHelp = Boolean(pathname?.startsWith(HELP_HREF));
  const currentSection = currentItem?.label ?? (onProfile ? "Mi perfil" : onHelp ? "Manual y autoayuda" : "Administración Global");
  const currentGroup = currentItem?.superModule ?? (onProfile || onHelp ? "Cuenta" : undefined);

  const sidebar = (compact: boolean) => (
    <Sidebar
      items={ADMIN_MENU_ITEMS}
      compact={compact}
      permissionsLoading={false}
      onNavigate={() => setMobileOpen(false)}
      onLogout={handleLogout}
      loggingOut={loggingOut}
      groupIcons={GROUP_ICONS}
      user={currentUser}
      tenantName={PLATFORM_NAME}
      profileHref={PROFILE_HREF}
      helpHref={HELP_HREF}
    />
  );

  return (
    <div className="app-page flex h-screen min-h-0 overflow-hidden">
      {/* Sidebar desktop */}
      <aside
        className={`app-surface app-border hidden h-full min-h-0 shrink-0 overflow-visible border-r transition-[width] duration-300 md:block ${
          sidebarOpen ? "w-64" : "w-16"
        }`}
      >
        {sidebar(!sidebarOpen)}
      </aside>

      {/* Sidebar mobile (drawer) */}
      {mobileOpen && (
        <div className="fixed inset-0 z-[200] md:hidden">
          <div className="absolute inset-0 bg-black/30" onClick={() => setMobileOpen(false)} />
          <aside className="app-surface absolute inset-y-0 left-0 w-64 shadow-xl">{sidebar(false)}</aside>
        </div>
      )}

      {/* Contenedor Principal */}
      <div className="flex min-h-0 min-w-0 flex-1 flex-col">
        <Header
          open={sidebarOpen || mobileOpen}
          currentSection={currentSection}
          currentGroup={currentGroup}
          onToggle={() => {
            setSidebarOpen((value) => !value);
            setMobileOpen((value) => !value);
          }}
          user={currentUser}
          onLogout={handleLogout}
          tenantName={PLATFORM_NAME}
          screens={SEARCH_SCREENS}
          canSearchCompanies
          profileHref={PROFILE_HREF}
          onHelp={() => setHelpOpen(true)}
        />
        {helpOpen && (
          <HelpDrawer
            manual={CONSOLE_MANUAL}
            access={CONSOLE_ACCESS}
            brand="platform"
            pathname={pathname ?? "/superadmin"}
            helpHref={HELP_HREF}
            onClose={() => setHelpOpen(false)}
          />
        )}
        {currentUser && (
          <AssistantPanel endpoint="/v1/superadmin/assistant" manual={CONSOLE_MANUAL} access={CONSOLE_ACCESS} helpHref={HELP_HREF} storageKey={`assistant-console:${currentUser.email}`} />
        )}

        <main className="min-h-0 flex-1 overflow-y-auto px-4 py-5 sm:px-6 lg:px-8 lg:py-7">{children}</main>
      </div>
    </div>
  );
}
