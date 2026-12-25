<?php declare(strict_types=1);

/**
 * Stefan 21.12. («gleiche Darstellung = gleicher Baustein», G23): the shipping page and its «All labels» view are the page kind
 * «list» (Screen::list) – one masthead, every part a section card of its own with the modeller's heading, no script or style
 * inside the markup – and the module asks for the modeller that brings Screen::list sections (0.2.438).
 *
 *     php scripts/dev/screen-list-check.php [path/to/wordpress]
 *
 * Renders the real page in a local WordPress inside the modeller's no-write bracket: nothing survives the run.
 * Needs the Taxonomy Modeller active (WP_ROOT, TAXMOD_ROOT override the paths).
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodShipping\WordPress\Plugin;
use TaxmodShipping\WordPress\ShippingPage;

wp_set_current_user(1);

$failed = 0;
$check = static function (string $what, bool $ok) use (&$failed): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    $failed += $ok ? 0 : 1;
};

// The rendered page reads the same either way; the source says which building block draws it (design guard G23).
$source = (string) file_get_contents(__DIR__ . '/../../src/WordPress/ShippingPage.php');
$check('ShippingPage draws its page with Screen::list, not ListPage::page', str_contains($source, 'Screen::list(') && ! str_contains($source, 'ListPage::page('));
$check('MIN_MODELLER asks for Screen::list sections (>= 0.2.438)', version_compare(Plugin::MIN_MODELLER, '0.2.438', '>='));

foreach (['front' => [], 'all labels' => ['view' => 'labels']] as $name => $query) {
    $_GET = $query;
    $html = (new ShippingPage())->render();

    $check($name . ': exactly one masthead', substr_count($html, 'taxmod-masthead-card') === 1);
    $check($name . ': parts are section cards', preg_match_all('~<section class="taxmod-page-section taxmod-card">~', $html) >= 1);
    $check($name . ': every section card starts with the modeller heading or a notice', preg_match_all('~<section class="taxmod-page-section taxmod-card">(?!<h2>|<div class="notice)~', $html) === 0);
    $check($name . ': no <script> or <style> inside the markup (G3)', ! preg_match('~<(script|style)\b~i', $html));
}

$_GET = [];
$html = (new ShippingPage())->render();
$check('front: «Shipment» and «Labels» are sections', str_contains($html, '<h2>' . esc_html__('Shipment', 'taxmod-shipping') . '</h2>') && str_contains($html, '<h2>' . esc_html__('Labels', 'taxmod-shipping') . '</h2>'));

echo $failed === 0 ? "screen-list-check: all ok\n" : "screen-list-check: {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
