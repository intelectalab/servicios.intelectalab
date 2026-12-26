"use client";

import Image from "next/image";
import Link from "next/link";
import { usePathname } from "next/navigation";
import { LogOut, Lock, X, ChevronRight, Layers, Clock3, Building2, BookOpen, Star } from "lucide-react";
import { createPortal } from "react-dom";
import { useEffect, useMemo, useRef, useState, useSyncExternalStore, type ComponentType } from "react";
import { poppins } from "@/lib/fonts";

type MenuIcon = ComponentType<{ size?: number; strokeWidth?: number; color?: string; className?: string }>;

/** Pantalla ya construida: navega, y se bloquea u oculta según módulo y permiso. */
export type BuiltMenuItem = {
  href: string;
  label: string;
  /** Código del módulo en el catálogo; si la empresa no lo tiene, el ítem sale con candado. Sin él, no depende del plan. */
  module?: string;
  requiredPermission: string;
  icon: MenuIcon;
  locked?: boolean;
  /** Por qué tiene candado: fuera del plan, o apagado por la propia empresa (Módulos y plan). */
  lockReason?: "plan" | "off";
  superModule?: string;
  badge?: string;
  soon?: false;
  target?: string;
};

/** Pantalla del prototipo que aún no existe: ocupa su lugar en el menú, sin navegar. */
export type SoonMenuItem = {
  label: string;
  icon: MenuIcon;
  superModule?: string;
  soon: true;
};

export type MenuItem = BuiltMenuItem | SoonMenuItem;

type SidebarProps = {
  items: MenuItem[];
  compact?: boolean;
  permissionsLoading: boolean;
  onNavigate: () => void;
  onLogout: () => void;
  loggingOut: boolean;
  /** Ícono de cada grupo (clave = superModule). */
  groupIcons?: Record<string, MenuIcon>;
  /** Usuario de la sesión, para la tarjeta bajo el logo. */
  user?: { name: string; role?: string } | null;
  /** Empresa de la sesión, bajo la tarjeta de usuario. */
  tenantName?: string;
  /** Logo de la empresa (Configuración → Marca de la empresa), si subió uno. */
  tenantLogo?: string | null;
  /** Logo para fondo oscuro (Apariencia): va sobre la barra, sin la placa blanca. */
  tenantLogoDark?: string | null;
  /** Si la empresa personalizó su marca (logo o colores), se muestra el sello "Powered by GsCreativas" abajo. */
  tenantCustomized?: boolean;
  /** Ruta de "Mi perfil" (la consola de plataforma usa la suya). */
  profileHref?: string;
  /** Ruta de "Manual y autoayuda" (la consola de plataforma usa la suya). */
  helpHref?: string;
  /** Planes de la página pública, para "Ver planes" de un módulo fuera del plan. */
  plansUrl?: string;
  /** Pantallas de «Tu día a día» (rutas, en orden). Con ellas, las áreas arrancan plegadas. */
  favorites?: string[];
  /** Agrega o quita una pantalla de «Tu día a día». */
  onToggleFavorite?: (href: string) => void;
};

/**
 * Colores de la barra: un solo tono sobrio, sin degradado; la pantalla activa se marca con la línea
 * lateral y un fondo suave (variables --side-… de globals.css, o los de la marca de la empresa).
 */
// Ojo: aquí no se usan clases "bg-white…": globals.css las repinta en tema oscuro.
const SIDEBAR_BACKGROUND = "var(--side-bg)";

// Grupos del menú que la persona dejó plegados (true) o desplegados (false). Se recuerda en su
// navegador; todas las barras abiertas (escritorio, teléfono, otra pestaña) leen lo mismo.
const SIDEBAR_GROUPS_KEY = "erp-sidebar-groups";
const SIDEBAR_GROUPS_EVENT = "erp-sidebar-groups-change";

function subscribeToGroups(onChange: () => void) {
  window.addEventListener(SIDEBAR_GROUPS_EVENT, onChange);
  window.addEventListener("storage", onChange);
  return () => {
    window.removeEventListener(SIDEBAR_GROUPS_EVENT, onChange);
    window.removeEventListener("storage", onChange);
  };
}

// Si el navegador no deja guardar, el menú se sigue abriendo y cerrando; solo no se recuerda.
const unsavedGroups: { text: string | null } = { text: null };

function storedGroupsText() {
  if (unsavedGroups.text !== null) return unsavedGroups.text;
  try {
    return window.localStorage.getItem(SIDEBAR_GROUPS_KEY) ?? "{}";
  } catch {
    return "{}";
  }
}

function saveGroups(text: string) {
  try {
    window.localStorage.setItem(SIDEBAR_GROUPS_KEY, text);
    unsavedGroups.text = null;
  } catch {
    unsavedGroups.text = text;
  }
  window.dispatchEvent(new Event(SIDEBAR_GROUPS_EVENT));
}

function parseGroups(text: string): Record<string, boolean> {
  try {
    const stored: unknown = JSON.parse(text);
    if (!stored || typeof stored !== "object" || Array.isArray(stored)) return {};
    return Object.fromEntries(Object.entries(stored).filter(([, collapsed]) => typeof collapsed === "boolean")) as Record<string, boolean>;
  } catch {
    return {};
  }
}

// Los nombres largos del menú no se cortan con "…": pasan a la línea siguiente.
const WRAP = "min-w-0 leading-snug [overflow-wrap:anywhere]";

function Logo({ tenantLogo, tenantLogoDark, tenantName }: { tenantLogo?: string | null; tenantLogoDark?: string | null; tenantName?: string }) {
  if (tenantLogoDark) {
    return (
      <div className="flex h-11 w-full items-center px-1">
        {/* eslint-disable-next-line @next/next/no-img-element -- data URL del logo limpio de la empresa. */}
        <img src={tenantLogoDark} alt={tenantName ? `Logo de ${tenantName}` : "Logo de la empresa"} className="max-h-9 max-w-full object-contain object-left" />
      </div>
    );
  }
  if (tenantLogo) {
    return (
      <div className="flex h-11 w-full items-center justify-center rounded-lg bg-[#fff] px-3 py-1.5 shadow-[0_2px_8px_rgba(0,0,0,0.12)]">
        {/* eslint-disable-next-line @next/next/no-img-element -- data URL del logo limpio de la empresa. */}
        <img src={tenantLogo} alt={tenantName ? `Logo de ${tenantName}` : "Logo de la empresa"} className="max-h-8 max-w-full object-contain" />
      </div>
    );
  }
  return (
    <div className="relative h-9 w-[164px]">
      <Image src="/brand/intelectaerp-logo-blanco.png" unoptimized alt="IntelectaERP" fill priority sizes="164px" className="object-contain object-left" />
    </div>
  );
}

export default function Sidebar({
  items,
  compact = false,
  permissionsLoading,
  onNavigate,
  onLogout,
  loggingOut,
  groupIcons = {},
  tenantName,
  tenantLogo,
  tenantLogoDark,
  tenantCustomized = false,
  helpHref = "/help",
  plansUrl = "/#plans",
  favorites,
  onToggleFavorite,
}: SidebarProps) {
  const pathname = usePathname();
  const [tooltip, setTooltip] = useState<{ label: string; top: number; left: number } | null>(null);
  const [upgradeModalModule, setUpgradeModalModule] = useState<string | null>(null);
  // Modo íconos: grupo cuyo panel de pantallas está abierto junto a su ícono.
  const [flyout, setFlyout] = useState<{ group: string; left: number; top?: number; bottom?: number } | null>(null);
  const flyoutPanel = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (!flyout) return;
    const close = (event: MouseEvent) => {
      const target = event.target as HTMLElement;
      if (!flyoutPanel.current?.contains(target) && !target.closest("[data-group-icon]")) setFlyout(null);
    };
    const onKey = (event: KeyboardEvent) => { if (event.key === "Escape") setFlyout(null); };
    document.addEventListener("mousedown", close);
    document.addEventListener("keydown", onKey);
    return () => {
      document.removeEventListener("mousedown", close);
      document.removeEventListener("keydown", onKey);
    };
  }, [flyout]);

  // Al desplegar la barra, el panel del modo íconos ya no aplica.
  const openFlyout = compact ? flyout : null;

  function toggleFlyout(event: { currentTarget: HTMLElement }, group: string) {
    if (flyout?.group === group) {
      setFlyout(null);
      return;
    }
    const rect = event.currentTarget.getBoundingClientRect();
    // En la mitad inferior de la pantalla el panel crece hacia arriba para no salirse.
    const below = rect.top < window.innerHeight / 2;
    setTooltip(null);
    setFlyout({
      group,
      left: rect.right + 10,
      ...(below ? { top: Math.max(8, rect.top - 6) } : { bottom: Math.max(8, window.innerHeight - rect.bottom - 6) }),
    });
  }
  // Lo que la persona abrió o cerró a mano manda sobre lo anterior. En el servidor no hay nada
  // guardado: se dibuja lo de siempre y el navegador lo ajusta al cargar.
  const storedText = useSyncExternalStore(subscribeToGroups, storedGroupsText, () => "{}");
  const storedGroups = useMemo(() => parseGroups(storedText), [storedText]);

  const toggleGroup = (group: string) => {
    saveGroups(JSON.stringify({ ...parseGroups(storedGroupsText()), [group]: !isCollapsedGroup(group) }));
  };

  function showTooltip(event: { currentTarget: HTMLElement }, label: string, locked?: boolean) {
    const rect = event.currentTarget.getBoundingClientRect();
    const text = locked ? `${label} (Requiere cambio de plan)` : label;
    setTooltip({ label: text, top: rect.top + rect.height / 2, left: rect.right + 12 });
  }

  const isActive = (href: string) => pathname === href || Boolean(pathname?.startsWith(`${href}/`));

  // «Inicio» va suelto arriba; el resto, por área.
  const home = favorites ? items.find((item): item is BuiltMenuItem => !item.soon && item.superModule === "Inicio") : undefined;
  const daily = (favorites ?? []).flatMap((href) => items.filter((item): item is BuiltMenuItem => !item.soon && item.href === href));
  const inDaily = daily.some((item) => isActive(item.href));

  const groupedItems = items.reduce((acc, item) => {
    const group = item.superModule || "CORE";
    if (item === home) return acc;
    if (!acc[group]) acc[group] = [];
    acc[group].push(item);
    return acc;
  }, {} as Record<string, MenuItem[]>);

  // Lo que la persona abrió o cerró a mano manda. Si no tocó el área: con «Tu día a día» arranca
  // plegada, salvo la de la pantalla abierta; sin él (la consola), desplegada.
  function isCollapsedGroup(group: string) {
    const chosen = storedGroups[group];
    if (chosen !== undefined) return chosen;
    if (!favorites) return false;
    return inDaily || !(groupedItems[group] ?? []).some((item) => !item.soon && isActive(item.href));
  }

  const isFavorite = (href: string) => Boolean(favorites?.includes(href));

  /** Una pantalla suelta (Inicio y «Tu día a día»): ícono y nombre, o solo el ícono con la barra angosta. */
  const direct = (item: BuiltMenuItem) => {
    const Icon = item.icon;
    const active = isActive(item.href);
    return (
      <Link
        key={`daily-${item.href}`}
        href={item.href}
        onClick={onNavigate}
        aria-current={active ? "page" : undefined}
        aria-label={compact ? item.label : undefined}
        onMouseEnter={compact ? (event) => { if (!openFlyout) showTooltip(event, item.label); } : undefined}
        onMouseLeave={compact ? () => setTooltip(null) : undefined}
        className={`relative flex items-center text-[13.5px] transition-colors ${
          compact ? "h-10 w-full justify-center rounded-md" : "mx-2.5 min-h-9 gap-3 rounded-md px-2.5 py-1.5"
        } ${active ? "bg-[var(--side-active)] font-semibold text-white" : "font-medium text-white/85 hover:bg-[rgb(255_255_255/0.07)] hover:text-white"}`}
      >
        {active && <span className="absolute inset-y-1.5 left-0 w-[3px] rounded-r bg-[var(--side-indicator,#fff)]" />}
        <Icon size={17} strokeWidth={1.9} className="shrink-0 opacity-90" />
        {!compact && <span className={WRAP}>{item.label}</span>}
      </Link>
    );
  };

  return (
    <div
      className={`${poppins.className} relative flex h-full flex-col text-white`}
      style={{ background: SIDEBAR_BACKGROUND }}
    >
      <div className={`flex h-16 shrink-0 items-center ${compact ? "justify-center px-2" : tenantLogo ? "px-3.5 pt-1" : "px-5"}`}>
        {compact ? <CompactLogo tenantLogo={tenantLogo} tenantLogoDark={tenantLogoDark} tenantName={tenantName} /> : <Logo tenantLogo={tenantLogo} tenantLogoDark={tenantLogoDark} tenantName={tenantName} />}
      </div>

      {!compact && tenantName && (
        <div
          title="Empresa (tenant) resuelta a partir de tu cuenta"
          className="mx-5 mb-2 flex items-center gap-1.5 text-[12px] text-white/65"
        >
          <Building2 size={13} className="shrink-0" />
          <span className="truncate">{tenantName}</span>
        </div>
      )}

      <nav
        className={`min-h-0 flex-1 overflow-y-auto pb-2.5 [scrollbar-color:rgba(255,255,255,.2)_transparent] [scrollbar-width:thin] ${
          compact ? "space-y-1 px-2 pt-1" : ""
        }`}
        aria-label="Navegación principal"
        onScroll={() => { setTooltip(null); setFlyout(null); }}
      >
        {permissionsLoading ? (
          /* Esqueleto de carga fluido para evitar el parpadeo y los saltos visuales */
          <div className={`space-y-3 pt-2 ${compact ? "" : "px-5"}`}>
            {[1, 2, 3, 4].map((n) => (
              <div key={n} className="h-8 w-full animate-pulse rounded-lg bg-[rgb(255_255_255/0.15)]" />
            ))}
          </div>
        ) : (
          <>
          {home && <div className={compact ? "" : "pb-1"}>{direct(home)}</div>}
          {favorites && daily.length > 0 && (
            <div className={compact ? "space-y-1 border-b border-white/[0.12] pb-2" : "mb-2 border-b border-white/[0.12] pb-3"} data-menu="daily">
              {!compact && <p className="px-5 pb-1.5 pt-2 text-[12px] font-medium text-white/60">Tu día a día</p>}
              {daily.map(direct)}
            </div>
          )}
          {favorites && !compact && <p className="px-5 pb-1 pt-1 text-[12px] font-medium text-white/60">Todas las áreas</p>}
          {Object.entries(groupedItems).map(([superModule, groupItems]) => {
            const isCollapsed = isCollapsedGroup(superModule);
            const GroupIcon = groupIcons[superModule] ?? Layers;
            const hasActive = groupItems.some((item) => !item.soon && isActive(item.href));

            // Modo íconos: un ícono por grupo, los mismos que con la barra desplegada.
            // Al pulsarlo se abre al lado el panel con las pantallas de ese grupo.
            if (compact) {
              const open = openFlyout?.group === superModule;
              return (
                <button
                  key={superModule}
                  type="button"
                  data-group-icon
                  onClick={(event) => toggleFlyout(event, superModule)}
                  onMouseEnter={(event) => { if (!openFlyout) showTooltip(event, superModule); }}
                  onMouseLeave={() => setTooltip(null)}
                  onFocus={(event) => { if (!openFlyout) showTooltip(event, superModule); }}
                  onBlur={() => setTooltip(null)}
                  aria-label={superModule}
                  aria-haspopup="menu"
                  aria-expanded={open}
                  className={`relative flex h-10 w-full cursor-pointer items-center justify-center rounded-lg transition-colors ${
                    hasActive || open ? "bg-[var(--side-group-active)] text-white" : "text-white/85 hover:bg-[rgb(255_255_255/0.10)] hover:text-white"
                  }`}
                >
                  {hasActive && <span className="absolute inset-y-1.5 left-0 w-[3px] rounded-r bg-[var(--side-indicator,#fff)]" />}
                  <GroupIcon size={18} strokeWidth={2} />
                </button>
              );
            }

            return (
              <div key={superModule}>
                <button
                  onClick={() => toggleGroup(superModule)}
                  aria-expanded={!isCollapsed}
                  className={`flex w-full cursor-pointer items-center gap-3 px-5 py-2 text-left text-[13.5px] font-medium transition-colors hover:bg-[rgb(255_255_255/0.07)] hover:text-white ${
                    hasActive ? "text-white" : "text-white/85"
                  }`}
                >
                  <GroupIcon size={17} strokeWidth={1.9} className="shrink-0 opacity-90" />
                  <span className={WRAP}>{superModule}</span>
                  <ChevronRight
                    size={15}
                    className={`ml-auto shrink-0 transition-transform duration-200 ${isCollapsed ? "" : "rotate-90"}`}
                  />
                </button>

                {!isCollapsed && (
                  <div className="pb-1.5">
                    {groupItems.map((item) => {
                      if (item.soon) {
                        return (
                          <div
                            key={`soon-${item.label}`}
                            aria-disabled="true"
                            title="Próximamente"
                            className="flex cursor-default items-center gap-2 py-2 pl-[52px] pr-[18px] text-[13px] text-white/45"
                          >
                            <span className={WRAP}>{item.label}</span>
                            <Clock3 size={12} aria-label="Próximamente" className="ml-auto shrink-0" />
                          </div>
                        );
                      }

                      const { href, label, locked } = item;
                      const active = isActive(href);

                      const starred = isFavorite(href);

                      return (
                        <div key={href} className="group/item relative">
                        <Link
                          href={locked ? "#" : href}
                          target={item.target}
                          rel={item.target === "_blank" ? "noopener noreferrer" : undefined}
                          onClick={(e) => {
                            if (locked) {
                              e.preventDefault();
                              setUpgradeModalModule(label);
                            } else {
                              onNavigate();
                            }
                          }}
                          aria-current={active ? "page" : undefined}
                          className={`relative flex items-center gap-2 py-[7px] pl-[49px] text-[13px] transition-colors ${onToggleFavorite ? "pr-10" : "pr-[18px]"} ${
                            active
                              ? "bg-[var(--side-active)] font-semibold text-white"
                              : locked
                              ? "text-white/60 hover:text-white"
                              : "text-white/80 hover:text-white"
                          }`}
                        >
                          {active && <span className="absolute inset-y-0 left-0 w-1 bg-[var(--side-indicator,#fff)]" />}
                          <span className={WRAP}>{label}</span>

                          {item.badge && !locked && (
                            <span className="ml-auto flex shrink-0 items-center rounded-full bg-white/20 px-1.5 py-0.5 text-[10px] font-semibold text-white">
                              {item.badge}
                            </span>
                          )}

                          {locked && (
                            <span className="ml-auto flex shrink-0 items-center gap-1 rounded-[5px] bg-[rgb(255_255_255/0.15)] px-1.5 text-[10px] font-semibold leading-[18px] text-white">
                              <Lock size={10} />
                              {item.lockReason === "off" ? "Apagado" : "Plan"}
                            </span>
                          )}
                        </Link>
                        {onToggleFavorite && !locked && (
                          <button
                            type="button"
                            onClick={() => onToggleFavorite(href)}
                            aria-pressed={starred}
                            aria-label={starred ? `Quitar ${label} de Tu día a día` : `Agregar ${label} a Tu día a día`}
                            title={starred ? "Quitar de Tu día a día" : "Agregar a Tu día a día"}
                            className={`absolute right-2 top-1/2 grid h-7 w-7 -translate-y-1/2 cursor-pointer place-items-center rounded text-white/70 transition-opacity hover:text-white focus-visible:opacity-100 ${starred ? "opacity-90" : "opacity-0 group-hover/item:opacity-100 max-md:opacity-60"}`}
                          >
                            <Star size={14} fill={starred ? "currentColor" : "none"} />
                          </button>
                        )}
                        </div>
                      );
                    })}
                  </div>
                )}
              </div>
            );
          })}
          </>
        )}

        {!permissionsLoading && items.length === 0 && (
          <p className="px-5 py-2 text-sm text-white/70">No hay módulos disponibles.</p>
        )}
      </nav>

      {openFlyout && typeof document !== "undefined" && createPortal(
        <div
          ref={flyoutPanel}
          role="menu"
          aria-label={openFlyout.group}
          className={`${poppins.className} fixed z-50 flex max-h-[80vh] w-[236px] flex-col overflow-hidden rounded-lg text-white shadow-[0_14px_34px_rgba(8,25,55,.35)]`}
          style={{ left: openFlyout.left, top: openFlyout.top, bottom: openFlyout.bottom, background: "var(--side-flyout)" }}
        >
          <div className="px-4 pb-1.5 pt-3 text-[12px] font-semibold text-white/60">{openFlyout.group}</div>
          <div className="min-h-0 flex-1 overflow-y-auto pb-1.5 [scrollbar-color:rgba(255,255,255,.2)_transparent] [scrollbar-width:thin]">
            {(groupedItems[openFlyout.group] ?? []).map((item) => {
              if (item.soon) {
                return (
                  <div
                    key={`soon-${item.label}`}
                    aria-disabled="true"
                    title="Próximamente"
                    className="flex cursor-default items-center gap-2 px-4 py-2 text-[12.8px] text-white/45"
                  >
                    <span className={WRAP}>{item.label}</span>
                    <Clock3 size={12} aria-label="Próximamente" className="ml-auto shrink-0" />
                  </div>
                );
              }

              const { href, label, locked } = item;
              const active = isActive(href);

              return (
                <Link
                  key={href}
                  href={locked ? "#" : href}
                  role="menuitem"
                  target={item.target}
                  rel={item.target === "_blank" ? "noopener noreferrer" : undefined}
                  onClick={(e) => {
                    setFlyout(null);
                    if (locked) {
                      e.preventDefault();
                      setUpgradeModalModule(label);
                    } else {
                      onNavigate();
                    }
                  }}
                  aria-current={active ? "page" : undefined}
                  className={`relative flex items-center gap-2 px-4 py-2 text-[12.8px] transition-colors ${
                    active
                      ? "bg-[var(--side-active)] font-semibold text-white"
                      : locked
                      ? "text-white/60 hover:bg-[rgb(255_255_255/0.07)] hover:text-white"
                      : "text-white/85 hover:bg-[rgb(255_255_255/0.07)] hover:text-white"
                  }`}
                >
                  {active && <span className="absolute inset-y-0 left-0 w-1 bg-[var(--side-indicator,#fff)]" />}
                  <span className={WRAP}>{label}</span>
                  {locked && (
                    <span className="ml-auto flex shrink-0 items-center gap-1 rounded-[5px] bg-[rgb(255_255_255/0.15)] px-1.5 text-[10px] font-semibold leading-[18px] text-white">
                      <Lock size={10} />
                      {item.lockReason === "off" ? "Apagado" : "Plan"}
                    </span>
                  )}
                </Link>
              );
            })}
          </div>
        </div>,
        document.body,
      )}

      {compact && tooltip && !openFlyout && typeof document !== "undefined" && createPortal(
        <span
          className="pointer-events-none fixed z-50 -translate-y-1/2 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-xs font-medium shadow-lg"
          style={{ top: tooltip.top, left: tooltip.left, backgroundColor: "var(--app-tooltip)", color: "var(--app-tooltip-text)" }}
        >
          <span className="absolute right-full top-1/2 -translate-y-1/2 border-[5px] border-transparent" style={{ borderRightColor: "var(--app-tooltip)" }} />
          {tooltip.label}
        </span>,
        document.body,
      )}

      {upgradeModalModule && typeof document !== "undefined" && createPortal(
        <div
          role="dialog" aria-modal="true" aria-label="Módulo no disponible en tu plan"
          onClick={(event) => { if (event.target === event.currentTarget) setUpgradeModalModule(null); }}
          className={`${poppins.className} fixed inset-0 z-[200] flex items-center justify-center bg-[rgb(8_25_55/0.45)] p-4`}
        >
          <div className="app-surface app-text proto-pop-in relative w-full max-w-md space-y-5 rounded-2xl border border-[color:var(--app-border)] p-6 shadow-[0_20px_50px_rgba(8,25,55,0.28)]">
            <button
              type="button"
              aria-label="Cerrar"
              onClick={() => setUpgradeModalModule(null)}
              className="app-muted absolute right-4 top-4 cursor-pointer rounded-full p-1.5 hover:bg-[var(--app-surface-muted)] hover:text-[var(--app-text)]"
            >
              <X size={18} />
            </button>

            <div className="flex h-12 w-12 items-center justify-center rounded-2xl bg-[var(--p-brand-soft)] text-[color:var(--p-brand)]">
              <Lock size={22} />
            </div>

            <div className="space-y-1.5">
              <h3 className="text-lg font-semibold">Módulo no disponible en tu plan</h3>
              <p className="app-muted text-[13px] leading-relaxed">
                El acceso a <strong className="app-text">{upgradeModalModule}</strong> requiere un plan superior o activar este módulo en la suscripción de tu empresa.
              </p>
            </div>

            <div className="flex gap-3 pt-1">
              <button
                type="button"
                onClick={() => setUpgradeModalModule(null)}
                className="flex-1 cursor-pointer rounded-md border border-[color:var(--app-border)] bg-[var(--app-surface)] py-2.5 text-[13px] font-medium text-[color:var(--app-text)] hover:border-[color:var(--p-accent)] hover:bg-[var(--app-surface-muted)]"
              >
                Entendido
              </button>
              <a
                href={plansUrl}
                target="_blank"
                rel="noopener noreferrer"
                onClick={() => setUpgradeModalModule(null)}
                className="flex-1 rounded-md bg-[var(--p-accent)] py-2.5 text-center text-[13px] font-semibold text-[#fff] hover:bg-[var(--p-accent-hover)]"
              >
                Ver planes
              </a>
            </div>
          </div>
        </div>,
        document.body,
      )}

      <div className={`shrink-0 border-t border-white/[0.12] ${compact ? "p-2" : "pb-2.5 pt-1"}`}>
        <Link
          href={helpHref}
          onClick={onNavigate}
          aria-label={compact ? "Manual y autoayuda" : undefined}
          aria-current={isActive(helpHref) ? "page" : undefined}
          className={`group relative flex w-full items-center text-[13.5px] font-medium transition-colors hover:text-white ${
            compact ? "h-10 justify-center rounded-lg" : "gap-3 px-5 py-2"
          } ${
            isActive(helpHref)
              ? "bg-[var(--side-active)] text-white"
              : "text-white/85 hover:bg-[rgb(255_255_255/0.07)]"
          }`}
        >
          {isActive(helpHref) && !compact && <span className="absolute inset-y-0 left-0 w-1 bg-[var(--side-indicator,#fff)]" />}
          <BookOpen size={18} className="shrink-0 opacity-90" />
          {!compact && "Manual y autoayuda"}
          {compact && (
            <span className="invisible pointer-events-none absolute left-full top-1/2 z-50 ml-3 -translate-x-2 -translate-y-1/2 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-xs font-medium opacity-0 shadow-lg transition-all duration-150 group-hover:visible group-hover:translate-x-0 group-hover:opacity-100" style={{ backgroundColor: "var(--app-tooltip)", color: "var(--app-tooltip-text)" }}>
              <span className="absolute right-full top-1/2 -translate-y-1/2 border-[5px] border-transparent" style={{ borderRightColor: "var(--app-tooltip)" }} />
              Manual y autoayuda
            </span>
          )}
        </Link>
        <button
          onClick={onLogout}
          disabled={loggingOut}
          aria-label={compact ? "Salir" : undefined}
          className={`group relative flex w-full cursor-pointer items-center text-[13.5px] font-medium text-white/85 transition-colors hover:bg-[rgb(255_255_255/0.07)] hover:text-white disabled:opacity-60 ${
            compact ? "h-10 justify-center rounded-lg" : "gap-3 px-5 py-2"
          }`}
        >
          <LogOut size={18} className="shrink-0 opacity-90" />
          {!compact && (loggingOut ? "Saliendo..." : "Salir")}
          {compact && (
            <span className="invisible pointer-events-none absolute left-full top-1/2 z-50 ml-3 -translate-x-2 -translate-y-1/2 whitespace-nowrap rounded-lg px-2.5 py-1.5 text-xs font-medium opacity-0 shadow-lg transition-all duration-150 group-hover:visible group-hover:translate-x-0 group-hover:opacity-100" style={{ backgroundColor: "var(--app-tooltip)", color: "var(--app-tooltip-text)" }}>
              <span className="absolute right-full top-1/2 -translate-y-1/2 border-[5px] border-transparent" style={{ borderRightColor: "var(--app-tooltip)" }} />
              Salir
            </span>
          )}
        </button>

        {!compact && (Boolean(tenantLogo) || tenantCustomized) && (
          <div className="mx-3.5 mt-2 flex items-center justify-center gap-1.5 rounded-lg bg-black/[0.16] px-2.5 py-1.5 text-[10.5px] text-white/70">
            <span>Powered by</span>
            <strong className="font-semibold tracking-wide text-white/90">GsCreativas</strong>
          </div>
        )}
      </div>
    </div>
  );
}

function CompactLogo({ tenantLogo, tenantLogoDark, tenantName }: { tenantLogo?: string | null; tenantLogoDark?: string | null; tenantName?: string }) {
  if (tenantLogoDark) {
    return (
      <div className="grid h-9 w-9 place-items-center overflow-hidden">
        {/* eslint-disable-next-line @next/next/no-img-element -- data URL del logo limpio de la empresa. */}
        <img src={tenantLogoDark} alt={tenantName ? `Logo de ${tenantName}` : "Logo de la empresa"} className="max-h-8 max-w-9 object-contain" />
      </div>
    );
  }
  if (tenantLogo) {
    return (
      <div className="grid h-9 w-9 place-items-center overflow-hidden rounded-lg bg-[#fff] p-1 shadow-sm">
        {/* eslint-disable-next-line @next/next/no-img-element -- data URL del logo limpio de la empresa. */}
        <img src={tenantLogo} alt={tenantName ? `Logo de ${tenantName}` : "Logo de la empresa"} className="max-h-7 max-w-7 object-contain" />
      </div>
    );
  }
  return (
    <div className="relative h-9 w-9 overflow-hidden">
      <Image src="/brand/intelectaerp-icono.png" unoptimized alt="IntelectaERP" fill priority sizes="36px" className="object-contain" />
    </div>
  );
}
