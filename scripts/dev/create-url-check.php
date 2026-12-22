<?php declare(strict_types=1);

/**
 * Stefan 22.12. («versandart + macht nix»): the «+» of a chooser of «Versandarten» leads to Einstellungen › Versand, where the
 * methods are taken over from eBay — the modeller's `taxmod_record_create_url` (D-1666) answers the settings section for the
 * node of the role «shipping_method», every other node keeps what came in.
 *
 *     php scripts/dev/create-url-check.php [path/to/wordpress]
 *
 * Runs in a local WordPress inside the modeller's no-write bracket: nothing survives the run.
 * Needs the Taxonomy Modeller active (WP_ROOT, TAXMOD_ROOT override the paths).
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodShipping\WordPress\SettingsPage;
use TaxmodShipping\WordPress\ShipmentStore;
use TaxmodShipping\WordPress\ShippingMethodStore;

wp_set_current_user(1);

$failed = 0;
$check = static function (string $what, bool $ok) use (&$failed): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    $failed += $ok ? 0 : 1;
};

$methods = ShipmentStore::roles()->optional('shipping_method');

// A test site without «Versandarten» (the seed brings none): inside the bracket a node is made for it (rolled back).
if ($methods === 0) {
    // Node 1 is the model's root; the stand-in goes below its first child, as a module's list would.
    $door   = \Taxmod\WordPress\ModelDoor::shared();
    $parent = (int) (array_key_first($door->children(1)) ?? 1);
    $node   = $door->createChild($parent, 'Versandarten (create-url-check)');
    \Taxmod\WordPress\ModelDoor::adoptRoles(['nodes' => ['shipping_method' => $node]]);
    $methods = ShipmentStore::roles()->optional('shipping_method');
}

$expected = SettingsPage::url() . '#taxship-methods';

$check('the role «shipping_method» names a node', $methods > 0);
$check('the filter is registered before the stock module\'s fallback', has_filter(ShippingMethodStore::CREATE_URL) !== false);
$check('«+» at «Versandarten» leads to Einstellungen › Versand', apply_filters(ShippingMethodStore::CREATE_URL, '', $methods, 'taxmod-lager-modul') === $expected);

$other = $methods + 1;
$check('another node keeps what came in', apply_filters(ShippingMethodStore::CREATE_URL, 'https://example.test/kept', $other, 'taxmod-lager-modul') === 'https://example.test/kept');

$html = (new SettingsPage())->render();
$check('Einstellungen › Versand carries the anchor id="taxship-methods"', str_contains($html, 'id="taxship-methods"'));

echo $failed === 0 ? "create-url-check: all ok\n" : "create-url-check: {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
