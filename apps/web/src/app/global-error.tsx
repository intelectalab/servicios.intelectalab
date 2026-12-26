"use client";

import { useEffect } from "react";
import "./globals.css";
import { ScreenError } from "@/components/errors/ScreenError";

/** Falla en la base de todo el sitio: esta página reemplaza al documento, así que pone el tema por su cuenta. */
export default function GlobalError({ error, retry }: { error: unknown; retry: () => void }) {
  useEffect(() => {
    const saved = window.localStorage.getItem("theme") ?? window.localStorage.getItem("erp.company-theme");
    document.documentElement.dataset.theme = saved === "dark" || saved === "light" ? saved : window.matchMedia("(prefers-color-scheme: dark)").matches ? "dark" : "light";
  }, []);

  return (
    <html lang="es" className="h-full" suppressHydrationWarning>
      <body className="flex min-h-full flex-col">
        <title>IntelectaERP</title>
        <ScreenError error={error} retry={retry} />
      </body>
    </html>
  );
}
