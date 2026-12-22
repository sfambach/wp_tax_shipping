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
    }

    public function testTariffsByTheProductInTheName(): void
    {
        self::assertSame([['from' => '2026-01-01', 'amount' => 1.8], ['from' => '2027-01-01', 'amount' => 2.35]], ShippingMethods::tariffFor('Deutsche Post Großbrief'));
        self::assertSame(5.0, ShippingMethods::tariffFor('Deutsche Post Maxibrief')[1]['amount']);
        self::assertSame(4.49, ShippingMethods::tariffFor('DHL Päckchen')[1]['amount']);
        self::assertSame([['from' => '2026-01-01', 'amount' => 6.19], ['from' => '2027-01-01', 'amount' => 6.19]], ShippingMethods::tariffFor('DHL Paket'));
        self::assertSame([], ShippingMethods::tariffFor('DPD Classic'));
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
