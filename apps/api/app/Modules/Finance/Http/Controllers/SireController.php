<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Modules\Finance\Sire\SireFileName;
use App\Modules\Finance\Sire\SireGenerator;
use App\Modules\Finance\Sire\SireLayout;
use App\Modules\Finance\Sire\SireSettings;
use App\Modules\Finance\Support\FiscalSettings;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * SIRE: Registro de Ventas e Ingresos (RVIE) y Registro de Compras (RCE), en el archivo plano que
 * acepta el módulo de la SUNAT.
 *
 * Desde junio de 2026 todos los obligados a llevar esos registros los llevan en el SIRE, y la
 * SUNAT arma una propuesta con los comprobantes electrónicos que ya recibió. Este archivo sirve
 * para comparar esa propuesta con lo que dice el sistema de la empresa (el uso de todos los
 * meses) y para reemplazarla cuando no coinciden (lo excepcional).
 *
 * El archivo se entrega marcado como «por validar» hasta que el contador de la empresa coteje el
 * layout con la plantilla oficial, porque varias posiciones del formato están deducidas y no
 * tomadas del texto del anexo (ver SireLayout).
 */
class SireController extends Controller
{
    /** Estado del SIRE de la empresa: su RUC, qué libros están cotejados y el layout de cada uno. */
    public function index(Request $request)
    {
        $tenantId = $request->attributes->get('tenant_id');

        return response()->json([
            'issuer' => $this->issuer($tenantId, false),
            'confirmed' => SireSettings::status($tenantId),
            'books' => collect(['RVIE' => 'Registro de Ventas e Ingresos', 'RCE' => 'Registro de Compras'])
                ->map(fn (string $label, string $book) => [
                    'key' => $book,
                    'label' => $label,
                    'code' => SireFileName::BOOKS[$book],
                    'fields' => count(SireLayout::of($book)),
                    'contrasted' => SireLayout::contrastedCount($book),
                    'layout' => SireLayout::describe($book),
                ])->values(),
            'opportunities' => collect(SireFileName::OPPORTUNITIES)->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label])->values(),
        ]);
    }

    /** Las primeras líneas, los totales y los avisos, antes de bajar el archivo. */
    public function preview(Request $request)
    {
        [$book, $period, $opportunity] = $this->input($request);
        $tenantId = $request->attributes->get('tenant_id');
        $issuer = $this->issuer($tenantId, true);

        $built = SireGenerator::build($tenantId, $book, $period, $issuer);

        return response()->json([
            'rows' => array_map(fn (array $row) => SireGenerator::line($row), array_slice($built['rows'], 0, 15)),
            'layout' => $built['layout'],
            'totals' => $built['totals'],
            'warnings' => $built['warnings'],
            'confirmed' => SireSettings::confirmed($tenantId, $book),
            'file_name' => SireFileName::build($issuer['ruc'], $book, $period, $opportunity, $built['totals']['rows'] > 0),
            'period' => $period,
            'book' => $book,
        ]);
    }

    public function download(Request $request): StreamedResponse
    {
        [$book, $period, $opportunity] = $this->input($request);
        $tenantId = $request->attributes->get('tenant_id');
        $issuer = $this->issuer($tenantId, true);

        $built = SireGenerator::build($tenantId, $book, $period, $issuer);
        $confirmed = SireSettings::confirmed($tenantId, $book);
        $name = SireFileName::build($issuer['ruc'], $book, $period, $opportunity, $built['totals']['rows'] > 0);

        AuditLogger::log(
            tenantId: $tenantId, userId: $request->user()->id,
            action: 'sire.export', entityType: 'SireFile', entityId: null,
            metadata: [
                'book' => $book, 'period' => $period, 'opportunity' => $opportunity,
                'rows' => $built['totals']['rows'], 'total' => $built['totals']['total'],
                'layout_confirmed' => $confirmed,
            ],
        );

        // Mientras el layout no esté cotejado, el archivo lleva el aviso en su propio nombre: así
        // nadie lo sube al módulo de la SUNAT creyendo que ya está comprobado.
        $fileName = $confirmed ? $name : 'POR-VALIDAR_'.$name;

        // Pipe final y CRLF: sin eso la SUNAT devuelve el error 453.
        $content = implode('', array_map(fn (array $row) => SireGenerator::line($row)."\r\n", $built['rows']));

        // La SUNAT recibe el TXT comprimido en un ZIP que se llama igual (solo cambia la
        // extensión): sale así, listo para subir, sin que nadie tenga que comprimirlo a mano.
        $zipName = preg_replace('/\.TXT$/', '.zip', $fileName);
        $path = tempnam(sys_get_temp_dir(), 'sire');
        $zip = new \ZipArchive;
        if ($zip->open($path, \ZipArchive::OVERWRITE) !== true || ! $zip->addFromString($fileName, $content) || ! $zip->close()) {
            @unlink($path);
            abort(500, 'No se pudo comprimir el archivo del SIRE.');
        }

        return response()->streamDownload(function () use ($path) {
            readfile($path);
            @unlink($path);
        }, $zipName, ['Content-Type' => 'application/zip']);
    }

    /** Deja constancia de que el contador cotejó el layout de un libro, o la retira. */
    public function confirm(Request $request, string $book)
    {
        abort_unless(in_array($book, ['RVIE', 'RCE'], true), 404);
        $data = $request->validate(['confirmed' => ['required', 'boolean']]);
        $tenantId = $request->attributes->get('tenant_id');

        SireSettings::confirm($tenantId, $book, $request->user()->name, (bool) $data['confirmed']);

        AuditLogger::log(
            tenantId: $tenantId, userId: $request->user()->id,
            action: 'sire.confirm_layout', entityType: 'SireLayout', entityId: null,
            metadata: ['book' => $book, 'confirmed' => (bool) $data['confirmed']],
        );

        return response()->json(['confirmed' => SireSettings::status($tenantId)]);
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function input(Request $request): array
    {
        $data = $request->validate([
            'book' => ['required', 'in:RVIE,RCE'],
            'period' => ['required', 'regex:/^\d{6}$/'],
            'opportunity' => ['sometimes', 'in:01,02,03'],
        ]);

        $month = (int) substr($data['period'], 4, 2);
        if ($month < 1 || $month > 12) {
            throw ValidationException::withMessages(['period' => ['El periodo va en formato AAAAMM, por ejemplo 202611.']]);
        }

        return [$data['book'], $data['period'], $data['opportunity'] ?? '02'];
    }

    /**
     * RUC y razón social de la empresa. Salen de la configuración fiscal y, si ahí no está, de los
     * datos de la empresa.
     *
     * @param  bool  $required  si falta el RUC, no se puede armar ni el nombre del archivo
     * @return array{ruc: string, name: string}
     */
    private function issuer(string $tenantId, bool $required): array
    {
        $fiscal = FiscalSettings::for($tenantId);
        $company = DB::table('companies')->where('tenant_id', $tenantId)->orderBy('code')->first(['legal_name', 'tax_identifier']);

        $ruc = (string) ($fiscal['tax_identifier'] ?: $company?->tax_identifier ?: '');
        $name = (string) ($company?->legal_name ?: '');

        if ($required && ! preg_match('/^\d{11}$/', $ruc)) {
            // Sin RUC o con uno incompleto (p. ej. el que se escribió al registrar la empresa): se dice cuál.
            $digits = strlen(preg_replace('/\D/', '', $ruc));
            throw ValidationException::withMessages([
                'ruc' => [$ruc === ''
                    ? 'Falta el RUC de la empresa. Complétalo en Facturación electrónica antes de generar el SIRE.'
                    : "El RUC de la empresa ({$ruc}) no es válido: tiene {$digits} dígitos y debe tener 11. Corrígelo en Facturación electrónica → Editar configuración antes de generar el SIRE."],
            ]);
        }

        return ['ruc' => $ruc, 'name' => $name];
    }
}
