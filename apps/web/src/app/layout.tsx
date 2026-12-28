import type { Metadata } from "next";
import { Geist, Geist_Mono } from "next/font/google";
import "./globals.css";
import { fontVariables } from "@/lib/fonts";
import { ErrorReporter } from "@/components/errors/ErrorReporter";
import { siteOrigin } from "@/lib/site-origin";

const geistSans = Geist({
  variable: "--font-geist-sans",
  subsets: ["latin"],
});

const geistMono = Geist_Mono({
  variable: "--font-geist-mono",
  subsets: ["latin"],
});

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
      <body className="min-h-full flex flex-col">
        <script dangerouslySetInnerHTML={{ __html: THEME_BOOT }} />
        <ErrorReporter />
        {children}
      </body>
    </html>
  );
}