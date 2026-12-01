/**
 * Constancia en PDF de una hoja del Libro de Reclamaciones (copia para el consumidor y para la
 * consola): la hoja completa tal como se registró y, si ya hay, la respuesta del proveedor.
 */
export interface ComplaintSheet {
  code: string;
  number: number;
  created_at: string;
  due_date: string;
  provider: { name: string; ruc: string; address: string };
  consumer: { name: string; document: string; email: string; phone: string; address: string | null; guardian: string | null };
  item: { type: string; amount: number | null; description: string | null };
  kind: "RECLAMO" | "QUEJA";
  kind_label: string;
  detail: string;
  request: string;
  status: "PENDING" | "ANSWERED";
  response: string | null;
  responded_at: string | null;
}

const lima = (iso: string, withTime = true) =>
  new Intl.DateTimeFormat("es-PE", { timeZone: "America/Lima", day: "2-digit", month: "2-digit", year: "numeric", ...(withTime ? { hour: "2-digit", minute: "2-digit" } : {}) }).format(new Date(iso));

export async function downloadComplaintPdf(sheet: ComplaintSheet) {
  const { jsPDF } = await import("jspdf");
  const autoTable = (await import("jspdf-autotable")).default;
  const doc = new jsPDF({ unit: "pt", format: "a4" });
  const W = doc.internal.pageSize.getWidth();
  const M = 42;

  doc.setFillColor(27, 143, 201);
  doc.rect(0, 0, W, 6, "F");
  doc.setFont("helvetica", "bold");
  doc.setFontSize(16);
  doc.text("Libro de Reclamaciones Virtual", M, 44);
  doc.setFont("helvetica", "normal");
  doc.setFontSize(9.5);
  doc.setTextColor(90);
  doc.text("Conforme al Código de Protección y Defensa del Consumidor, Ley N° 29571.", M, 60);
  doc.setTextColor(0);

  const section = (title: string, rows: [string, string][]) => {
    autoTable(doc, {
      startY: ((doc as unknown as { lastAutoTable?: { finalY: number } }).lastAutoTable?.finalY ?? 70) + 14,
      head: [[{ content: title, colSpan: 2 }]],
      body: rows.filter(([, v]) => v !== ""),
      theme: "grid",
      margin: { left: M, right: M },
      styles: { fontSize: 9.5, cellPadding: 5, overflow: "linebreak", valign: "top" },
      headStyles: { fillColor: [244, 248, 251], textColor: [22, 121, 171], fontStyle: "bold" },
      columnStyles: { 0: { cellWidth: 150, fontStyle: "bold", textColor: [70, 70, 70] } },
    });
  };

  section("Hoja de reclamación", [
    ["Hoja N°", sheet.code],
    ["Fecha de registro", lima(sheet.created_at)],
    ["Proveedor", `${sheet.provider.name} · RUC ${sheet.provider.ruc}`],
    ["Dirección del proveedor", sheet.provider.address],
    ["Plazo de respuesta", `Hasta el ${lima(sheet.due_date + "T12:00:00-05:00", false)} (15 días hábiles)`],
  ]);
  section("1. Identificación del consumidor", [
    ["Nombres y apellidos", sheet.consumer.name],
    ["Documento", sheet.consumer.document],
    ["Correo electrónico", sheet.consumer.email],
    ["Teléfono", sheet.consumer.phone],
    ["Domicilio", sheet.consumer.address ?? ""],
    ["Padre, madre o apoderado", sheet.consumer.guardian ?? ""],
  ]);
  section("2. Identificación del bien contratado", [
    ["Producto o servicio", sheet.item.type],
    ["Monto reclamado", sheet.item.amount !== null ? `S/ ${sheet.item.amount.toFixed(2)}` : ""],
    ["Descripción", sheet.item.description ?? ""],
  ]);
  section("3. Detalle de la reclamación", [
    ["Tipo", `${sheet.kind_label} (${sheet.kind === "RECLAMO" ? "disconformidad con el producto o servicio" : "malestar con la atención recibida"})`],
    ["Detalle", sheet.detail],
    ["Pedido del consumidor", sheet.request],
  ]);
  section("4. Observaciones y acciones adoptadas por el proveedor", [
    ["Estado", sheet.status === "ANSWERED" ? "Respondida" : "Pendiente de respuesta"],
    ["Respuesta", sheet.response ?? ""],
    ["Fecha de respuesta", sheet.responded_at ? lima(sheet.responded_at) : ""],
  ]);

  const y = ((doc as unknown as { lastAutoTable?: { finalY: number } }).lastAutoTable?.finalY ?? 600) + 22;
  doc.setFontSize(8.5);
  doc.setTextColor(100);
  doc.text(
    doc.splitTextToSize(
      "La formulación del reclamo no impide acudir a otras vías de solución de controversias ni es requisito previo para interponer una denuncia ante el Indecopi. El proveedor debe responder en un plazo no mayor de quince (15) días hábiles improrrogables.",
      W - M * 2,
    ),
    M,
    y,
  );
  doc.save(`Hoja_de_reclamacion_${sheet.code}.pdf`);
}
