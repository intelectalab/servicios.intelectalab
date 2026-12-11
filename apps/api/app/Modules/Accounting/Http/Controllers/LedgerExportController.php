<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Accounting\Export\AccountingExportSettings;
use App\Modules\Accounting\Export\LedgerExportField;
use App\Modules\Accounting\Export\LedgerExporter;
use App\Modules\Accounting\Export\LedgerExportFormats;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Exportación de asientos al sistema contable del estudio del cliente (Contabilidad → Exportar
 * al sistema contable).
 *
 * Es la función que decide la venta en el Perú: el contador del cliente no trabaja en este
 * sistema, trabaja en el suyo, y lo que necesita no es el Excel de ventas sino los asientos ya
 * armados en el formato que su programa importa.
 */
class LedgerExportController extends Controller
{
    /** Los formatos disponibles, el catálogo de columnas y lo que la empresa haya ajustado. */
    public function index(Request $request)
    {
        $tenantId = $request->attributes->get('tenant_id');

        return response()->json([
            'formats' => collect(LedgerExportFormats::options())->map(fn (array $format) => [
                ...$format,
                'customized' => AccountingExportSettings::stored($tenantId, $format['key']) !== [],
            ])->values(),
            'fields' => LedgerExportField::catalog(),
            'date_formats' => [['d/m/Y', '31/12/2026'], ['d-m-Y', '31-12-2026'], ['Y-m-d', '2026-12-31'], ['dmY', '31122026'], ['Ymd', '20261231']],
        ]);
    }

    /**
     * Las primeras filas y los totales, para que el contador revise antes de bajar el archivo.
     *
     * La vista previa es parte del diseño, no un adorno: el primer archivo que se le manda a un
     * contador casi nunca entra tal cual, y es mejor que lo vea en pantalla que descubrirlo
     * cuando su programa lo rechaza.
     */
    public function preview(Request $request)
    {
        [$from, $to, $format] = $this->resolve($request);
        $built = LedgerExporter::build($request->attributes->get('tenant_id'), $from, $to, $format);

        return response()->json([
            'columns' => array_map(fn (string $key) => ['key' => $key, 'label' => LedgerExportField::label($key)], $built['columns']),
            'headers' => $this->headers($built['columns']),
            'rows' => array_slice($built['rows'], 0, 25),
            'totals' => $built['totals'],
            // En la práctica cuadra siempre: un disparador diferido de la base
            // (`trg_acc_journal_lines_balanced`) no deja confirmar un asiento descuadrado, y la
            // exportación trae asientos completos. Se comprueba igual y se muestra, porque es
            // plata y porque los totales son lo que el contador cruza con sus propias cifras.
            'balanced' => abs($built['totals']['debit'] - $built['totals']['credit']) < 0.01,
            'format' => ['key' => $request->query('format'), 'label' => $format['label'], 'note' => $format['note'], 'customized' => $format['customized'] ?? false],
            'period' => ['from' => $from, 'to' => $to],
        ]);
    }

    /** El archivo de texto que importa el sistema contable. */
    public function download(Request $request): StreamedResponse
    {
        [$from, $to, $format] = $this->resolve($request);
        $tenantId = $request->attributes->get('tenant_id');
        $preset = (string) $request->query('format');

        $built = LedgerExporter::build($tenantId, $from, $to, $format);

        AuditLogger::log(
            tenantId: $tenantId,
            userId: $request->user()->id,
            action: 'accounting.export',
            entityType: 'LedgerExport',
            entityId: null,
            metadata: [
                'format' => $preset, 'from' => $from, 'to' => $to,
                'lines' => $built['totals']['lines'], 'entries' => $built['totals']['entries'],
                'debit' => $built['totals']['debit'], 'credit' => $built['totals']['credit'],
                'customized' => $format['customized'] ?? false,
            ],
        );

        $delimiter = $format['delimiter'] ?? ';';
        $headers = $format['headers'] ?? true ? $this->headers($built['columns']) : null;
        $name = sprintf('asientos-%s-%s-%s.%s', $preset, $from, $to, $delimiter === ',' ? 'csv' : 'txt');

        return response()->streamDownload(function () use ($built, $delimiter, $headers) {
            $out = fopen('php://output', 'w');
            // BOM de UTF-8: sin él, Excel en Windows parte los acentos de las glosas.
            fwrite($out, "\xEF\xBB\xBF");
            if ($headers !== null) {
                fwrite($out, implode($delimiter, $headers)."\r\n");
            }
            foreach ($built['rows'] as $row) {
                // El separador no se escapa: se quita del contenido. Un programa contable que
                // importa texto plano no entiende comillas, y una glosa con punto y coma le
                // correría todas las columnas.
                fwrite($out, implode($delimiter, array_map(fn (string $value) => str_replace([$delimiter, "\r", "\n"], ' ', $value), $row))."\r\n");
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    /** Guarda o devuelve a fábrica el formato propio de la empresa. */
    public function saveFormat(Request $request, string $preset)
    {
        abort_unless(LedgerExportFormats::get($preset) !== null, 404);
        $tenantId = $request->attributes->get('tenant_id');

        $data = $request->validate([
            'columns' => ['sometimes', 'array', 'min:1', 'max:60'],
            'columns.*' => ['string'],
            // `in:` separa sus valores por coma, así que una coma como valor va con Rule::in.
            'delimiter' => ['sometimes', Rule::in([',', ';', '|'])],
            'headers' => ['sometimes', 'boolean'],
            'date' => ['sometimes', Rule::in(['d/m/Y', 'd-m-Y', 'Y-m-d', 'dmY', 'Ymd'])],
            'decimals' => ['sometimes', 'integer', 'min:0', 'max:4'],
            'decimal_separator' => ['sometimes', Rule::in(['.', ','])],
            'currency' => ['sometimes', Rule::in(['iso', 'concar', 'numeric'])],
            'reset' => ['sometimes', 'boolean'],
        ]);

        AccountingExportSettings::save($tenantId, $preset, ($data['reset'] ?? false) ? [] : $data);

        AuditLogger::log(
            tenantId: $tenantId, userId: $request->user()->id,
            action: 'accounting.export_format', entityType: 'LedgerExportFormat', entityId: null,
            metadata: ['format' => $preset, 'reset' => (bool) ($data['reset'] ?? false)],
        );

        return response()->json(['format' => AccountingExportSettings::resolve($tenantId, $preset)]);
    }

    /**
     * Periodo y formato de la petición. Sin fechas, el mes anterior completo: es el periodo que
     * se le manda al contador, porque el mes en curso todavía no está cerrado.
     *
     * @return array{0: string, 1: string, 2: array}
     */
    private function resolve(Request $request): array
    {
        $request->validate([
            'format' => ['required', 'string'],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $format = AccountingExportSettings::resolve($request->attributes->get('tenant_id'), (string) $request->query('format'));
        abort_if($format === null, 404);

        $previous = Carbon::now('America/Lima')->subMonthNoOverflow();
        $from = $request->query('from') ?? $previous->copy()->startOfMonth()->toDateString();
        $to = $request->query('to') ?? $previous->copy()->endOfMonth()->toDateString();

        return [$from, $to, $format];
    }

    /** Los encabezados del archivo: los nombres del catálogo, en castellano. */
    private function headers(array $columns): array
    {
        return array_map(fn (string $key) => LedgerExportField::label($key), $columns);
    }
}
