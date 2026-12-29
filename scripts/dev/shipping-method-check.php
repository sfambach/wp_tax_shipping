<?php declare(strict_types=1);

/**
 * 2.0 G4 (Stefan 27.12., card «Ja, in 2.0 bauen»): the shipping method at the parcel — «Versandart» in the parcel form, preset
 * from the sale the page was opened for, and the rates of its carrier first and marked, with its postage above them.
 *
 *     php scripts/dev/shipping-method-check.php [path/to/wordpress]
 *
 * Stands in for the carriers and the sales module with their filters and gives the page two methods; nothing is written.
 * Needs the Taxonomy Modeller active (WP_ROOT, TAXMOD_ROOT override the paths). On main the checks are red.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
// Only this module's classes from here: the modeller's are the site's, not the copy under vendor/.
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'TaxmodShipping\\')) {
        require_once __DIR__ . '/../../src/' . str_replace('\\', '/', substr($class, strlen('TaxmodShipping\\'))) . '.php';
    }
});

use TaxmodShipping\Core\Parcel;
use TaxmodShipping\Core\ShippingMethod;
use TaxmodShipping\WordPress\Plugin;
use TaxmodShipping\WordPress\ShippingPage;

wp_set_current_user(1);

$bad   = 0;
$check = static function (string $what, bool $ok, string $seen = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $seen === '' ? '' : ' — ' . $seen) . "\n";
    $bad += $ok ? 0 : 1;
};

if (! method_exists(ShippingPage::class, 'url') || ! (new ReflectionClass(ShippingPage::class))->hasMethod('methodRow')) {
    echo "  FAIL the page has no shipping method\n";
    exit(1);
}

$brief = new ShippingMethod(9001, 'Großbrief', 'DE_DEPOST_BRIEF_GROSS', 'Deutsche Post', [['from' => '2026-01-01', 'amount' => 1.8]]);
$paket = new ShippingMethod(9002, 'DHL Paket 2 kg', 'DHL_DE_PAKET_BIS_2', 'DHL', [['from' => '2026-01-01', 'amount' => 6.19]]);
$hermes = new ShippingMethod(9003, 'Hermes Päckchen', 'DE_HermesPackchen', 'Hermes', []);

add_filter(Plugin::RATES, static fn (): array => [
    ['carrier' => 'post', 'product' => 'GB', 'name' => 'Großbrief', 'price_cents' => 180],
    ['carrier' => 'dhl', 'product' => 'PS', 'name' => 'Päckchen S', 'price_cents' => 419, 'tracked' => true],
    ['carrier' => 'dhl', 'product' => 'P2', 'name' => 'Paket 2 kg', 'price_cents' => 619, 'tracked' => true],
]);
add_filter(ShippingPage::SALE_METHOD, static fn (mixed $previous, mixed $sale): int => (int) $sale === 77 ? 9002 : 0, 10, 2);

$page = new ShippingPage();
(new ReflectionProperty($page, 'methods'))->setValue($page, [9001 => $brief, 9002 => $paket, 9003 => $hermes]);
$call = static fn (string $name, mixed ...$args): mixed => (new ReflectionMethod($page, $name))->invoke($page, ...$args);

$_GET = $_REQUEST = ['sale' => '77'];
$check('opened for a sale, the parcel goes by the sale\'s method', $call('method', [])?->id === 9002);
$row = $call('methodRow', []);
$check('the parcel form offers «Versandart» with the sale\'s method taken', ($row[0]['control'] ?? '') !== '' && str_contains($row[0]['control'], 'name="method"')
    && preg_match('/<input type="radio" name="method" value="9002"[^>]*checked/', $row[0]['control']) === 1);
$check('a method chosen in the form wins over the sale\'s', $call('method', ['method' => '9001'])?->id === 9001);
$check('«none» chosen in the form stays none', $call('method', ['method' => '']) === null);

$parcel = new Parcel(500, 20, 15, 5);
$html   = $call('offers', $parcel, $paket);
$table  = substr($html, (int) strpos($html, '<table'));
$at     = static fn (string $word): int => (int) strpos($table, $word);
$check('the rates of the method\'s carrier come first, cheapest first among them', $at('Päckchen S') > 0 && $at('Päckchen S') < $at('Paket 2 kg') && $at('Paket 2 kg') < $at('Großbrief'));
$check('… and are marked as fitting it', substr_count($html, 'fits the shipping method') + substr_count($html, 'passt zur Versandart') === 2);
$check('the cheapest stays marked cheapest', str_contains($html, 'cheapest') || str_contains($html, 'günstigster'));
$check('above the rates: the method and its postage', str_contains($html, 'DHL Paket 2 kg') && str_contains($html, '6,19'));
$none = $call('offers', $parcel, $hermes);
$check('a method whose carrier has no service here says so and shows all rates', str_contains($none, 'Hermes Päckchen') && substr_count($none, 'fits the shipping method') + substr_count($none, 'passt zur Versandart') === 0);
$plain = $call('offers', $parcel, null);
$check('without a method the rates stay as before', ! str_contains($plain, 'fits the shipping method') && ! str_contains($plain, 'passt zur Versandart') && strpos($plain, 'Großbrief', (int) strpos($plain, '<table')) < strpos($plain, 'Päckchen S'));

$_GET = $_REQUEST = [];
echo $bad === 0 ? "\nall green\n" : "\n$bad red\n";
exit($bad === 0 ? 0 : 1);
