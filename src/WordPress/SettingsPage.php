<?php declare(strict_types=1);

namespace TaxmodShipping\WordPress;

use Taxmod\Core\Description\InputKind;
use Taxmod\Core\Renderer\Control;
use Taxmod\WordPress\Draw\ControlMarkup;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\RecordPick;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Admin\Table;
use TaxmodShipping\Core\ShippingError;

/**
 * «Einstellungen › Versand»: sender address, confirmation e-mail, carrier firms. The printer is the workplace's (D-1502). Carrier keys stay in each carrier's
 * own tab (DHL …), never here.
 *
 * @see docs/konzept.md
 */
final class SettingsPage
{
    public const SAVE = 'taxship_settings';

    public static function url(): string
    {
        return Plugin::moduleUrl(Plugin::SETTINGS);
    }

    public function render(): string
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)) {
            return '';
        }

        $settings = new Settings();
        $chosen = $settings->senderContact();
        // D-1488: the modeller's chooser with search and tree, one read of the contacts for every chooser on the page.
        $tree = (new Contacts())->pickTree();
        $choice = static fn (string $name, int $selected): string => RecordPick::field($name, $tree, $selected > 0 ? $selected : null);
        $firms = $settings->carrierFirms();
        $carrierRows = [];
        foreach (Plugin::carriers() as $code => $label) {
            $carrierRows[] = ['label' => sprintf(/* translators: %s: carrier */ __('Company for %s', 'taxmod-shipping'), $label),
                'control' => $choice('carrier_firms[' . $code . ']', $firms[$code] ?? 0),
                'hint' => __('The contact that «Shipments» names as the service.', 'taxmod-shipping')];
        }
        $shown = '';
        if ($chosen > 0) {
            try {
                $address = $settings->sender();
                $shown = '<p class="description">' . esc_html($address->street . ' ' . $address->number . ', ' . $address->postalCode . ' ' . $address->city . ', ' . $address->country) . '</p>';
            } catch (ShippingError $failure) {
                $shown = '<p class="description taxmod-error">' . esc_html($failure->getMessage()) . '</p>';
            }
        }
        $input = static fn (string $name, string $value, InputKind $kind = InputKind::Line): string => ListPage::field($kind, $name, $value, ['id' => 'taxship-' . $name, 'size' => '30']);

        $form = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field(self::SAVE, '_wpnonce', true, false)
            . '<input type="hidden" name="action" value="' . esc_attr(self::SAVE) . '">'
            . ListPage::form([
                ['label' => __('Sender', 'taxmod-shipping'), 'control' => $choice('sender_contact', $chosen) . $shown, 'hint' => __('A contact from the master data; its address is kept there.', 'taxmod-shipping')],
                ['label' => __('Confirmation to', 'taxmod-shipping'), 'control' => $input('email', $settings->email(), InputKind::Email), 'for' => 'taxship-email', 'hint' => __('E-mail for the service\'s purchase confirmation.', 'taxmod-shipping')],
                ...$carrierRows,
            // Nacht-Review 12.12., D2 (D-1683): no blue button on page level. Stefan 22.12. (G28): the renderer's save button — the
            // diskette alone, grey until something here changed, like the Wareneingang.
            ], ControlMarkup::button(Control::saving('submit', '1', __('Save', 'taxmod-shipping'), __('Save', 'taxmod-shipping'))))
            . '</form>';

        return Screen::settings(__('Shipping settings', 'taxmod-shipping'), '', '', $form . $this->methods(), Plugin::VERSION, 'Taxmod Versand');
    }

    /** Stefan 07.12.: the shipping methods, seeded from eBay's services with the Post/DHL tariffs (price «gültig ab»). */
    private function methods(): string
    {
        if (ShipmentStore::roles()->optional('shipping_method') === 0) {
            return '';
        }

        $today = current_time('Y-m-d');
        $rows  = [];

        foreach ((new ShippingMethodStore())->all() as $method) {
            // Nacht-Review 12.12., Nr. 31 (D-1500): the date as the site writes it, not a format written in by hand.
            $prices = implode(' · ', array_map(static fn (array $p): string => sprintf(__('from %1$s: %2$s', 'taxmod-shipping'), ListPage::date((string) $p['from']), ListPage::money($p['amount'])), $method->prices));
            $now    = $method->priceOn($today);
            // 22.12.: a method without a tariff on record stays empty — say so instead of an empty cell.
            $prices = $prices === '' ? __('No tariff on record — enter the price in the record.', 'taxmod-shipping') : $prices;
            $rows[] = [esc_html($method->name), '<code>' . esc_html($method->service) . '</code>', $now === null ? '—' : esc_html(ListPage::money($now)), esc_html($prices)];
        }

        $seed = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field(ShippingMethodStore::SEED, '_wpnonce', true, false)
            . '<input type="hidden" name="action" value="' . esc_attr(ShippingMethodStore::SEED) . '">'
            . ListPage::button(__('Take over shipping methods from eBay', 'taxmod-shipping'), icon: 'download') . '</form>';

        return '<h3 id="taxship-methods">' . esc_html__('Shipping methods', 'taxmod-shipping') . '</h3>'
            . '<p class="description">' . esc_html__('The list comes from eBay\'s shipping services (DHL to DPD); existing ones stay. Post/DHL prices up to 31.12.2026 and from 01.01.2027 are filled in on takeover, also where a method has no price yet; a price already there is never overwritten, change it in the record. Which shipping methods a listing gets preset is up to the «shipping rules».', 'taxmod-shipping') . '</p>'
            . ($rows === [] ? '' : Table::plain([[__('Shipping method', 'taxmod-shipping')], [__('eBay code', 'taxmod-shipping')], [__('Postage today', 'taxmod-shipping')], [__('Prices', 'taxmod-shipping')]], $rows))
            . $seed . $this->corrections();
    }

    /**
     * 22.12.: prices the seeding by name wrote wrongly (6,19 € on every DHL parcel …) and that he never changed — listed with the
     * tariff they get, corrected only on his click.
     */
    private function corrections(): string
    {
        $rows = [];

        foreach ((new ShippingMethodStore())->corrections() as ['method' => $method, 'prices' => $prices]) {
            $money  = static fn (array $list): string => implode(' · ', array_map(static fn (array $p): string => sprintf(__('from %1$s: %2$s', 'taxmod-shipping'), ListPage::date((string) $p['from']), ListPage::money($p['amount'])), $list));
            $rows[] = [esc_html($method->name), esc_html($money($method->prices)), esc_html($prices === [] ? __('none (no tariff on record)', 'taxmod-shipping') : $money($prices))];
        }

        if ($rows === []) {
            return '';
        }

        return '<h4>' . esc_html__('Preset prices to correct', 'taxmod-shipping') . '</h4>'
            . '<p class="description">' . esc_html__('These prices were preset by the name and do not fit the method; you have not changed them. Prices you changed are not listed.', 'taxmod-shipping') . '</p>'
            . Table::plain([[__('Shipping method', 'taxmod-shipping')], [__('Now', 'taxmod-shipping')], [__('Becomes', 'taxmod-shipping')]], $rows)
            . '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field(ShippingMethodStore::CORRECT, '_wpnonce', true, false)
            . '<input type="hidden" name="action" value="' . esc_attr(ShippingMethodStore::CORRECT) . '">'
            . ListPage::button(__('Correct preset prices', 'taxmod-shipping'), icon: 'update') . '</form>';
    }

    /** admin-post: the listed preset prices take their tariff; prices he changed are never touched. */
    public function correct(): string
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)) {
            ListPage::fail(__('No permission.', 'taxmod-shipping'), self::url());
        }

        ListPage::nonce(ShippingMethodStore::CORRECT);
        (new ShippingMethodStore())->correct();

        return self::url() . '#taxship-methods';
    }

    /** admin-post: eBay's services become shipping methods (one per code); nothing is overwritten. */
    public function seed(): string
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)) {
            ListPage::fail(__('No permission.', 'taxmod-shipping'), self::url());
        }

        ListPage::nonce(ShippingMethodStore::SEED);
        $services = apply_filters(ShippingMethodStore::EBAY_SERVICES, null);

        if ($services instanceof \WP_Error) {
            throw new ShippingError($services->get_error_message());
        }

        if (! is_array($services) || $services === []) {
            throw new ShippingError(__('eBay named no shipping services (eBay module connected?).', 'taxmod-shipping'));
        }

        (new ShippingMethodStore())->seed($services);

        return self::url();
    }

    /** admin-post: capability → nonce → sanitize → save. */
    public function save(): string
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::CONFIGURE)) {
            ListPage::fail(__('No permission.', 'taxmod-shipping'), self::url());
        }

        ListPage::nonce(self::SAVE);
        $text = static fn (string $name): string => sanitize_text_field(wp_unslash((string) ($_POST[$name] ?? '')));
        $names = (new Contacts())->names();
        $contact = absint($_POST['sender_contact'] ?? 0);
        $firms = [];
        $posted = is_array($_POST['carrier_firms'] ?? null) ? $_POST['carrier_firms'] : [];
        foreach (array_keys(Plugin::carriers()) as $code) {
            $firms[$code] = absint($posted[$code] ?? 0);
        }

        foreach ([$contact, ...array_values($firms)] as $chosen) {
            if ($chosen > 0 && ! isset($names[$chosen])) {
                throw new ShippingError(__('This contact does not exist.', 'taxmod-shipping'));
            }
        }

        // A purchase finds its carrier through its firm; one firm for two carriers would mix them up.
        $taken = array_filter($firms);
        if (count($taken) !== count(array_unique($taken))) {
            throw new ShippingError(__('Each service needs its own company, e.g. «DHL» and «Deutsche Post».', 'taxmod-shipping'));
        }

        (new Settings())->save($contact, sanitize_email($text('email')), array_filter($firms));

        return self::url();
    }
}
