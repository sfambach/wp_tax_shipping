<?php declare(strict_types=1);

/**
 * Design check 29.12. (G21): the words a choice of «Versandarten» shows (`taxmod_offer_words`, D-1862) take each amount as the
 * modeller shows it — currency from the record — and format nothing themselves; today's price and the next one entered ahead.
 *
 *     php scripts/dev/offer-words-check.php [path/to/wordpress]
 *
 * Builds its own «Versandarten» with prices and money parts (prefix `__`); everything is rolled back by the no-write bracket.
 * Needs the Taxonomy Modeller active (WP_ROOT, TAXMOD_ROOT override the paths).
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';

$modeller = getenv('TAXMOD_ROOT') ?: WP_PLUGIN_DIR . '/wp-taxonomy-modeler';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/beispiel.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\Core\Model\Branch;
use Taxmod\WordPress\ModelDoor;
use TaxmodShipping\WordPress\ShippingMethodStore;

wp_set_current_user(1);

$failed = 0;
$check  = static function (string $what, bool $ok, string $detail = '') use (&$failed): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
    $failed += $ok ? 0 : 1;
};

// The shape the live site has for «Versandarten»: method → prices (parts, «gültig ab») → money (part: amount, unit).
$text  = taxmodSaatKnoten(Branch::DataTypes, 'Text');
$model = (int) get_option('taxmod_branch_' . str_replace('-', '_', Branch::Model->value) . '_id', 0);
$field = static fn (string $ref, string $node, string $name, string $target = '', string $kind = 'composition', string $many = '0..1'): array =>
    ['op' => 'add_field', 'ref' => $ref, 'node' => $node, 'target' => $target === '' ? $text : $target, 'name' => $name, 'kind' => $kind, 'multiplicity' => $many];
$refs = taxmodBeispiel([
    ['op' => 'create_node', 'ref' => 'method', 'name' => '__ow Versandarten', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'price', 'name' => '__ow Preis gültig ab', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'money', 'name' => '__ow Geld', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'currencies', 'name' => '__ow Währungen', 'parent' => $model],
    ['op' => 'create_record', 'ref' => 'eur', 'node' => '@currencies'],
    $field('label', '@method', '__ow Bezeichnung'), $field('service', '@method', '__ow eBay-Code'), $field('carrier', '@method', '__ow Dienst'),
    $field('prices', '@method', '__ow Preise', '@price', 'composition', '0..*'),
    $field('from', '@price', '__ow Gültig ab'), $field('amount', '@price', '__ow Betrag', '@money', 'composition', '0..1'),
    $field('value', '@money', '__ow Wert'), $field('unit', '@money', '__ow Einheit'),
]);

$roles = array_replace_recursive((array) get_option('taxmod_roles', []), [
    'nodes'  => ['shipping_method' => $refs['method'], 'price_valid' => $refs['price']],
    'fields' => ['label' => $refs['label'], 'method_service' => $refs['service'], 'method_carrier' => $refs['carrier'], 'method_prices' => $refs['prices'],
        'price_valid_from' => $refs['from'], 'price_valid_amount' => $refs['amount'], 'money_amount' => $refs['value'], 'money_unit' => $refs['unit']],
    'values' => ['currency_default' => $refs['eur']],
]);
update_option('taxmod_roles', $roles);
(new ReflectionProperty(\Taxmod\WordPress\Roles::class, 'current'))->setValue(null, null);

$door   = ModelDoor::shared();
$priced = static fn (string $ref, string $name, string $code, float $now, float $next): array => [
    ['op' => 'create_record', 'ref' => $ref, 'node' => (string) $refs['method']],
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => [
        (string) $refs['label'] => $name, (string) $refs['service'] => $code,
        (string) $refs['prices'] => [
            'a' => [(string) $refs['from'] => '2026-01-01 00:00:00', (string) $refs['amount'] => ['neu' => [(string) $refs['value'] => number_format($now, 2, '.', ''), (string) $refs['unit'] => (string) $refs['eur']]]],
            'b' => [(string) $refs['from'] => '2027-01-01 00:00:00', (string) $refs['amount'] => ['neu' => [(string) $refs['value'] => number_format($next, 2, '.', ''), (string) $refs['unit'] => (string) $refs['eur']]]],
        ],
    ]],
];
$made = $door->write([
    ...$priced('gross', 'Deutsche Post Brief Groß', 'DE_DEPOST_BRIEF_GROSS', 1.80, 2.35),
    ['op' => 'create_record', 'ref' => 'none', 'node' => (string) $refs['method']],
    ['op' => 'set_values', 'record' => '@none', 'values' => [(string) $refs['label'] => 'Deutsche Post Brief', (string) $refs['service'] => 'DE_DeutschePostBrief']],
]);
$id = array_map('intval', (array) ($made['refs'] ?? []));

$store   = new ShippingMethodStore();
$method  = $store->all()[$id['gross']] ?? null;
$check('the sample method is there', $method !== null && count($method->parts) === 2, json_encode($made));

$byFrom  = array_column($method?->parts ?? [], 'price', 'from');
$shown   = $door->fieldWords(array_values($byFrom), [(int) $refs['amount']])[(int) $refs['amount']] ?? [];
$now     = (string) ($shown[$byFrom['2026-01-01'] ?? 0] ?? '');
$next    = (string) ($shown[$byFrom['2027-01-01'] ?? 0] ?? '');
$check('the modeller has words for both amounts', $now !== '' && $next !== '', json_encode($shown));

$words = (string) (apply_filters(ShippingMethodStore::OFFER_WORDS, [], (int) $refs['method'], [$id['gross'], $id['none']])[$id['gross']] ?? '');
$check('today\'s price as the modeller shows it', str_starts_with($words, $now), $words . ' | ' . $now);
$check('the next price as the modeller shows it', str_contains($words, $next), $words . ' | ' . $next);
$check('nothing formatted by hand: no «1,80 €» unless the modeller says so', ! str_contains($words, number_format_i18n(1.8, 2) . ' €') || str_contains($now, number_format_i18n(1.8, 2) . ' €'), $words);
$none = (string) (apply_filters(ShippingMethodStore::OFFER_WORDS, [], (int) $refs['method'], [$id['none']])[$id['none']] ?? '');
$check('a method without price says so', $none !== '' && ! str_contains($none, '€'), $none);
$check('another node gets no words', apply_filters(ShippingMethodStore::OFFER_WORDS, [], (int) $refs['price'], [$id['gross']]) === []);

echo $failed === 0 ? "\noffer-words-check: all green\n" : "\noffer-words-check: $failed failed\n";
exit($failed === 0 ? 0 : 1);
