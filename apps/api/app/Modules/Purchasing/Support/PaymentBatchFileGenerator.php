<?php

namespace App\Modules\Purchasing\Support;

use App\Modules\Purchasing\Models\PaymentBatch;
use Illuminate\Support\Str;

class PaymentBatchFileGenerator
{
    public static function generate(PaymentBatch $batch): array
    {
        $batch->loadMissing(['items.payable.invoice', 'account']);

        return match (strtoupper($batch->file_format)) {
            'BCP' => self::generateBcp($batch),
            'BBVA' => self::generateBbva($batch),
            default => self::generateCsv($batch),
        };
    }

    /**
     * Generador Telecrédito BCP (formato estándar de pagos a proveedores BCP).
     */
    private static function generateBcp(PaymentBatch $batch): array
    {
        $account = $batch->account;
        $accNum = preg_replace('/[^0-9]/', '', (string) ($account->account_number ?? $account->number ?? ''));
        $accType = strtoupper($account->account_type ?? 'CHECKING') === 'SAVINGS' ? 'A' : 'C';
        $currCode = $batch->currency === 'USD' ? '1001' : '0001';
        $itemCount = str_pad((string) count($batch->items), 6, '0', STR_PAD_LEFT);
        $dateStr = $batch->payment_date ? $batch->payment_date->format('Ymd') : date('Ymd');
        $cleanAccNum = str_pad(substr($accNum, 0, 20), 20, ' ');
        $totalCents = str_pad(number_format((float) $batch->total_amount, 2, '', ''), 17, '0', STR_PAD_LEFT);
        $refPlanilla = str_pad(substr("LOTE {$batch->number}", 0, 40), 40, ' ');

        // Cabecera (Registro C)
        $lines = [];
        $lines[] = "C{$itemCount}{$dateStr}{$accType}{$currCode}{$cleanAccNum}{$totalCents}{$refPlanilla}S";

        // Detalle (Registros D)
        foreach ($batch->items as $item) {
            $isBcp = stripos($item->beneficiary_bank, 'BCP') !== false && ! empty($item->beneficiary_account);
            $payType = $isBcp ? 'C' : 'B'; // 'B' = Interbancario CCI
            $targetAcc = $isBcp
                ? preg_replace('/[^0-9]/', '', (string) $item->beneficiary_account)
                : preg_replace('/[^0-9]/', '', (string) ($item->beneficiary_cci ?: $item->beneficiary_account));
            $targetAcc = str_pad(substr($targetAcc, 0, 20), 20, ' ');

            // Documento del proveedor
            // 6 = RUC (11 dígitos), 1 = DNI (8 dígitos): el del proveedor, no uno de relleno.
            $document = preg_replace('/[^0-9]/', '', (string) $item->beneficiary_document);
            $docType = strlen($document) === 8 ? '1' : '6';
            $docNum = str_pad(substr($document, 0, 11), 11, ' ');
            $invoiceDoc = $item->payable?->invoice?->doc_number ?? '';

            $suppName = str_pad(substr(Str::ascii($item->beneficiary_name), 0, 75), 75, ' ');
            $refDoc = str_pad(substr("FACS {$invoiceDoc}", 0, 40), 40, ' ');
            $amountCents = str_pad(number_format((float) $item->amount, 2, '', ''), 17, '0', STR_PAD_LEFT);

            $lines[] = "D{$payType}{$targetAcc}{$docType}{$docNum}{$suppName}{$refDoc}{$amountCents}N";
        }

        $content = implode("\r\n", $lines)."\r\n";
        $filename = "TELECREDITO_BCP_{$batch->number}_{$dateStr}.txt";

        return [
            'content' => $content,
            'filename' => $filename,
            'mime' => 'text/plain',
        ];
    }

    /**
     * Generador BBVA Net Cash (pagos a proveedores).
     */
    private static function generateBbva(PaymentBatch $batch): array
    {
        $account = $batch->account;
        $accNum = preg_replace('/[^0-9]/', '', (string) ($account->account_number ?? $account->number ?? ''));
        $dateStr = $batch->payment_date ? $batch->payment_date->format('Ymd') : date('Ymd');
        $lines = [];

        // Cabecera BBVA
        $lines[] = sprintf(
            '750%s%s%s%08d%015.2f',
            str_pad(substr($accNum, 0, 20), 20, ' '),
            $batch->currency,
            $dateStr,
            count($batch->items),
            (float) $batch->total_amount
        );

        // Detalle
        foreach ($batch->items as $item) {
            $isBbva = stripos($item->beneficiary_bank, 'BBVA') !== false && ! empty($item->beneficiary_account);
            $tipoAbono = $isBbva ? 'P' : 'I'; // Propia cuenta o Interbancario
            $cuentaDest = $isBbva
                ? preg_replace('/[^0-9]/', '', (string) $item->beneficiary_account)
                : preg_replace('/[^0-9]/', '', (string) ($item->beneficiary_cci ?: $item->beneficiary_account));

            $invoiceDoc = $item->payable?->invoice?->doc_number ?? '';
            $nombre = substr(Str::ascii($item->beneficiary_name), 0, 40);

            $lines[] = sprintf(
                '002%s%s%015.2f%-40s%-20s%s',
                $tipoAbono,
                str_pad($cuentaDest, 20, ' '),
                (float) $item->amount,
                $nombre,
                substr($invoiceDoc, 0, 20),
                $batch->currency
            );
        }

        $content = implode("\r\n", $lines)."\r\n";
        $filename = "PAGOS_BBVA_{$batch->number}_{$dateStr}.txt";

        return [
            'content' => $content,
            'filename' => $filename,
            'mime' => 'text/plain',
        ];
    }

    /**
     * Formato universal CSV con codificación UTF-8 BOM.
     */
    private static function generateCsv(PaymentBatch $batch): array
    {
        $dateStr = $batch->payment_date ? $batch->payment_date->format('Y-m-d') : date('Y-m-d');
        $output = fopen('php://memory', 'r+');

        // BOM UTF-8 para apertura directa en Excel sin caracteres rotos
        fwrite($output, "\xEF\xBB\xBF");

        // Cabeceras de columnas
        fputcsv($output, [
            'Item',
            'Comprobante / Factura',
            'Proveedor',
            'RUC / DNI',
            'Banco Destino',
            'Tipo Abono',
            'Cuenta Bancaria',
            'CCI Interbancario',
            'Moneda',
            'Monto a Pagar',
            'Fecha Pago',
            'Lote',
        ]);

        $idx = 1;
        foreach ($batch->items as $item) {
            $invoiceDoc = $item->payable?->invoice?->doc_number ?? 'S/N';
            $isPropio = ! empty($item->beneficiary_account);

            fputcsv($output, [
                $idx++,
                $invoiceDoc,
                $item->beneficiary_name,
                $item->beneficiary_document ?? '',
                $item->beneficiary_bank,
                $isPropio ? 'Cuenta propia' : 'Interbancario CCI',
                $item->beneficiary_account ?? '',
                $item->beneficiary_cci ?? '',
                $batch->currency,
                number_format((float) $item->amount, 2, '.', ''),
                $dateStr,
                $batch->number,
            ]);
        }

        rewind($output);
        $content = stream_get_contents($output);
        fclose($output);

        $filename = "LOTE_PAGOS_{$batch->number}_{$dateStr}.csv";

        return [
            'content' => $content,
            'filename' => $filename,
            'mime' => 'text/csv; charset=utf-8',
        ];
    }
}
