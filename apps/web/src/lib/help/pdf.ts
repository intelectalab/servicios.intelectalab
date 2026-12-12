import { DEFAULT_PRIMARY, documentColors, hexToRgb, loadBranding, readableOnWhite, textOn, tint, type Branding } from "@/lib/branding";
import { plain } from "@/lib/document-pdf";
import { HELP_ROLE_LABELS, type HelpSection } from "./types";

type Rgb = [number, number, number];

const INK: Rgb = [29, 29, 27];
const MUTED: Rgb = [105, 115, 130];
const LINE: Rgb = [215, 220, 228];

const W = 210;
const H = 297;
const MARGIN = 16;
const BODY = W - MARGIN * 2;
const BOTTOM = H - 18;

export type HelpPdfOptions = {
  /** Secciones que entran (las de los módulos de la empresa). */
  sections: HelpSection[];
  /** "tenant": con la marca de la empresa; "platform": la consola, con la marca del sistema. */
  brand: "tenant" | "platform";
  /** Nombre de la empresa si no hay marca guardada. */
  companyName?: string;
  /** Texto que va en cada tema bajo su título: módulo fuera del plan, etc. */
  notes?: Record<string, string>;
};

/**
 * Manual de uso en PDF: portada con la marca, índice y, por módulo, cada pantalla con sus cuatro
 * bloques (qué haces, acciones, pasos y dudas). Se arma en el navegador con jsPDF.
 */
export async function downloadHelpPdf(options: HelpPdfOptions): Promise<void> {
  const [{ jsPDF }, branding] = await Promise.all([
    import("jspdf"),
    options.brand === "tenant" ? loadBranding() : Promise.resolve<Branding | null>(null),
  ]);
  const companyName = options.brand === "platform" ? "IntelectaERP" : branding?.trade_name || branding?.name || options.companyName || "Empresa";
  const primaryHex = branding ? documentColors(branding).primary : DEFAULT_PRIMARY;
  const PRIMARY = hexToRgb(primaryHex);
  const ACCENT = readableOnWhite(primaryHex);
  const ON_PRIMARY = textOn(primaryHex);
  const SOFT = tint(primaryHex, 0.08);
  const title = options.brand === "platform" ? "Manual de la consola de plataforma" : "Manual de uso del sistema";
  const generated = new Date().toLocaleDateString("es-PE", { day: "2-digit", month: "long", year: "numeric" });

  const doc = new jsPDF({ unit: "mm", format: "a4", orientation: "portrait" });
  doc.setProperties({ title: plain(`${title} - ${companyName}`), subject: "Manual de uso", author: plain(companyName), creator: plain(companyName) });

  let y = MARGIN;
  const newPage = () => {
    doc.addPage();
    y = MARGIN + 4;
  };
  const ensure = (height: number) => {
    if (y + height > BOTTOM) newPage();
  };
  const write = (text: string, size: number, opts: { bold?: boolean; color?: Rgb; indent?: number; gap?: number; width?: number } = {}) => {
    doc.setFont("helvetica", opts.bold ? "bold" : "normal");
    doc.setFontSize(size);
    doc.setTextColor(...(opts.color ?? INK));
    const lines = doc.splitTextToSize(plain(text), opts.width ?? BODY - (opts.indent ?? 0)) as string[];
    const lineHeight = size * 0.42;
    for (const line of lines) {
      ensure(lineHeight);
      doc.text(line, MARGIN + (opts.indent ?? 0), y + lineHeight * 0.8);
      y += lineHeight;
    }
    y += opts.gap ?? 1.2;
  };

  // ---- Portada
  doc.setFillColor(...PRIMARY);
  doc.rect(0, 0, W, 8, "F");
  y = 60;
  if (branding?.logo && branding.logo_width && branding.logo_height) {
    const ratio = branding.logo_width / branding.logo_height;
    const width = Math.min(70, 26 * ratio);
    const height = width / ratio;
    doc.addImage(branding.logo, "PNG", MARGIN, y, width, height, undefined, "FAST");
    y += height + 10;
  } else {
    const initials = companyName.split(/\s+/).filter(Boolean).slice(0, 2).map((word) => word[0]).join("").toUpperCase();
    doc.setFillColor(...PRIMARY);
    doc.roundedRect(MARGIN, y, 24, 24, 3, 3, "F");
    doc.setTextColor(...ON_PRIMARY);
    doc.setFont("helvetica", "bold");
    doc.setFontSize(16);
    doc.text(plain(initials), MARGIN + 12, y + 15, { align: "center" });
    y += 34;
  }
  write(companyName, 13, { bold: true, color: MUTED, gap: 4 });
  write(title, 26, { bold: true, color: ACCENT, gap: 4 });
  write("Qué haces en cada pantalla, sus botones, los pasos más comunes y las dudas frecuentes.", 11.5, { color: INK, gap: 10 });
  write(`Generado el ${generated}`, 10, { color: MUTED });
  write(`${options.sections.length} módulos · ${options.sections.reduce((n, s) => n + s.topics.length, 0)} pantallas`, 10, { color: MUTED });

  // ---- Índice
  newPage();
  write("Contenido", 18, { bold: true, color: ACCENT, gap: 4 });
  for (const section of options.sections) {
    ensure(10);
    write(section.title, 12, { bold: true, gap: 0.6 });
    write(section.topics.map((topic) => topic.title).join(" · "), 9.5, { color: MUTED, gap: 3 });
  }

  // ---- Módulos y temas
  for (const section of options.sections) {
    newPage();
    doc.setFillColor(...PRIMARY);
    doc.roundedRect(MARGIN, y, BODY, 13, 2, 2, "F");
    doc.setTextColor(...ON_PRIMARY);
    doc.setFont("helvetica", "bold");
    doc.setFontSize(14);
    doc.text(plain(section.title), MARGIN + 5, y + 8.6);
    y += 17;
    write(section.summary, 10, { color: MUTED, gap: 5 });

    for (const topic of section.topics) {
      ensure(30);
      write(topic.title, 13.5, { bold: true, color: ACCENT, gap: 0.8 });
      const meta = [
        `Aplica a: ${topic.roles.map((role) => HELP_ROLE_LABELS[role]).join(", ")}`,
        `Menú: ${section.title} -> ${topic.title}`,
      ];
      write(meta.join("   ·   "), 8.8, { color: MUTED, gap: 1 });
      const note = options.notes?.[topic.id];
      if (note) write(note, 8.8, { color: MUTED, gap: 1 });
      y += 1;

      // ¿Qué estás haciendo?
      doc.setFont("helvetica", "normal");
      doc.setFontSize(10);
      const whatLines = doc.splitTextToSize(plain(topic.what), BODY - 8) as string[];
      const boxHeight = whatLines.length * 4.2 + 9;
      ensure(boxHeight + 2);
      doc.setFillColor(...SOFT);
      doc.roundedRect(MARGIN, y, BODY, boxHeight, 1.6, 1.6, "F");
      doc.setFont("helvetica", "bold");
      doc.setFontSize(9.5);
      doc.setTextColor(...ACCENT);
      doc.text(plain(`¿Qué estás haciendo en ${topic.title}?`), MARGIN + 4, y + 5.2);
      doc.setFont("helvetica", "normal");
      doc.setFontSize(10);
      doc.setTextColor(...INK);
      whatLines.forEach((line, index) => doc.text(line, MARGIN + 4, y + 10 + index * 4.2));
      y += boxHeight + 3;

      if (topic.actions.length) {
        ensure(12);
        write("ACCIONES CLAVE Y BOTONES", 8.5, { bold: true, color: MUTED, gap: 1.2 });
        for (const action of topic.actions) {
          ensure(9);
          write(action.label, 10, { bold: true, indent: 3, gap: 0.3 });
          write(action.text, 9.5, { indent: 3, gap: 1.6 });
        }
      }

      if (topic.steps.length) {
        ensure(12);
        write("GUÍA OPERATIVA PASO A PASO", 8.5, { bold: true, color: MUTED, gap: 1.2 });
        topic.steps.forEach((step, index) => {
          ensure(6);
          doc.setFillColor(...PRIMARY);
          doc.circle(MARGIN + 5, y + 2.2, 2.3, "F");
          doc.setTextColor(...ON_PRIMARY);
          doc.setFont("helvetica", "bold");
          doc.setFontSize(8);
          doc.text(String(index + 1), MARGIN + 5, y + 3.1, { align: "center" });
          write(step, 9.8, { indent: 10, gap: 1.6 });
        });
      }

      if (topic.faqs?.length) {
        ensure(12);
        write("DUDAS FRECUENTES DE ESTA PANTALLA", 8.5, { bold: true, color: MUTED, gap: 1.2 });
        for (const faq of topic.faqs) {
          ensure(9);
          write(faq.q, 10, { bold: true, indent: 3, gap: 0.3 });
          write(faq.a, 9.5, { indent: 3, gap: 1.8 });
        }
      }

      ensure(6);
      doc.setDrawColor(...LINE);
      doc.line(MARGIN, y + 1.5, W - MARGIN, y + 1.5);
      y += 6;
    }
  }

  // ---- Pie con número de página (la portada sin pie)
  const pages = doc.getNumberOfPages();
  for (let page = 2; page <= pages; page++) {
    doc.setPage(page);
    doc.setFont("helvetica", "normal");
    doc.setFontSize(8);
    doc.setTextColor(...MUTED);
    doc.setDrawColor(...LINE);
    doc.line(MARGIN, H - 12, W - MARGIN, H - 12);
    doc.text(plain(`${companyName} · ${title}`), MARGIN, H - 8);
    doc.text(`Página ${page} de ${pages}`, W - MARGIN, H - 8, { align: "right" });
  }

  const slug = companyName.normalize("NFD").replace(/[̀-ͯ]/g, "").replace(/[^A-Za-z0-9]+/g, "-").replace(/^-|-$/g, "").toLowerCase();
  doc.save(`manual-${slug || "sistema"}_${new Date().toLocaleDateString("en-CA")}.pdf`);
}
