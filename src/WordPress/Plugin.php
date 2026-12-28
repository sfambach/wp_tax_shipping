<?php declare(strict_types=1);

namespace TaxmodShipping\WordPress;

use TaxmodShipping\Core\ShippingError;
use Taxmod\WordPress\Admin\ListPage;

/**
 * The boundary: the pages «Warenausgang › Versand» and «Einstellungen › Versand» inside the logistics frame (D-1496, no
 * menu item of its own) and their admin-post acts. It wires WordPress to the core and decides nothing.
 *
 * ```mermaid
 * flowchart LR
 *   S["Versand page"] -->|apply_filters taxmod_shipping_rates| C["carrier modules (DHL …)"]
 *   S -->|click «Kaufen»| B["taxmod_shipping_buy"] --> C
 *   S -->|click «Status»| T["taxmod_shipping_status"] --> C
 *   S -->|click «Drucken»| L["taxmod_shipping_label"] --> C
 *   L --> Q["ModelDoor::queuePrint"]
 * ```
 *
 * @see docs/konzept.md
 */
final class Plugin
{
    public const VERSION      = '1.9.3';

    /**
     * The oldest modeller this release stands on (U3, W1-07): the gate asks it and the notice names it, so the two cannot drift.
     * A plain string — read before the modeller is loaded, it must name none of its classes (outage of 26.11.2026).
     *
     * R12 (D-1661): ListPage::button icon/action, iconButton attributes; R1 (D-1501): DecimalText::typed;
     * Screen, Bar, Table and StatusBar with 0.2.313 (D-1665).
     */
    public const MIN_MODELLER = '1.9.11'; // Einstellungen › Prozesse (D-1861); D-1862: taxmod_offer_words (prices and formats in the choice of «Versandarten»). Logistik 1.0: every logistics module needs Modeller 1.0. Before: Screen::list sections since 0.2.438 (wp-taxonomy-modeler#892).

    public const SLUG         = 'taxmod-versand';
    public const SETTINGS     = 'taxmod-versand-einstellungen';

    public const RATES  = 'taxmod_shipping_rates';
    public const BUY    = 'taxmod_shipping_buy';
    public const STATUS = 'taxmod_shipping_status';
    public const LABEL  = 'taxmod_shipping_label';
    public const CARRIERS = 'taxmod_shipping_carriers';

    /**
     * Stefan 28.12.2026: `apply_filters('taxmod_shipping_numbers_of_sales', [], list<int> $sales)` → sale id → ['carrier' => code,
     * 'numbers' => list<string>], what a channel module reports when the sales module hands a parcel over.
     */
    public const NUMBERS_OF_SALES = 'taxmod_shipping_numbers_of_sales';

    public static function boot(): void
    {
        add_action('plugins_loaded', static function (): void {
            if (! self::modellerFits()) {
                add_action('admin_notices', static function (): void {
                    print '<div class="notice notice-warning"><p><strong>Taxmod Versand:</strong> ' . esc_html(sprintf(
                        /* translators: %s: the oldest Taxonomy Modeller version this release needs */
                        __('needs the Taxonomy Modeller %s or newer.', 'taxmod-shipping'),
                        self::MIN_MODELLER
                    )) . '</p></div>';
                });

                return;
            }

            // D-1632: the right «Versand» is this module's, not the modeller's.
            ShippingRights::boot();
            add_filter('taxmod_logistics_pages', self::pages(...));
            // A site without the shipment roles answers what it was given: «Übergeben» must not stop on a missing role.
            add_filter(self::NUMBERS_OF_SALES, static function (mixed $given, mixed $sales = []): array {
                $given = is_array($given) ? $given : [];

                if (! is_array($sales) || $sales === []) {
                    return $given;
                }

                try {
                    return (new ShipmentStore())->numbersOfSales(array_values(array_filter(array_map('intval', $sales))));
                } catch (ShippingError) {
                    return $given;
                }
            }, 10, 2);
            Contacts::register();
            LetterPrices::register();
            SizeClassStore::register();
            ShippingMethodStore::register();

            if (\Taxmod\WordPress\Plugin::handlesAdminActions()) {
                $page = new ShippingPage();
                foreach (ShippingPage::ACTS as $act => $method) {
                    add_action('admin_post_' . $act, ListPage::acting([$page, $method], ShippingPage::url()));
                }
                add_action('admin_post_' . SettingsPage::SAVE, ListPage::acting([new SettingsPage(), 'save'], SettingsPage::url()));
                add_action('admin_post_' . ShippingMethodStore::SEED, ListPage::acting([new SettingsPage(), 'seed'], SettingsPage::url()));
                add_action('admin_post_' . ShippingMethodStore::CORRECT, ListPage::acting([new SettingsPage(), 'correct'], SettingsPage::url()));
            }
        }, 20);
    }

    private static function modellerFits(): bool
    {
        return class_exists(\Taxmod\WordPress\Plugin::class, false) && version_compare(\Taxmod\WordPress\Plugin::VERSION, self::MIN_MODELLER, '>=');
    }

    /**
     * @param list<array<string, mixed>> $pages
     * @return list<array<string, mixed>>
     */
    public static function pages(array $pages): array
    {
        // Stefan 28.12.2026: postage and label are part of «Versand › Packen»; the page is opened from there, no menu point of its own.
        $pages[] = ['slug' => self::SLUG, 'label' => __('Postage and label', 'taxmod-shipping'), 'area' => 'outbound', 'path' => [__('Shipping', 'taxmod-shipping')],
            'hidden' => true, 'capability' => ShippingRights::SHIP, 'render' => static fn (): string => (new ShippingPage())->render()];
        // Stefan 28.12.2026 (card «Ja, 6 Seiten»): the shipping settings stand under Einstellungen › Prozesse › Versand.
        $pages[] = ['slug' => self::SETTINGS, 'label' => __('Shipping', 'taxmod-shipping'), 'area' => 'settings', 'process' => 'shipping', 'capability' => \Taxmod\WordPress\Rights::CONFIGURE,
            'render' => static fn (): string => (new SettingsPage())->render()];

        return $pages;
    }

    /** @return array<string, string> carrier code → name, as the carrier modules announce themselves */
    public static function carriers(): array
    {
        $carriers = [];
        foreach ((array) apply_filters(self::CARRIERS, []) as $code => $label) {
            if (is_string($code) && $code !== '' && is_string($label)) {
                $carriers[sanitize_key($code)] = $label;
            }
        }

        return $carriers;
    }

    public static function moduleUrl(string $slug, array $query = []): string
    {
        return add_query_arg(['page' => 'taxmod-lager-modul', 'module' => $slug] + $query, admin_url('admin.php'));
    }
}
