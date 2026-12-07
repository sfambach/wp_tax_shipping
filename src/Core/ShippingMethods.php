<?php declare(strict_types=1);

namespace TaxmodShipping\Core;

use Taxmod\Core\Renderer\DecimalText;

/** The shipping methods read from the model (Stefan 07.12.); the one place that turns their field ids into {@see ShippingMethod}. */
final class ShippingMethods
{
    /**
     * @param array<int, array<int, list<string>>> $records method → relation → values
     * @param array<int, array<int, list<string>>> $parts   the price records and their money parts
     * @return array<int, ShippingMethod> by name
     */
    public static function of(ShipmentRoles $r, array $records, array $parts): array
    {
        $first = static fn (array $values, string $role): string => trim((string) (($values[$r->optional($role)] ?? [])[0] ?? ''));
        $out   = [];

        foreach ($records as $id => $values) {
            $prices = [];

            foreach ($values[$r->optional('method_prices')] ?? [] as $priceId) {
                $price  = $parts[(int) $priceId] ?? [];
                $money  = $parts[(int) (($price[$r->optional('price_valid_amount')] ?? [])[0] ?? 0)] ?? [];
                $amount = DecimalText::typed((string) (($money[$r->field('money_amount')] ?? [])[0] ?? ''));
                $from   = substr($first($price, 'price_valid_from'), 0, 10);

                if ($amount !== null && $amount !== '') {
                    $prices[] = ['from' => $from === '' ? '0000-00-00' : $from, 'amount' => round((float) $amount, 2)];
                }
            }

            usort($prices, static fn (array $a, array $b): int => $a['from'] <=> $b['from']);
            $out[(int) $id] = new ShippingMethod((int) $id, $first($values, 'label') ?: '#' . $id, $first($values, 'method_service'), $first($values, 'method_carrier'), $prices);
        }

        uasort($out, static fn (ShippingMethod $a, ShippingMethod $b): int => strcasecmp($a->name, $b->name));

        return $out;
    }

    /**
     * The tariffs he named (Stefan 07.12.), by a word of eBay's service name: price until 2026 and from 01.01.2027 (Deutsche Post,
     * DHL private customers, online; 2027 subject to the Bundesnetzagentur). Longest word first, so «Maxibrief» is not «Brief».
     *
     * @return list<array{from: string, amount: float}>
     */
    public static function tariffFor(string $name): array
    {
        $tariffs = [
            'päckchen m' => [5.19, 5.19], 'päckchen s' => [4.19, 4.49], 'päckchen' => [4.19, 4.49],
            'warensendung' => [2.70, 3.10], 'maxibrief' => [2.90, 5.00], 'großbrief' => [1.80, 2.35], 'grossbrief' => [1.80, 2.35],
            'kompaktbrief' => [1.10, 1.25], 'standardbrief' => [0.95, 1.15],
            // Stefan 07.12.: eBay names no weight, so «DHL Paket» is the 2-kg parcel online (6,19 € in 2026 and 2027).
            'dhl paket' => [6.19, 6.19],
        ];
        $name = mb_strtolower($name);

        foreach ($tariffs as $word => [$now, $next]) {
            if (str_contains($name, $word)) {
                return [['from' => '2026-01-01', 'amount' => $now], ['from' => '2027-01-01', 'amount' => $next]];
            }
        }

        return [];
    }
}
