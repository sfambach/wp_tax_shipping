<?php declare(strict_types=1);

namespace TaxmodShipping\Core;

/**
 * Nacht-Review 12.12., Nr. 10 (D-1377): the view of the Versand page an act of a label goes back to — the one it came from.
 * The page has three: the front, «Alle Etiketten» (`view=labels`) and one label (`label=<id>`).
 */
final class LabelView
{
    /**
     * @param array<array-key, mixed> $from the query of the page the act came from
     * @param bool $gone the shipment was removed: its single view is no more, the list of all is the way back
     * @return array<string, string|int> the query of the view to show next; empty for the front
     */
    public static function after(array $from, bool $gone = false): array
    {
        $label = is_scalar($from['label'] ?? null) ? max(0, (int) $from['label']) : 0;

        if ($label > 0 && ! $gone) {
            return ['label' => $label];
        }

        return $label > 0 || ($from['view'] ?? '') === 'labels' ? ['view' => 'labels'] : [];
    }
}
