<?php declare(strict_types=1);

/**
 * 22.12. («Es fehlen Preise»): the shipping methods' prices against real WordPress — (1) «Take over from eBay» fills the prices
 * of a method that has none and leaves a method with prices as it is; (2) «Correct preset prices» changes only prices that are
 * still exactly what the seeding by name wrote, a price changed by hand stays; (3) where the code has no tariff the guessed price
 * parts are really removed, and undo_act brings them back.
 *
 *     php scripts/dev/method-prices-check.php [path/to/wordpress]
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
    ['op' => 'create_node', 'ref' => 'method', 'name' => '__mp Versandarten', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'price', 'name' => '__mp Preis gültig ab', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'money', 'name' => '__mp Geld', 'parent' => $model],
    ['op' => 'create_node', 'ref' => 'currencies', 'name' => '__mp Währungen', 'parent' => $model],
    ['op' => 'create_record', 'ref' => 'eur', 'node' => '@currencies'],
    $field('label', '@method', '__mp Bezeichnung'), $field('service', '@method', '__mp eBay-Code'), $field('carrier', '@method', '__mp Dienst'),
    $field('prices', '@method', '__mp Preise', '@price', 'composition', '0..*'),
    $field('from', '@price', '__mp Gültig ab'), $field('amount', '@price', '__mp Betrag', '@money', 'composition', '0..1'),
    $field('value', '@money', '__mp Wert'), $field('unit', '@money', '__mp Einheit'),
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
    // A method already there without any price (the live letters after the first takeover).
    ['op' => 'create_record', 'ref' => 'gross', 'node' => (string) $refs['method']],
    ['op' => 'set_values', 'record' => '@gross', 'values' => [(string) $refs['label'] => 'Deutsche Post Brief Groß', (string) $refs['service'] => 'DE_DEPOST_BRIEF_GROSS']],
    // As the seeding by name wrote them before 22.12.
    ...$priced('ten', 'DHL Paket bis 10 kg', 'DHL_DE_PAKET_BIS_10', 6.19, 6.19),
    ...$priced('age', 'DHL Paket bis 2 kg mit Alterssichtprüfung ab 18 Jahre', 'DHL_DE_PAKET_ALTERSSICHT18_2', 6.19, 6.19),
    // Seeded the same way, then changed by hand: 2027 at 6,99 €.
    ...$priced('hand', 'DHL Paket bis 20 kg', 'DHL_DE_PAKET_BIS_20', 6.19, 6.99),
    // A method with prices of its own: the takeover leaves them.
    ...$priced('kompakt', 'Deutsche Post Brief Kompakt', 'DE_DEPOST_BRIEF_KOMPAKT', 1.00, 1.00),
]);
$id = array_map('intval', (array) ($made['refs'] ?? []));

$prices = static function (int $method): array {
    $all = (new ShippingMethodStore())->all();

    return isset($all[$method]) ? array_column($all[$method]->prices, 'amount', 'from') : ['missing' => true];
};
$expect = static fn (float $now, float $next): array => ['2026-01-01' => $now, '2027-01-01' => $next];

$check('the sample methods are there', count(array_filter($id)) >= 5 && count((new ShippingMethodStore())->all()) === 5, json_encode($made));

echo "\n== (1) Übernehmen füllt leere Preise, vorhandene bleiben ==\n";
$services = [
    'DE_DEPOST_BRIEF_GROSS'   => ['name' => 'Deutsche Post Brief Groß', 'carrier' => 'DeutschePost'],
    'DE_DEPOST_BRIEF_KOMPAKT' => ['name' => 'Deutsche Post Brief Kompakt', 'carrier' => 'DeutschePost'],
    'DHL_DE_PAKET_BIS_10'     => ['name' => 'DHL Paket bis 10 kg', 'carrier' => ''],
    'DHL_DE_PAKET_BIS_5'      => ['name' => 'DHL Paket bis 5 kg', 'carrier' => ''],
    'DE_DHLExpress'           => ['name' => 'DHL Express', 'carrier' => 'DHL'],
];
$n = (new ShippingMethodStore())->seed($services);
$check('one filled, two made', $n === 3, (string) $n);
$check('the Großbrief without price now has 1,80 € / 2,35 €', $prices($id['gross']) === $expect(1.8, 2.35), json_encode($prices($id['gross'])));
$check('the Kompaktbrief keeps its own 1,00 €', $prices($id['kompakt']) === $expect(1.0, 1.0), json_encode($prices($id['kompakt'])));
$check('the 10-kg parcel with (wrong) prices is not touched by the takeover', $prices($id['ten']) === $expect(6.19, 6.19), json_encode($prices($id['ten'])));
$byCode = [];

foreach ((new ShippingMethodStore())->all() as $method) {
    $byCode[$method->service] = $method;
}

$check('the new 5-kg parcel has 7,69 € / 7,69 €', isset($byCode['DHL_DE_PAKET_BIS_5']) && array_column($byCode['DHL_DE_PAKET_BIS_5']->prices, 'amount', 'from') === $expect(7.69, 7.69));
$check('the new DHL Express has no price (no tariff on record)', isset($byCode['DE_DHLExpress']) && $byCode['DE_DHLExpress']->prices === []);
$check('a second takeover changes nothing', (new ShippingMethodStore())->seed($services) === 0);

echo "\n== (2) Korrigieren: nur exakt alt vorbelegte Preise ==\n";
$listed = array_map(static fn (array $c): int => $c['method']->id, (new ShippingMethodStore())->corrections());
sort($listed);
$wanted = [$id['ten'], $id['age']];
sort($wanted);
$check('listed: the 10-kg parcel and the age-check parcel, not the one changed by hand', $listed === $wanted, json_encode($listed));
$agePrices = array_column((new ShippingMethodStore())->all()[$id['age']]->parts, 'price');

$lastAct = static fn (): int => (int) $GLOBALS['wpdb']->get_var('SELECT MAX(change_group_id) FROM ' . \Taxmod\WordPress\Persistence\Schema::table('changelog'));
$before  = $lastAct();
$count   = (new ShippingMethodStore())->correct();
$act     = $lastAct();
$check('two methods corrected in one act', $count === 2 && $act > $before, $count . ' / act ' . $before . ' → ' . $act);
$check('the 10-kg parcel now 10,49 € / 11,49 €', $prices($id['ten']) === $expect(10.49, 11.49), json_encode($prices($id['ten'])));
$check('the 20-kg parcel changed by hand keeps 6,19 € / 6,99 €', $prices($id['hand']) === $expect(6.19, 6.99), json_encode($prices($id['hand'])));
$check('nothing left to correct', (new ShippingMethodStore())->corrections() === []);

echo "\n== (3) ohne Tarif: Preis-Teile weg, undo_act holt sie zurück ==\n";
$check('the age-check parcel has no price any more', $prices($id['age']) === [], json_encode($prices($id['age'])));
$gone = $door->valuesOf($agePrices);
$check('… its price records are removed, not only unlinked', count($agePrices) === 2 && array_filter($gone) === [], json_encode($gone));

$door->undo($act);
$check('undo_act: the age-check parcel has its 6,19 € / 6,19 € again', $prices($id['age']) === $expect(6.19, 6.19), json_encode($prices($id['age'])));
$check('undo_act: the 10-kg parcel is back at 6,19 € / 6,19 €', $prices($id['ten']) === $expect(6.19, 6.19), json_encode($prices($id['ten'])));

echo $failed === 0 ? "\nmethod-prices-check: all ok\n" : "\nmethod-prices-check: {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
