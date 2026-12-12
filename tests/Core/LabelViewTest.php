<?php declare(strict_types=1);

namespace TaxmodShipping\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodShipping\Core\LabelView;

/** Nacht-Review 12.12., Nr. 10: an act of a label goes back to the view it came from. */
final class LabelViewTest extends TestCase
{
    public function testAnActGoesBackToTheViewItCameFrom(): void
    {
        self::assertSame([], LabelView::after(['page' => 'taxmod-lager-modul', 'module' => 'taxmod-versand']));
        self::assertSame(['view' => 'labels'], LabelView::after(['view' => 'labels']));
        self::assertSame(['label' => 12], LabelView::after(['label' => '12']));
    }

    public function testARemovedShipmentLeavesItsSingleViewForTheListOfAll(): void
    {
        self::assertSame(['view' => 'labels'], LabelView::after(['label' => '12'], true));
        self::assertSame(['view' => 'labels'], LabelView::after(['view' => 'labels'], true));
        self::assertSame([], LabelView::after([], true));
    }

    public function testWhatIsNoViewOfThePageLeadsToTheFront(): void
    {
        self::assertSame([], LabelView::after(['view' => 'other', 'label' => ['x']]));
        self::assertSame([], LabelView::after(['label' => '-3']));
    }
}
