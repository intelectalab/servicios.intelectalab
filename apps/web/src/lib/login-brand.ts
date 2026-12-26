"use client";

import { useEffect, useState } from "react";

/** Lo público de la marca de una empresa para su pantalla de ingreso (/e/{nombre-corto}). */
export type LoginBrand = {
  slug: string;
  /** Dirección propia de la empresa, si ya abre (las marcas en caché de antes no la traen). */
  url?: string | null;
  name: string;
  /** Logo limpio como data URL PNG, o null. */
  logo: string | null;
  logo_width: number | null;
  logo_height: number | null;
  primary_color: string;
  welcome: string | null;
  /** Apariencia (las marcas guardadas en caché antes de esta versión pueden no traerla). */
  logo_dark?: string | null;
  favicon?: string | null;
  accent_color?: string | null;
  font?: string | null;
  default_theme?: "system" | "light" | "dark";
  title?: string | null;
  highlight?: string | null;
  background?: "lines" | "grid" | "dots" | "waves" | "plain" | "image";
  background_image?: string | null;
  panel_side?: "left" | "right";
  /** Tarjetas informativas del panel (hasta 3). */
  cards?: import("@/lib/login-cards").LoginCard[];
  /** Aviso temporal (la API lo quita al llegar su fecha de fin). */
  notice?: string | null;
  notice_until?: string | null;
};

export { loginPath, logoutPath, rememberLoginCompany, withCompany } from "@/lib/login-company";

/**
 * Marca de la empresa por su enlace. Si el servidor web ya la consultó (`initial`, aunque sea null),
 * la pantalla sale con ella sin espera; igual se vuelve a pedir aquí, porque la del servidor puede
 * tener hasta un minuto (así un logo o una bienvenida recién guardados se ven al abrir el enlace).
 * Sin consulta previa, `ready` es false hasta que responda. Sin enlace válido queda `brand: null`
 * y la pantalla es la de ingreso general.
 */
export function useLoginBrand(slug: string | null | undefined, initial?: LoginBrand | null) {
  const prefetched = initial !== undefined;
  const [state, setState] = useState<{ slug: string | null; brand: LoginBrand | null }>({ slug: null, brand: null });

  useEffect(() => {
    if (!slug) return;
    let cancelled = false;
    const base = process.env.NEXT_PUBLIC_API_URL ?? "";
    fetch(`${base}/v1/public/login-brand/${encodeURIComponent(slug)}`, { headers: { Accept: "application/json" }, cache: "no-store" })
      .then((res) => (res.ok ? (res.json() as Promise<LoginBrand>) : res.status === 404 ? null : undefined))
      .catch(() => undefined)
      .then((brand) => {
        // Sin respuesta (red caída, límite de consultas): se queda lo que trajo el servidor.
        if (cancelled || (brand === undefined && prefetched)) return;
        setState({ slug, brand: brand ?? null });
      });
    return () => { cancelled = true; };
  }, [slug, prefetched]);

  const fresh = Boolean(slug) && state.slug === slug;
  if (prefetched) return { brand: fresh ? state.brand : initial ?? null, ready: true };
  return { brand: fresh ? state.brand : null, ready: !slug || fresh };
}
