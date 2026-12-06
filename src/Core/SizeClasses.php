<?php declare(strict_types=1);

namespace TaxmodShipping\Core;

use Taxmod\Core\Renderer\DecimalText;

/**
 * The records of «Versandgrößenklassen» read as {@see SizeClass} (Shop S2), smallest first, and the class a parcel needs.
 *
 * The suggestion (Shop-Konzept: «für gemischte Sendungen Näherung über Volumen mit Füllfaktor»): each piece takes the share
 * of its own class that «Stück je Größenklasse» says (3 per «klein» = a third of «klein»). One kind of piece: the shares must
 * fit the class's volume. Several kinds packed together fill worse: their shares are divided by the fill factor. The pieces'
 * typical weight must not pass the class's heaviest. A piece without a class cannot be judged; then there is no suggestion.
 * Never below the largest class of the pieces themselves (06.12.: the «Kuvert» is the customer's choice, no tracking, never
 * proposed for a piece of «klein»).
 */
final class SizeClasses
{
    public const FILL = 0.8;

    /**
     * @param array<int, array<int, list<string>>> $records class id → relation → values
     * @param array<int, array<int, list<string>>> $parts   the parts they point at (Abmessung and its edges, weights)
     * @return array<int, SizeClass> by volume, smallest first
     */
    public static function of(ShipmentRoles $r, array $records, array $parts): array
    {
        $out = [];

        foreach ($records as $id => $values) {
            $part = static fn (string $role): array => $parts[(int) (($values[$r->optional($role)] ?? [])[0] ?? 0)] ?? [];
            $dimension = $part('size_class_dimension');
            $edge = static fn (string $role): array => $parts[(int) (($dimension[$r->optional($role)] ?? [])[0] ?? 0)] ?? [];
            $out[(int) $id] = new SizeClass(
                (int) $id,
                trim((string) (($values[$r->optional('size_class_name')] ?? [])[0] ?? '')) ?: '#' . $id,
                Packagings::scaled($r, $edge('dimension_length'), -3),
                Packagings::scaled($r, $edge('dimension_width'), -3),
                Packagings::scaled($r, $edge('dimension_height'), -3),
                Packagings::scaled($r, $part('size_class_max_weight'), 0),
                Packagings::scaled($r, $part('size_class_weight'), 0),
                self::amount(DecimalText::typed((string) (($part('size_class_postage')[$r->optional('money_amount')] ?? [])[0] ?? ''))),
            );
        }

        uasort($out, static fn (SizeClass $a, SizeClass $b): int => [$a->volume(), $a->maxGrams, $a->id] <=> [$b->volume(), $b->maxGrams, $b->id]);

        return $out;
    }

    /**
     * @param array<int, SizeClass>                                   $classes smallest first
     * @param list<array{class: ?int, per_class: float, quantity: float}> $pieces  each material: its class, how many fit one, how many go
     */
    public static function suggest(array $classes, array $pieces, float $fill = self::FILL): ?SizeClass
    {
        if ($classes === [] || $pieces === []) {
            return null;
        }

        $volume = 0.0;
        $grams  = 0;
        $kinds  = 0;
        $floor  = 0;
        $order  = array_flip(array_keys($classes));

        foreach ($pieces as $piece) {
            $own = $piece['class'] === null ? null : ($classes[$piece['class']] ?? null);

            if ($own === null || $own->volume() <= 0 || $piece['quantity'] <= 0) {
                if ($piece['quantity'] > 0) {
                    return null;
                }

                continue;
            }

            $floor    = max($floor, $order[$own->id] ?? 0);
            $perClass = max(1.0, $piece['per_class']);
            $volume  += $piece['quantity'] / $perClass * $own->volume();
            $kinds++;
            $grams   += (int) ceil($piece['quantity'] / $perClass * $own->typicalGrams);
        }

        $need = $kinds > 1 ? $volume / max(0.1, min(1.0, $fill)) : $volume;

        foreach (array_slice($classes, $floor, null, true) as $class) {
            if ($class->volume() + 1e-6 >= $need && ($class->maxGrams === 0 || $grams <= $class->maxGrams)) {
                return $class;
            }
        }

        return end($classes) ?: null;
    }

    private static function amount(?string $typed): ?float
    {
        return $typed === null || $typed === '' ? null : (float) $typed;
    }
}
