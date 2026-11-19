import { shortDate } from "@/lib/commercial";
import { downloadDocumentPdf, pdfAmount, pdfMoney } from "@/lib/document-pdf";
import { typeLabel } from "@/lib/finance";
import type { PortalStatement } from "@/lib/portal";

/** Estado de cuenta de un cliente en PDF: el mismo en el portal y en la ficha del cliente. */
export async function downloadStatementPdf(statement: PortalStatement) {
  await downloadDocumentPdf({
    file: `Estado_de_cuenta_${statement.date}`,
    title: "ESTADO DE CUENTA",
    number: shortDate(statement.date),
    left: [["Cliente", statement.customer_name]],
    right: [["Fecha", shortDate(statement.date)]],
    head: ["#", "Comprobante", "Emisión", "Vence", "Importe", "Saldo"],
    rows: statement.rows.map((row, index) => [
      String(index + 1), `${typeLabel(row.invoice_type)} ${row.invoice_number ?? ""}`.trim(), shortDate(row.issue_date),
      `${shortDate(row.due_date)}${row.overdue ? " (vencido)" : ""}`, pdfAmount(row.original_amount), pdfAmount(row.balance_amount),
    ]),
    numCols: [4, 5],
    totals: statement.totals.flatMap((total) => [
      [`Facturado (${total.currency})`, pdfMoney(total.original, total.currency)] as [string, string],
      [`Saldo pendiente (${total.currency})`, pdfMoney(total.balance, total.currency), true] as [string, string, boolean],
    ]),
    notes: [["Aviso", "Saldo al día de emisión de este documento. Los pagos en tránsito pueden no figurar todavía."]],
    signatures: () => [],
  });
}
