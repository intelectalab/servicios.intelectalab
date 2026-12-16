import type { Metadata } from "next";
import { Geist, Geist_Mono } from "next/font/google";
import "./globals.css";
import { fontVariables } from "@/lib/fonts";

const geistSans = Geist({
  variable: "--font-geist-sans",
  subsets: ["latin"],
});

const geistMono = Geist_Mono({
  variable: "--font-geist-mono",
  subsets: ["latin"],
});

// Dirección pública del sitio, para que las vistas previas al compartir un enlace (imágenes de
// Open Graph) no apunten a localhost: la de la página pública o, con un solo dominio, la de la API.
function siteOrigin(): URL | undefined {
  for (const value of [process.env.SITE_URL, process.env.NEXT_PUBLIC_API_URL]) {
    try {
      if (value && /^https?:\/\//.test(value)) return new URL(new URL(value).origin);
    } catch {
      // Valor mal escrito: se prueba el siguiente.
    }
  }
  return undefined;
}

export const metadata: Metadata = {
  metadataBase: siteOrigin(),
  description: "IntelectaERP",
  icons: {
    icon: "/brand/intelectaerp-icono.png",
  },
};

// El tema (claro u oscuro) se aplica antes de pintar en todo el sitio, incluida la página pública (/):
// el que eligió la persona; si no eligió, el que fijó su empresa (Apariencia); si tampoco, el del equipo.
const THEME_BOOT = `(function(){try{if(!document.title)document.title="IntelectaERP";var t=localStorage.getItem("theme");if(t!=="dark"&&t!=="light")t=localStorage.getItem("erp.company-theme");if(t!=="dark"&&t!=="light")t=matchMedia("(prefers-color-scheme: dark)").matches?"dark":"light";document.documentElement.dataset.theme=t;if(t==="dark")document.documentElement.classList.add("dark");else document.documentElement.classList.remove("dark");document.documentElement.classList.add("ms-ok")}catch(e){}})()`;

export default function RootLayout({
  children,
}: Readonly<{
  children: React.ReactNode;
}>) {
  return (
    <html
      lang="es"
      className={`${geistSans.variable} ${geistMono.variable} ${fontVariables} h-full antialiased ms-ok`}
      suppressHydrationWarning
    >
      <head>
        {/* Las tipografías del sistema vienen incluidas (lib/fonts.ts); la landing carga las suyas en landing.css. Quedan los íconos de la landing. */}
        <link rel="preconnect" href="https://fonts.googleapis.com" />
        <link rel="preconnect" href="https://fonts.gstatic.com" crossOrigin="anonymous" />
        <link
          rel="stylesheet"
          href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,300..500,0..1,0..1&display=swap"
        />
      </head>
      <body className="min-h-full flex flex-col">
        <script dangerouslySetInnerHTML={{ __html: THEME_BOOT }} />
        {children}
      </body>
    </html>
  );
}