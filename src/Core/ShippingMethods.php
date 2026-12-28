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
            $held   = [];

            foreach ($values[$r->optional('method_prices')] ?? [] as $priceId) {
                $price  = $parts[(int) $priceId] ?? [];
                $money  = $parts[(int) (($price[$r->optional('price_valid_amount')] ?? [])[0] ?? 0)] ?? [];
                $amount = DecimalText::typed((string) (($money[$r->field('money_amount')] ?? [])[0] ?? ''));
                $from   = substr($first($price, 'price_valid_from'), 0, 10);

                if ($amount !== null && $amount !== '') {
                    $price    = ['from' => $from === '' ? '0000-00-00' : $from, 'amount' => round((float) $amount, 2)];
                    $prices[] = $price;
                    $held[]   = ['price' => (int) $priceId] + $price;
                }
            }

            usort($prices, static fn (array $a, array $b): int => $a['from'] <=> $b['from']);
            $out[(int) $id] = new ShippingMethod((int) $id, $first($values, 'label') ?: '#' . $id, $first($values, 'method_service'), $first($values, 'method_carrier'), $prices, $held, (int) $first($values, 'method_letter'));
        }

        uasort($out, static fn (ShippingMethod $a, ShippingMethod $b): int => strcasecmp($a->name, $b->name));

        return $out;
    }

    /**
     * The tariffs he named (Stefan 07.12.), by eBay's service code: price until 2026 and from 01.01.2027 (Deutsche Post, DHL private
     * customers online; 2027 subject to the Bundesnetzagentur). Sources: deutschepost.de/de/a/aenderungen2027.html, heise.de
     * 11524318 (DHL 2027). By code, not by name (22.12.: eBay names the letters «Brief Groß», and «DHL Paket» stood in every
     * parcel's name). A code missing here has no tariff on record — no price is guessed, he enters it in the record:
     * Express, Freight, Hermes, DPD, GLS …, «DHL Kleinpaket» (a business product, no private tariff), «Einschreiben» (an extra),
     * the age-check parcels (surcharge not on record) and «Deutsche Post Brief» (no format).
     *
     * @return list<array{from: string, amount: float}>
     */
    public static function tariffFor(string $code): array
    {
        $tariff = self::TARIFFS[$code] ?? null;

        return $tariff === null ? [] : [['from' => '2026-01-01', 'amount' => $tariff[0]], ['from' => '2027-01-01', 'amount' => $tariff[1]]];
    }

    /**
     * eBay's letter codes by the size of their letter (Stefan 28.12.: «Großbrief vom Maxi nicht unterscheiden»): the first is the
     * smallest. They meet the letter products («Briefprodukte») ranked by their limits, so no name is matched (AR-2); «Deutsche Post
     * Brief» names no format and gets none.
     */
    public const LETTER_RANK_OF_CODE = [
        'DE_DEPOST_BRIEF_STANDARD' => 0,
        'DE_DEPOST_BRIEF_KOMPAKT'  => 1,
        'DE_DEPOST_BRIEF_GROSS'    => 2,
        'DE_DEPOST_BRIEF_MAXI'     => 3,
    ];

    /**
     * The letter products smallest first — by weight, then height, then area — as eBay's letter codes are ranked; [] unless there are
     * exactly as many as codes, so a missing or extra product never links a wrong one.
     *
     * @param array<int, array{grams: int, edges: list<int>}> $limits letter product → its limits (edges in mm, longest first)
     * @return list<int>
     */
    public static function lettersBySize(array $limits): array
    {
        if (count($limits) !== count(self::LETTER_RANK_OF_CODE)) {
            return [];
        }

        $key = static fn (array $l): array => [$l['grams'], $l['edges'][2] ?? 0, ($l['edges'][0] ?? 0) * ($l['edges'][1] ?? 0)];
        uksort($limits, static fn (int $a, int $b): int => [$key($limits[$a]), $a] <=> [$key($limits[$b]), $b]);

        return array_keys($limits);
    }

    /** Stefan 07.12.: boards go as Großbrief — the first tariff to hold. @var array<string, array{float, float}> */
    private const TARIFFS = [
        'DE_DEPOST_BRIEF_GROSS'         => [1.80, 2.35],
        'DE_DEPOST_BRIEF_STANDARD'      => [0.95, 1.15],
        'DE_DEPOST_BRIEF_KOMPAKT'       => [1.10, 1.25],
        'DE_DEPOST_BRIEF_MAXI'          => [2.90, 5.00],
        // Warensendung up to 1000 g; 2000 g adds the weight surcharge (0,85 € in 2026, 0,90 € from 2027).
        'DE_DPBuecherWarensendung'      => [2.70, 3.10],
        'DE_DEPOST_BUECHER_WAREN_MAXI'  => [2.70, 3.10],
        'DE_DEPOST_BUECHER_WAREN_MAXI2' => [3.55, 4.00],
        // Stefan 07.12.: a «DHL Paket» without weight is the 2-kg parcel; a Päckchen without size keeps the S, as since 07.12.
        'DE_DHLPackchen'                => [4.19, 4.49],
        'DHL_DE_PAKCHEN_S'              => [4.19, 4.49],
        'DHL_DE_PAKCHEN_M'              => [5.19, 5.19],
        'DE_DHLPaket'                   => [6.19, 6.19],
        'DHL_DE_PAKET_BIS_2'            => [6.19, 6.19],
        'DHL_DE_PAKET_BIS_5'            => [7.69, 7.69],
        'DHL_DE_PAKET_BIS_10'           => [10.49, 11.49],
        'DHL_DE_PAKET_BIS_20'           => [18.99, 19.99],
        'DHL_DE_PAKET_BIS_31_5'         => [23.99, 24.99],
    ];

    /**
     * The prices a method should have instead of the ones the seeding by name wrote before 22.12. (6,19 € on every DHL parcel,
     * Päckchen prices on Hermes …): null when its prices are not exactly that seeding's — changed by him, or right already — so
     * nothing he entered is ever touched; [] when the code has no tariff and the guessed prices go.
     *
     * @return list<array{from: string, amount: float}>|null
     */
    public static function correction(ShippingMethod $method): ?array
    {
        $seeded = self::seededByName($method->name);
        $now    = self::tariffFor($method->service);

        return $seeded === [] || $method->prices !== $seeded || $now === $seeded ? null : $now;
    }

    /**
     * The seeding by a word of the name as it ran from 07.12. to 22.12. — kept only to recognise what it wrote.
     *
     * @return list<array{from: string, amount: float}>
     */
    private static function seededByName(string $name): array
    {
        $tariffs = [
            'päckchen m' => [5.19, 5.19], 'päckchen s' => [4.19, 4.49], 'päckchen' => [4.19, 4.49],
            'warensendung' => [2.70, 3.10], 'maxibrief' => [2.90, 5.00], 'großbrief' => [1.80, 2.35], 'grossbrief' => [1.80, 2.35],
            'kompaktbrief' => [1.10, 1.25], 'standardbrief' => [0.95, 1.15], 'dhl paket' => [6.19, 6.19],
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
