import { NextResponse } from "next/server";

/**
 * Manifiesto PWA para el Portal del Cliente instalable en el celular.
 * HU-POR-PWA (meta 04/12)
 */
export async function GET() {
  const manifest = {
    name: "Portal del Cliente",
    short_name: "Portal Clientes",
    description: "Portal de autoservicio: consulta de servicios contratados, cotizaciones, proyectos y comprobantes.",
    start_url: "/portal",
    scope: "/portal",
    display: "standalone",
    orientation: "portrait",
    background_color: "#ffffff",
    theme_color: "#1B8FC9",
    lang: "es-PE",
    icons: [
      {
        src: "/brand/intelectaerp-app-192.png",
        sizes: "192x192",
        type: "image/png",
        purpose: "any maskable",
      },
      {
        src: "/brand/intelectaerp-app-512.png",
        sizes: "512x512",
        type: "image/png",
        purpose: "any maskable",
      },
    ],
  };

  return NextResponse.json(manifest, {
    headers: {
      "Content-Type": "application/manifest+json; charset=utf-8",
      "Cache-Control": "public, max-age=3600, stale-while-revalidate=86400",
    },
  });
}
