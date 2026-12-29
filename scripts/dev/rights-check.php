<?php declare(strict_types=1);
/**
 * Shipping checks its own rights (D-1585 step 3, D-1586): the shipping page and its acts need ship, its settings configure,
 * and no old right is left.
 *
 *     php scripts/dev/rights-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller ab 0.2.237 active (WP_ROOT, TAXMOD_ROOT override the paths).
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\WordPress\Rights;
use TaxmodShipping\WordPress\ShippingRights;

$bad = 0;
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

$old = 0;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../../src', FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->getExtension() === 'php') {
        $old += preg_match_all('/\'manage_options\'|\bModeller::CAPABILITY\b|Plugin::CAPABILITY\b/', (string) file_get_contents($file->getPathname()));
    }
}
$pruefe($old === 0, "no old right left in src ($old)");

$pages = array_column((array) apply_filters('taxmod_logistics_pages', []), 'capability', 'area');
$pruefe(($pages['outbound'] ?? '') === ShippingRights::SHIP, 'the shipping page asks ship');
$pruefe(($pages['settings'] ?? '') === Rights::CONFIGURE, 'the shipping settings ask configure');

Rights::ensureRoles();
$user   = static fn (string $login, string $role): int => (int) wp_insert_user(['user_login' => $login, 'user_pass' => wp_generate_password(), 'role' => $role]);
$seller = $user('__vr_sales', 'taxmod_sales');
$stock  = $user('__vr_stock', 'taxmod_stock');
$pruefe(user_can($seller, ShippingRights::SHIP) && ! user_can($stock, ShippingRights::SHIP), 'the sales role ships, the stock role does not');
$pruefe(isset(Rights::all()[ShippingRights::SHIP]), 'D-1632: the right «Versand» comes from this module');

echo $bad === 0 ? "\nAll green.\n" : "\n$bad failed.\n";
exit($bad === 0 ? 0 : 1);
