<?php declare(strict_types=1);

namespace TaxmodShipping\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodShipping\Core\ShipmentRoles;
use TaxmodShipping\Core\ShippingMethods;

/** Stefan 07.12.: shipping methods from eBay's services, each price «gültig ab». */
final class ShippingMethodsTest extends TestCase
{
    private const IDS = ['fields' => ['label' => 1, 'method_service' => 2, 'method_carrier' => 3, 'method_prices' => 4,
        'price_valid_amount' => 5, 'price_valid_from' => 6, 'money_amount' => 9]];

    public function testPriceHoldsFromItsDayOn(): void
    {
        $r       = new ShipmentRoles(static fn (string $g, string $k): ?int => self::IDS[$g][$k] ?? null);
        $methods = ShippingMethods::of($r, [
            30 => [1 => ['Deutsche Post Großbrief'], 2 => ['DE_DeutschePostBrief'], 3 => ['DeutschePost'], 4 => ['41', '40']],
            31 => [1 => ['DHL Paket'], 2 => ['DE_DHLPaket']],
        ], [
            40 => [5 => ['50'], 6 => ['2026-01-01 00:00:00']],
            41 => [5 => ['51'], 6 => ['2027-01-01 00:00:00']],
            50 => [9 => ['1.80']],
            51 => [9 => ['2,35']],
        ]);

        self::assertSame([30, 31], array_keys($methods));
        $letter = $methods[30];
        self::assertSame(['DE_DeutschePostBrief', 'DeutschePost'], [$letter->service, $letter->carrier]);
        self::assertSame(1.8, $letter->priceOn('2026-12-31'));
        self::assertSame(2.35, $letter->priceOn('2027-01-01'));
        self::assertNull($letter->priceOn('2025-06-01'));
        self::assertNull($methods[31]->priceOn('2026-12-07'));
        self::assertSame(1.8, $letter->toArray('2026-12-07')['price']);
        self::assertSame([['price' => 41, 'from' => '2027-01-01', 'amount' => 2.35], ['price' => 40, 'from' => '2026-01-01', 'amount' => 1.8]], $letter->parts);
    }

    /** 22.12. («Es fehlen Preise»): the tariff follows eBay's code — «Brief Groß» is the Großbrief, a parcel's weight counts. */
    public function testTariffsByEbaysCode(): void
    {
        $tariff = static fn (string $code): array => array_column(ShippingMethods::tariffFor($code), 'amount', 'from');

        self::assertSame(['2026-01-01' => 1.8, '2027-01-01' => 2.35], $tariff('DE_DEPOST_BRIEF_GROSS'), 'boards go as Großbrief');
        self::assertSame(['2026-01-01' => 0.95, '2027-01-01' => 1.15], $tariff('DE_DEPOST_BRIEF_STANDARD'));
        self::assertSame(['2026-01-01' => 1.1, '2027-01-01' => 1.25], $tariff('DE_DEPOST_BRIEF_KOMPAKT'));
        self::assertSame(['2026-01-01' => 2.9, '2027-01-01' => 5.0], $tariff('DE_DEPOST_BRIEF_MAXI'));
        self::assertSame(['2026-01-01' => 2.7, '2027-01-01' => 3.1], $tariff('DE_DEPOST_BUECHER_WAREN_MAXI'));
        self::assertSame(['2026-01-01' => 3.55, '2027-01-01' => 4.0], $tariff('DE_DEPOST_BUECHER_WAREN_MAXI2'), '2000 g with the weight surcharge');
        self::assertSame(['2026-01-01' => 4.19, '2027-01-01' => 4.49], $tariff('DHL_DE_PAKCHEN_S'));
        self::assertSame(['2026-01-01' => 6.19, '2027-01-01' => 6.19], $tariff('DE_DHLPaket'));
        self::assertSame(['2026-01-01' => 7.69, '2027-01-01' => 7.69], $tariff('DHL_DE_PAKET_BIS_5'));
        self::assertSame(['2026-01-01' => 10.49, '2027-01-01' => 11.49], $tariff('DHL_DE_PAKET_BIS_10'));
        self::assertSame(['2026-01-01' => 18.99, '2027-01-01' => 19.99], $tariff('DHL_DE_PAKET_BIS_20'));
        self::assertSame(['2026-01-01' => 23.99, '2027-01-01' => 24.99], $tariff('DHL_DE_PAKET_BIS_31_5'));

        foreach (['DE_DeutschePostBrief', 'DE_deutschePostWarenpost', 'DHL_DE_PAKET_ALTERSSICHT18_10', 'DE_DHLExpress', 'DE_DHLFreightDomestic',
            'DE_HermesPackchen', 'DE_DPDClassic', 'DE_Einschreiben', 'Deutsche Post Großbrief'] as $none) {
            self::assertSame([], ShippingMethods::tariffFor($none), $none . ': no tariff on record, nothing guessed');
        }
    }

    /** 22.12.: what the seeding by name wrote wrongly is corrected; a price he changed, or a right one, never. */
    public function testCorrectsOnlyWhatTheSeedingByNameWroteWrongly(): void
    {
        $seeded = static fn (float $now, float $next): array => [['from' => '2026-01-01', 'amount' => $now], ['from' => '2027-01-01', 'amount' => $next]];
        $method = static fn (string $name, string $code, array $prices): \TaxmodShipping\Core\ShippingMethod => new \TaxmodShipping\Core\ShippingMethod(1, $name, $code, '', $prices);

        self::assertSame($seeded(10.49, 11.49), ShippingMethods::correction($method('DHL Paket bis 10 kg', 'DHL_DE_PAKET_BIS_10', $seeded(6.19, 6.19))));
        self::assertSame($seeded(3.55, 4.0), ShippingMethods::correction($method('Deutsche Post Warensendung 2000g', 'DE_DEPOST_BUECHER_WAREN_MAXI2', $seeded(2.7, 3.1))));
        self::assertSame([], ShippingMethods::correction($method('DHL Paket bis 2 kg mit Alterssichtprüfung ab 18 Jahre', 'DHL_DE_PAKET_ALTERSSICHT18_2', $seeded(6.19, 6.19))), 'no tariff: the guess goes');
        self::assertSame([], ShippingMethods::correction($method('Hermes Päckchen', 'DE_HermesPackchen', $seeded(4.19, 4.49))));
        self::assertNull(ShippingMethods::correction($method('DHL Paket bis 10 kg', 'DHL_DE_PAKET_BIS_10', $seeded(6.19, 6.99))), 'changed by him');
        self::assertNull(ShippingMethods::correction($method('DHL Paket bis 2 kg', 'DHL_DE_PAKET_BIS_2', $seeded(6.19, 6.19))), 'right already');
        self::assertNull(ShippingMethods::correction($method('Deutsche Post Brief Groß', 'DE_DEPOST_BRIEF_GROSS', [])), 'empty: filled by the takeover');
    }

    /** Stefan 28.12.: a choice names the price entered ahead, and eBay's four letter codes their letter product (format). */
    public function testNextPriceAndLetterOfCode(): void
    {
        $method = new \TaxmodShipping\Core\ShippingMethod(1, 'Deutsche Post Brief Groß', 'DE_DEPOST_BRIEF_GROSS', '',
            [['from' => '2026-01-01', 'amount' => 1.8], ['from' => '2027-01-01', 'amount' => 2.35]], [], 87127);

        self::assertSame(1.8, $method->priceOn('2026-12-28'));
        self::assertSame(['from' => '2027-01-01', 'amount' => 2.35], $method->nextPrice('2026-12-28'));
        self::assertNull($method->nextPrice('2027-01-01'), 'nothing entered after it');
        self::assertSame(87127, $method->letter);
        self::assertArrayNotHasKey('DE_DeutschePostBrief', ShippingMethods::LETTER_RANK_OF_CODE, '«Deutsche Post Brief» names no format');

        // Live 28.12.: Standard 20 g, Kompakt 50 g, Groß 500 g, Maxi 1000 g — given in any order, ranked by their limits.
        $limits = [87133 => ['grams' => 1000, 'edges' => [353, 250, 50]], 87115 => ['grams' => 20, 'edges' => [235, 125, 5]],
            87127 => ['grams' => 500, 'edges' => [353, 250, 20]], 87121 => ['grams' => 50, 'edges' => [235, 125, 10]]];
        $ranked = ShippingMethods::lettersBySize($limits);
        self::assertSame([87115, 87121, 87127, 87133], $ranked);
        self::assertSame(87127, $ranked[ShippingMethods::LETTER_RANK_OF_CODE['DE_DEPOST_BRIEF_GROSS']]);
        self::assertSame(87133, $ranked[ShippingMethods::LETTER_RANK_OF_CODE['DE_DEPOST_BRIEF_MAXI']]);
        self::assertSame([], ShippingMethods::lettersBySize(array_slice($limits, 0, 3, true)), 'one missing: nothing linked');
    }

    /** Stefan 22.12.: the «+» of a chooser of «Versandarten» leads to Einstellungen › Versand; other nodes keep their address. */
    public function testPlusOfShippingMethodsLeadsToTheSettings(): void
    {
        $settings = 'https://example.test/settings#taxship-methods';

        self::assertSame($settings, \TaxmodShipping\WordPress\ShippingMethodStore::createUrl('', 77, 77, $settings));
        self::assertSame('https://example.test/tree', \TaxmodShipping\WordPress\ShippingMethodStore::createUrl('https://example.test/tree', 12, 77, $settings));
        self::assertSame('', \TaxmodShipping\WordPress\ShippingMethodStore::createUrl('', 77, 0, $settings), 'without the role nothing changes');
    }
}
