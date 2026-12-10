import type { MetadataRoute } from "next";

// Permite instalar el sistema en el teléfono ("Agregar a pantalla de inicio"). Abre en /campo: al técnico
// le muestra su app de campo a pantalla completa, sin el ERP alrededor (AppShell + FieldAppFrame); quien
// supervisa (aprueba órdenes) entra a su panel, y la vista «App del técnico» con «Ver como» sigue en Operaciones.
export default function manifest(): MetadataRoute.Manifest {
  return {
    name: "IntelectaERP",
    short_name: "IntelectaERP",
    description: "App del técnico: visitas del día, checklist y evidencias.",
    // id fijo: la app ya instalada en los teléfonos se reconoce como la misma aunque cambie start_url.
    id: "/campo",
    start_url: "/campo",
    scope: "/",
    display: "standalone",
    orientation: "portrait",
    background_color: "#ffffff",
    theme_color: "#1B8FC9",
    icons: [
      { src: "/brand/intelectaerp-app-192.png", sizes: "192x192", type: "image/png" },
      { src: "/brand/intelectaerp-app-512.png", sizes: "512x512", type: "image/png" },
    ],
  };
}
