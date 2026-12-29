<?php declare(strict_types=1);

namespace TaxmodShipping\WordPress;

use Taxmod\WordPress\ModelDoor;
use TaxmodShipping\Core\SizeClass;
use TaxmodShipping\Core\SizeClasses;

/**
 * The size classes (Shop S2) for other modules, read in three queries whatever their number (CD-7):
 *
 * - `apply_filters('taxmod_shipping_size_classes', null)` → list of {@see SizeClass::toArray()}, smallest first;
 * - `apply_filters('taxmod_shipping_size_class_suggest', null, ['items' => [[material, quantity], …]])` → `['class' => id|0,
 *   'classes' => [id => name]]`: the class a parcel of these materials needs ({@see SizeClasses::suggest()}); 0 when a material
 *   has no class or the model has none.
 *
 * Without the role «size_class» both answer what came in.
 */
final class SizeClassStore
{
    public const CLASSES = 'taxmod_shipping_size_classes';
    public const SUGGEST = 'taxmod_shipping_size_class_suggest';

    /** @var array<int, SizeClass>|null */
    private ?array $all = null;

    public static function register(): void
    {
        add_filter(self::CLASSES, static fn (mixed $previous): mixed => is_array($previous) || ShipmentStore::roles()->optional('size_class') === 0
            ? $previous
            : array_values(array_map(static fn (SizeClass $c): array => $c->toArray(), (new self())->all())), 10, 1);
        add_filter(self::SUGGEST, static function (mixed $previous, mixed $args = []): mixed {
            if (is_array($previous) || ShipmentStore::roles()->optional('size_class') === 0 || ! is_array($args)) {
                return $previous;
            }

            $items = [];
            foreach ((array) ($args['items'] ?? []) as $item) {
                if (is_array($item) && (int) ($item[0] ?? 0) > 0 && (float) ($item[1] ?? 0) > 0) {
                    $items[(int) $item[0]] = ($items[(int) $item[0]] ?? 0.0) + (float) $item[1];
                }
            }

            $store = new self();

            return ['class' => $store->suggest($items)?->id ?? 0, 'classes' => array_map(static fn (SizeClass $c): string => $c->name, $store->all())];
        }, 10, 2);
    }

    /** @return array<int, SizeClass> smallest first */
    public function all(): array
    {
        if ($this->all !== null) {
            return $this->all;
        }

        $r = ShipmentStore::roles();
        $node = $r->optional('size_class');

        if ($node === 0) {
            return $this->all = [];
        }

        $door = ModelDoor::shared();
        $records = $door->records($node);
        $parts = self::pointedAt($records, [$r->optional('size_class_dimension'), $r->optional('size_class_max_weight'), $r->optional('size_class_weight'), $r->optional('size_class_postage')]);
        $parts = $parts === [] ? [] : $door->valuesOf($parts);
        $edges = self::pointedAt($parts, [$r->optional('dimension_length'), $r->optional('dimension_width'), $r->optional('dimension_height')]);
        $parts += $edges === [] ? [] : $door->valuesOf($edges);

        return $this->all = SizeClasses::of($r, $records, $parts);
    }

    /** @param array<int, float> $items material → pieces */
    public function suggest(array $items): ?SizeClass
    {
        $r = ShipmentStore::roles();
        $classField = $r->optional('material_size_class');
        $countField = $r->optional('material_size_count');

        if ($items === [] || $classField === 0) {
            return null;
        }

        $door = ModelDoor::shared();
        $values = $door->valuesOf(array_keys($items));
        // «Stück je Größenklasse» is the data element «Anzahl», a unit value (D-1656): its amount through the modeller.
        $counts = $countField === 0 ? [] : $door->amountsOf(array_keys($items), [$countField]);
        $pieces = [];

        foreach ($items as $material => $quantity) {
            $class = (int) (($values[$material][$classField] ?? [])[0] ?? 0);
            $per = (float) ($counts[$material][$countField] ?? 1.0);
            $pieces[] = ['class' => $class > 0 ? $class : null, 'per_class' => $per, 'quantity' => $quantity];
        }

        return SizeClasses::suggest($this->all(), $pieces);
    }

    /**
     * @param array<int, array<int, list<string>>> $rows
     * @param list<int>                            $fields
     * @return list<int>
     */
    private static function pointedAt(array $rows, array $fields): array
    {
        $ids = [];
        foreach ($rows as $values) {
            foreach (array_filter($fields) as $field) {
                $ids[] = (int) (($values[$field] ?? [])[0] ?? 0);
            }
        }

        return array_values(array_unique(array_filter($ids)));
    }
}
