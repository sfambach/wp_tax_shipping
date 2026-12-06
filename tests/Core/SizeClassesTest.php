<?php declare(strict_types=1);

namespace TaxmodShipping\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodShipping\Core\ShipmentRoles;
use TaxmodShipping\Core\SizeClass;
use TaxmodShipping\Core\SizeClasses;

/** Shop S2: size classes klein/mittel/groß and the class a parcel needs. */
final class SizeClassesTest extends TestCase
{
    private const IDS = ['fields' => ['size_class_name' => 1, 'size_class_dimension' => 2, 'size_class_max_weight' => 3, 'size_class_weight' => 4,
        'size_class_postage' => 5, 'dimension_length' => 6, 'dimension_width' => 7, 'dimension_height' => 8, 'money_amount' => 9, 'unit_prefix' => 10], 'values' => ['prefix_centi' => 50]];

    /** @return array<int, SizeClass> */
    private static function classes(): array
    {
        return [
            11 => new SizeClass(11, 'klein', 220, 150, 20, 500, 50, 2.90),
            12 => new SizeClass(12, 'mittel', 270, 220, 40, 1000, 150, 3.90),
            13 => new SizeClass(13, 'groß', 370, 290, 100, 2000, 400, 5.90),
        ];
    }

    public function testReadsTheRecordsSmallestFirst(): void
    {
        $r = new ShipmentRoles(static fn (string $g, string $k): ?int => self::IDS[$g][$k] ?? null);
        $classes = SizeClasses::of($r, [
            21 => [1 => ['groß'], 2 => ['100']],
            20 => [1 => ['klein'], 2 => ['101'], 3 => ['110'], 5 => ['111']],
        ], [
            100 => [6 => ['200'], 7 => ['201'], 8 => ['202']],
            101 => [6 => ['203'], 7 => ['204'], 8 => ['205']],
            200 => [9 => ['37'], 10 => ['50']], 201 => [9 => ['29'], 10 => ['50']], 202 => [9 => ['10'], 10 => ['50']],
            203 => [9 => ['21,5'], 10 => ['50']], 204 => [9 => ['15'], 10 => ['50']], 205 => [9 => ['0,5'], 10 => ['50']],
            110 => [9 => ['500']],
            111 => [9 => ['2,90']],
        ]);

        self::assertSame([20, 21], array_keys($classes));
        self::assertSame('klein', $classes[20]->name);
        self::assertSame(215 * 150 * 5, $classes[20]->volume());
        self::assertSame(500, $classes[20]->maxGrams);
        self::assertSame(2.90, $classes[20]->postage);
        self::assertNull($classes[21]->postage);
    }

    public function testOneKindFillsItsClassExactly(): void
    {
        // Three fit one «klein»: three go as «klein», four need the next.
        self::assertSame('klein', SizeClasses::suggest(self::classes(), [['class' => 11, 'per_class' => 3, 'quantity' => 3]])?->name);
        self::assertSame('mittel', SizeClasses::suggest(self::classes(), [['class' => 11, 'per_class' => 3, 'quantity' => 4]])?->name);
    }

    public function testMixedPiecesPackWorse(): void
    {
        // Two halves of «klein» of two kinds: 660 cm³ / 0.8 > «klein» → «mittel».
        self::assertSame('mittel', SizeClasses::suggest(self::classes(), [
            ['class' => 11, 'per_class' => 2, 'quantity' => 1],
            ['class' => 11, 'per_class' => 2, 'quantity' => 1],
        ])?->name);
    }

    public function testTooHeavyGoesUpTooMuchStaysLargest(): void
    {
        self::assertSame('groß', SizeClasses::suggest(self::classes(), [['class' => 13, 'per_class' => 1, 'quantity' => 5]])?->name);
        // Fits «klein» by volume, but its typical 150 g pass the 100 g of «klein».
        $heavy = [11 => new SizeClass(11, 'klein', 220, 150, 20, 100, 150, null), 12 => new SizeClass(12, 'mittel', 270, 220, 40, 1000, 0, null)];
        self::assertSame('mittel', SizeClasses::suggest($heavy, [['class' => 11, 'per_class' => 1, 'quantity' => 1]])?->name);
    }

    public function testNeverBelowThePiecesOwnClass(): void
    {
        // A fifth of «klein» fits the envelope by volume, but a piece of «klein» goes as «klein» (06.12.).
        $classes = [10 => new SizeClass(10, 'Kuvert', 220, 110, 5, 500, 20, 1.00)] + self::classes();
        self::assertSame('klein', SizeClasses::suggest($classes, [['class' => 11, 'per_class' => 5, 'quantity' => 1]])?->name);
        self::assertSame('Kuvert', SizeClasses::suggest($classes, [['class' => 10, 'per_class' => 5, 'quantity' => 1]])?->name);
    }

    public function testNoClassNoSuggestion(): void
    {
        self::assertNull(SizeClasses::suggest(self::classes(), [['class' => null, 'per_class' => 1, 'quantity' => 1]]));
        self::assertNull(SizeClasses::suggest([], [['class' => 11, 'per_class' => 1, 'quantity' => 1]]));
    }
}
