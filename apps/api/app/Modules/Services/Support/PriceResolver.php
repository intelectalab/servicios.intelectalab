<?php

namespace App\Modules\Services\Support;

use App\Modules\Finance\Models\ExchangeRate;
use App\Services\LocalTime;
use Illuminate\Support\Facades\DB;

/**
 * Precio de un servicio para un cliente (D-34, RN-COM-16), en este orden:
 *   1. tarifario del contrato vigente del cliente (el más reciente que tenga uno),
 *   2. tarifario vigente del cliente,
 *   3. tarifario general vigente,
 *   4. precio vigente del catálogo (en soles, sin IGV).
 * Un tarifario vale si está Vigente y la fecha cae en su vigencia. Se prefiere el de la moneda
 * del documento; si solo hay en la otra, se convierte con el tipo de cambio de venta.
 */
class PriceResolver
{
    public const SOURCES = [
        'CONTRACT' => 'Tarifario del contrato', 'CUSTOMER' => 'Tarifario del cliente', 'GENERAL' => 'Tarifario general',
        'CATALOG' => 'Catálogo', 'MANUAL' => 'Precio editado',
    ];

    /**
     * @return array{source: string, source_label: string, rate_card_id: ?string, rate_card_code: ?string, rate_card_name: ?string,
     *     unit_price: ?float, currency: string, min_quantity: ?float, original_price: ?float, original_currency: ?string}
     */
    public static function resolve(string $tenantId, string $serviceId, ?string $customerId, string $currency = 'PEN', ?float $rate = null, ?string $at = null): array
    {
        $at ??= LocalTime::today()->toDateString();
        $rate ??= $currency === 'USD' ? self::rate() : null;

        $candidates = [];
        if ($customerId) {
            $contractCard = DB::table('contracts')->where('tenant_id', $tenantId)->where('customer_id', $customerId)
                ->where('status', 'ACTIVE')->whereNotNull('rate_card_id')->orderByDesc('start_date')->value('rate_card_id');
            if ($contractCard) {
                $candidates[] = ['CONTRACT', fn ($q) => $q->where('rc.id', $contractCard)];
            }
            $candidates[] = ['CUSTOMER', fn ($q) => $q->where('rc.customer_id', $customerId)];
        }
        $candidates[] = ['GENERAL', fn ($q) => $q->whereNull('rc.customer_id')];

        foreach ($candidates as [$source, $scope]) {
            $lines = DB::table('rate_card_lines as l')->join('rate_cards as rc', 'rc.id', '=', 'l.rate_card_id')
                ->where('rc.tenant_id', $tenantId)->where('l.service_id', $serviceId)->where('rc.status', 'ACTIVE')
                ->where('rc.valid_from', '<=', $at)->where(fn ($q) => $q->whereNull('rc.valid_to')->orWhere('rc.valid_to', '>=', $at))
                ->tap($scope)
                ->orderByRaw('rc.currency = ? DESC', [$currency])->orderByDesc('rc.valid_from')
                ->get(['l.unit_price', 'l.min_quantity', 'rc.id', 'rc.code', 'rc.name', 'rc.currency']);
            foreach ($lines as $line) {
                $price = self::convert((float) $line->unit_price, $line->currency, $currency, $rate);
                if ($price === null) {
                    continue;
                }

                return self::result($source, $line->id, $line->code, $line->name, $price, $currency,
                    $line->min_quantity !== null ? (float) $line->min_quantity : null, (float) $line->unit_price, $line->currency);
            }
        }

        $catalog = DB::table('service_prices')->where('service_id', $serviceId)->where('active', true)->orderByDesc('created_at')->value('amount');
        $price = $catalog !== null ? self::convert((float) $catalog, 'PEN', $currency, $rate) : null;

        return self::result('CATALOG', null, null, null, $price, $currency, null, $catalog !== null ? (float) $catalog : null, 'PEN');
    }

    private static function convert(float $amount, string $from, string $to, ?float $rate): ?float
    {
        if ($from === $to) {
            return round($amount, 2);
        }
        if (! $rate || $rate <= 0) {
            return null;
        }

        return round($from === 'PEN' ? $amount / $rate : $amount * $rate, 2);
    }

    private static function rate(): ?float
    {
        $sell = ExchangeRate::current('USD')?->sell;

        return $sell !== null ? (float) $sell : null;
    }

    private static function result(string $source, ?string $id, ?string $code, ?string $name, ?float $price, string $currency, ?float $min, ?float $original, ?string $originalCurrency): array
    {
        return [
            'source' => $source, 'source_label' => self::SOURCES[$source], 'rate_card_id' => $id, 'rate_card_code' => $code, 'rate_card_name' => $name,
            'unit_price' => $price, 'currency' => $currency, 'min_quantity' => $min, 'original_price' => $original, 'original_currency' => $originalCurrency,
        ];
    }
}
