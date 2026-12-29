<?php declare(strict_types=1);

namespace TaxmodShipping\WordPress;

use Taxmod\WordPress\Rights;

/**
 * The right «Versand»: the module's own, not the modeller's (D-1585, D-1632). The role that carries it, «Versand/Verkauf»,
 * comes with the sales module. Touched only once the modeller is loaded.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/rechte/umzug.md
 */
final class ShippingRights
{
    public const SHIP = 'taxmod_ship';

    public static function boot(): void
    {
        add_filter(Rights::FILTER, static fn (array $rights): array => $rights + [self::SHIP => __('Shipping', 'taxmod-shipping')]);
    }
}
