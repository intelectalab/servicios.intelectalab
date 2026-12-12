import { Inter, Nunito_Sans, Poppins, Source_Sans_3 } from "next/font/google";

/*
 * Tipografías del sistema. next/font las descarga al compilar y las sirve desde el propio sistema:
 * el navegador no llama a Google. Cada una deja su variable (--font-…) en <html>; la que elige la
 * empresa (Configuración → Apariencia) se pone en --app-font y la toma la clase `app-font`.
 * Solo se descarga la que se usa (las demás no se precargan).
 */
const poppinsFont = Poppins({ subsets: ["latin"], weight: ["400", "500", "600", "700"], display: "swap", variable: "--font-poppins" });
const interFont = Inter({ subsets: ["latin"], display: "swap", variable: "--font-inter", preload: false });
const sourceSansFont = Source_Sans_3({ subsets: ["latin"], display: "swap", variable: "--font-source-sans", preload: false });
const nunitoSansFont = Nunito_Sans({ subsets: ["latin"], display: "swap", variable: "--font-nunito-sans", preload: false });

/** Las variables de todas, para <html>. */
export const fontVariables = [poppinsFont.variable, interFont.variable, sourceSansFont.variable, nunitoSansFont.variable].join(" ");

/**
 * Tipografía del prototipo (Poppins) o la que eligió la empresa. Se mantiene el nombre `poppins`
 * porque así la usan todas las pantallas (`poppins.className`).
 */
export const poppins = { className: "app-font" } as const;
