<?php declare(strict_types=1);

namespace TaxmodShipping\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodShipping\Core\MethodRates;
use TaxmodShipping\Core\Rate;

/** 2.0 G4: a shipping method meets the carriers' rates at its carrier. */
final class MethodRatesTest extends TestCase
{
    public function testAMethodNamesItsCarrierByEbaysCodeBeforeItsName(): void
    {
        self::assertSame('post', MethodRates::carrierOf('DE_DEPOST_BRIEF_GROSS', 'DHL'));
        self::assertSame('post', MethodRates::carrierOf('DE_DPBuecherWarensendung', ''));
        self::assertSame('dhl', MethodRates::carrierOf('DHL_DE_PAKET_BIS_5', ''));
        self::assertSame('dhl', MethodRates::carrierOf('DE_DHLPackchen', ''));
        self::assertSame('dhl', MethodRates::carrierOf('', 'DHL Paket'));
        self::assertSame('post', MethodRates::carrierOf('', 'Deutsche Post'));
        self::assertSame('', MethodRates::carrierOf('DE_HermesPaket', 'Hermes'));
    }

    public function testTheRatesOfTheMethodsCarrierComeFirstEachPartInItsOrder(): void
    {
        $dhlS  = new Rate('dhl', 'S', 'Päckchen S', 419, true, 0);
        $brief = new Rate('post', 'GB', 'Großbrief', 180, false, 0);
        $dhlP  = new Rate('dhl', 'P2', 'Paket 2 kg', 619, true, 500);
        $maxi  = new Rate('post', 'MB', 'Maxibrief', 290, false, 0);
        $rates = [$brief, $maxi, $dhlS, $dhlP];

        self::assertSame([$dhlS, $dhlP, $brief, $maxi], MethodRates::first($rates, 'dhl'));
        self::assertSame($rates, MethodRates::first($rates, ''));
        self::assertTrue(MethodRates::fits($dhlS, 'dhl'));
        self::assertFalse(MethodRates::fits($brief, 'dhl'));
        self::assertFalse(MethodRates::fits($brief, ''));
    }
}
