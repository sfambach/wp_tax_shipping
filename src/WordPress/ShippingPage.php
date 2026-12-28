<?php declare(strict_types=1);

namespace TaxmodShipping\WordPress;

use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\Table;
use Taxmod\Core\Description\InputKind;
use Taxmod\Core\Renderer\DecimalText;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\RecordPick;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Admin\StatusBar;
use Taxmod\WordPress\ModelDoor;
use TaxmodShipping\Core\Address;
use TaxmodShipping\Core\LabelOrigin;
use TaxmodShipping\Core\LabelRows;
use TaxmodShipping\Core\LabelView;
use TaxmodShipping\Core\LetterRates;
use TaxmodShipping\Core\MailLabels;
use TaxmodShipping\Core\MethodRates;
use TaxmodShipping\Core\Money;
use TaxmodShipping\Core\Parcel;
use TaxmodShipping\Core\ParcelInput;
use TaxmodShipping\Core\Purchase;
use TaxmodShipping\Core\Rate;
use TaxmodShipping\Core\RateComparison;
use TaxmodShipping\Core\ShippingError;
use TaxmodShipping\Core\ShippingMethod;

/**
 * «Warenausgang › Versand»: the parcel, the offers of every carrier cheapest first, and the labels bought. Money moves
 * only on «Kaufen» with the price shown, a label prints only on «Drucken» (D-1496).
 *
 * @see docs/konzept.md
 */
final class ShippingPage
{
    public const BUY      = 'taxship_buy';
    public const STATUS   = 'taxship_status';
    public const PRINT    = 'taxship_print';
    public const DOWNLOAD = 'taxship_download';
    public const REMOVE   = 'taxship_remove';
    public const STAMP    = 'taxship_stamp';
    public const MAIL_PDF = 'taxship_mail_pdf';
    public const KEPT_PDF = 'taxship_kept_pdf';

    /** D-1513: the Etiketten module's store of postage PDFs; a shipment's stamp is kept under «taxship-<id>». */
    public const POSTAGE_PUT = 'taxmod_postage_put';

    public const POSTAGE_GET = 'taxmod_postage_get';

    public const POSTAGE_KEYS = 'taxmod_postage_keys';

    public const POSTAGE_PRINTED = 'taxmod_postage_printed';

    /** D-1511: the mail module's labels and the PDF behind one of their links. */
    public const MAIL_LABELS = 'taxmail_shipping_labels';

    public const MAIL_LABEL_PDF = 'taxmail_shipping_label_pdf';

    public const MAIL_LABEL_PRINTED = 'taxmail_shipping_label_printed';

    /** admin-post action → method */
    public const ACTS = [self::BUY => 'buy', self::STATUS => 'status', self::PRINT => 'printLabel', self::DOWNLOAD => 'download', self::REMOVE => 'remove', self::STAMP => 'stamp', self::MAIL_PDF => 'mailPdf', self::KEPT_PDF => 'keptPdf'];

    /** D-1507: the Etiketten module's 62 mm postage print, attached by its handle only. */
    public const LABEL62 = 'taxmod-label62';

    private const STAMP_FORM = 'taxship-stamp-form';

    private const STAMP_SWITCH = 'taxship-stamp';

    private ?WorkplacePrinters $printers = null;

    private ?Countries $countries = null;

    private ?ParcelControls $parcelControls = null;

    /** @var array<int, ShippingMethod>|null */
    private ?array $methods = null;

    /** 2.0 G4: the sales module's shipping method of a sale, `apply_filters(SALE_METHOD, 0, $sale)` → method id or 0. */
    public const SALE_METHOD = 'taxmod_sales_shipping_method';

    /** D-1515: the labels on the page's front; the rest are behind «Alle Etiketten». */
    private const SHORT_LIST = 5;

    private const PARCEL_FIELDS = ['weight_g', 'length_cm', 'width_cm', 'height_cm'];

    public static function url(array $query = []): string
    {
        return Plugin::moduleUrl(Plugin::SLUG, $query);
    }

    /** 2.0 item 64 (provisional): the sale this page was opened for («Zum Versand» at a sale), 0 without one. */
    private static function sale(): int
    {
        return absint($_REQUEST['sale'] ?? 0);
    }

    /** 2.0 item 64: the sale carried through comparing and buying, so the shipment names it. */
    private static function saleField(): string
    {
        $sale = self::sale();

        return $sale > 0 ? '<input type="hidden" name="sale" value="' . esc_attr((string) $sale) . '">' : '';
    }

    public function render(): string
    {
        if (! current_user_can(ShippingRights::SHIP)) {
            return '';
        }

        if (isset($_GET['label'])) {
            return $this->oneLabel(absint($_GET['label']));
        }

        if (sanitize_key(wp_unslash((string) ($_GET['view'] ?? ''))) === 'labels') {
            return $this->allLabels();
        }

        $source = $this->withPackaging($_GET);
        $parcel = $this->parcelFromRequest($source);
        $sections = [['title' => __('Shipment', 'taxmod-shipping'), 'html' => $this->parcelForm($parcel, $source)]];

        if (isset($_GET['taxship_unkept'])) {
            $why = sanitize_text_field(rawurldecode(wp_unslash((string) $_GET['taxship_unkept'])));
            array_unshift($sections, ['html' => '<div class="notice notice-warning inline"><p>' . esc_html(sprintf(/* translators: %s: reason */ __('Shipment entered, but the stamp was not saved: %s', 'taxmod-shipping'), $why)) . '</p></div>']);
        }

        if ($parcel instanceof Parcel) {
            $sections[] = ['title' => __('Rates', 'taxmod-shipping'), 'html' => $this->offers($parcel, $this->method($source))];
        } elseif (is_string($parcel)) {
            $sections[] = ['html' => '<div class="notice notice-warning inline"><p>' . esc_html($parcel) . '</p></div>'];
        }

        // D-1515: one list of labels, the newest five here, all of them one click away.
        $sections[] = ['title' => __('Labels', 'taxmod-shipping'), 'html' => $this->labels(self::SHORT_LIST)];

        return $this->page(__('Postage and label', 'taxmod-shipping'), $sections);
    }

    /**
     * The same scripts on every view of this page: the template fill, the stamp dialog, the 62 mm print.
     *
     * @param list<array{title?: string, html: string}> $sections
     */
    private function page(string $title, array $sections): string
    {
        $this->scripts();

        // Stefan 21.12. (G23): the page kind «list», not the old parts.
        return Screen::list($title, $sections, '', Plugin::VERSION, 'Taxmod Versand');
    }

    /** The scripts of every view of this page, the single label's too. */
    private function scripts(): void
    {
        wp_enqueue_script('taxship-parcel', plugins_url('assets/parcel-template.js', dirname(__DIR__, 2) . '/wp_tax_shipping.php'), [], Plugin::VERSION, true);

        if (self::canPrintPostage()) {
            wp_enqueue_script(self::LABEL62);
            wp_enqueue_script('taxship-stamp', plugins_url('assets/stamp-upload.js', dirname(__DIR__, 2) . '/wp_tax_shipping.php'), [self::LABEL62], Plugin::VERSION, true);
        }
    }

    /** D-1515: every label, the same list as on the page's front with no limit. */
    private function allLabels(): string
    {
        $html = '<p>' . ListPage::back(self::url(), __('Back to shipping', 'taxmod-shipping')) . '</p>'
            . (self::canPrintPostage() ? $this->stampForm() . Bar::buttons([$this->stampDialog()]) : '') . $this->labels(null);

        return $this->page(__('Labels', 'taxmod-shipping'), [['title' => __('All labels', 'taxmod-shipping'), 'html' => $html]]);
    }

    /** D-1515, D-1376: one label in the standard single view — status, back to the list, its actions, its data. */
    private function oneLabel(int $id): string
    {
        try {
            $purchase = $this->all()[$id] ?? null;
        } catch (ShippingError $failure) {
            $purchase = null;
        }

        if ($purchase === null) {
            return $this->page(__('Labels', 'taxmod-shipping'), [['html' => '<div class="notice notice-warning inline"><p>' . esc_html__('This label does not exist.', 'taxmod-shipping') . '</p></div>'
                . ListPage::back(self::url(['view' => 'labels']), __('All labels', 'taxmod-shipping'))]]);
        }

        $facts = [
            [esc_html__('Origin', 'taxmod-shipping'), esc_html(self::originWord(LabelOrigin::of($purchase->reference)))],
            [esc_html__('Bought', 'taxmod-shipping'), esc_html(ListPage::date($purchase->createdAt))],
            [esc_html__('Service', 'taxmod-shipping'), esc_html(strtoupper($purchase->rate->carrier))],
            [esc_html__('Product', 'taxmod-shipping'), esc_html($purchase->rate->name)],
            [esc_html__('Price', 'taxmod-shipping'), esc_html(self::euro($purchase->rate->priceCents))],
            [esc_html__('Recipient', 'taxmod-shipping'), esc_html($purchase->receiver)],
            [esc_html__('Tracking number', 'taxmod-shipping'), esc_html(implode(', ', $purchase->numbers))],
            [esc_html__('Reference', 'taxmod-shipping'), esc_html($purchase->reference)],
        ];
        $steps = [['awaiting_payment', __('awaiting payment', 'taxmod-shipping')], ['paid', __('paid', 'taxmod-shipping')]];

        $this->scripts();

        // D-1665: the page kind «Satz» — head «Etiketten – Produkt», status, «← Alle Etiketten» first in the bar, the facts below.
        return Screen::record(__('Labels', 'taxmod-shipping'), [
            'kind'      => __('Labels', 'taxmod-shipping'),
            'name'      => $purchase->rate->name,
            'back'      => self::url(['view' => 'labels']),
            'backLabel' => __('All labels', 'taxmod-shipping'),
            'status'    => StatusBar::status($steps, $purchase->isPaid() ? 'paid' : 'awaiting_payment'),
            // Stefan 2026-12-18: the head every record page has — a bought label is no model record, so its main facts only.
            'head'      => ['facts' => [
                [__('Recipient', 'taxmod-shipping'), esc_html($purchase->receiver)],
                [__('Price', 'taxmod-shipping'), esc_html(self::euro($purchase->rate->priceCents))],
                [__('Tracking number', 'taxmod-shipping'), esc_html(implode(', ', $purchase->numbers) ?: '—')],
            ]],
            'bar'       => Bar::buttons([$this->purchaseButtons($purchase)]),
            'details'   => Table::plain([[__('Field', 'taxmod-shipping')], [__('Value', 'taxmod-shipping')]], $facts),
        ], Plugin::VERSION, 'Taxmod Versand');
    }

    /**
     * @param array<string, mixed> $source $_GET or $_POST
     * @return Parcel|string|null null when nothing was asked yet, a string saying what is wrong
     */
    private function parcelFromRequest(array $source): Parcel|string|null
    {
        // D-1538: the form's own controls; the buy dialog still carries the parcel as plain hidden numbers.
        if (! isset($source['weight_g']) && isset($source[ParcelControls::PREFIX]) && $this->parcelControls()->available()) {
            try {
                return ParcelInput::of(ShipmentStore::roles(), $this->parcelControls()->typed($source), $this->countryFrom($source));
            } catch (ShippingError) {
                return __('Weight and all three dimensions must be above 0, weight in grams and dimensions in metres (with prefix, e.g. cm).', 'taxmod-shipping');
            }
        }

        $values = [];
        foreach (self::PARCEL_FIELDS as $field) {
            $raw = isset($source[$field]) ? sanitize_text_field(wp_unslash((string) $source[$field])) : '';
            $typed = DecimalText::typed($raw);
            $values[$field] = $typed !== null ? (int) ceil((float) $typed) : (trim($raw) === '' ? null : -1);
        }

        if (array_filter($values, static fn (?int $v): bool => $v !== null) === []) {
            return null;
        }

        try {
            return new Parcel((int) $values['weight_g'], (int) $values['length_cm'], (int) $values['width_cm'], (int) $values['height_cm'], $this->countryFrom($source));
        } catch (ShippingError) {
            return __('Weight and all three dimensions must be above 0; the country is a code like DE.', 'taxmod-shipping');
        }
    }

    /** @param array<string, mixed> $source */
    private function countryFrom(array $source): string
    {
        $country = isset($source['country']) ? strtoupper(sanitize_key(wp_unslash((string) $source['country']))) : 'DE';
        // D-1532: a country chosen from the list «Länder» goes to the carriers as its ISO code.
        if (isset($source[Countries::FIELD])) {
            $chosen = $this->countries()->codes()->codeOf(absint($source[Countries::FIELD]));
            $country = $chosen !== '' ? $chosen : $country;
        }

        return $country === '' ? 'DE' : $country;
    }

    /**
     * D-1505: a template chosen anew fills the edges and the weight; once applied, what the owner typed wins, so the
     * template can be a start and nothing more. Reading only — nothing is written.
     *
     * @param array<string, mixed> $source $_GET
     * @return array<string, mixed>
     */
    private function withPackaging(array $source): array
    {
        $chosen = absint($source['packaging'] ?? 0);

        if ($chosen === 0 || $chosen === absint($source['applied_packaging'] ?? 0)) {
            return $source;
        }

        $template = (new PackagingStore())->find($chosen);

        if ($template === null) {
            return $source;
        }

        return $this->parcelControls()->available()
            ? array_merge($source, [ParcelControls::PREFIX => $this->parcelControls()->partsOf($template)])
            : array_merge($source, array_filter($template->formValues(), static fn (string $v): bool => $v !== ''));
    }

    /** @param array<string, mixed> $source */
    private function parcelForm(Parcel|string|null $parcel, array $source): string
    {
        $value = static fn (string $field): string => isset($source[$field]) ? sanitize_text_field(wp_unslash((string) $source[$field])) : '';
        $number = static fn (string $field, string $unit): string => ListPage::quantity($field, $unit, $value($field), ['id' => 'taxship-' . $field, 'size' => '8']);
        $packagings = new PackagingStore();
        $controlled = $this->parcelControls()->available();
        $chosen = absint($source['packaging'] ?? 0);
        $templateRow = $packagings->root() === 0 ? [] : [[
            'label' => __('Template', 'taxmod-shipping'),
            // The template's values ride with the field, so a choice fills the form at once (Stefan 20.11.); the server fills too, without script.
            'control' => '<input type="hidden" name="applied_packaging" value="' . esc_attr((string) $chosen) . '" data-taxship-packagings="'
                . esc_attr((string) wp_json_encode(array_map(fn (\TaxmodShipping\Core\Packaging $p): array => $controlled ? $this->parcelControls()->namesOf($p) : $p->formValues(), $packagings->all()))) . '">'
                . \Taxmod\WordPress\Admin\RecordPick::field('packaging', $packagings->pickTree(), $chosen > 0 ? $chosen : null),
            'hint' => __('Shipping packaging from stock: fills in dimensions and weight (maximum weight). Everything stays editable.', 'taxmod-shipping'),
        ]];
        $country = $this->countryFrom($source);
        if ($controlled) {
            // D-1538: the modeller's unit values, filled with what was typed or what the template gave.
            $controls = $this->parcelControls()->controls($this->parcelControls()->typed($source));
            $sizeRows = [
                ['label' => __('Weight', 'taxmod-shipping'), 'control' => $controls['weight'], 'hint' => __('Including packaging.', 'taxmod-shipping')],
                ['label' => __('Dimensions', 'taxmod-shipping'), 'control' => $controls['dimension']],
            ];
        } else {
            $sizeRows = [
                ['label' => __('Weight', 'taxmod-shipping'), 'control' => $number('weight_g', 'g'), 'for' => 'taxship-weight_g', 'hint' => __('Including packaging.', 'taxmod-shipping')],
                ['label' => __('Length', 'taxmod-shipping'), 'control' => $number('length_cm', 'cm'), 'for' => 'taxship-length_cm'],
                ['label' => __('Width', 'taxmod-shipping'), 'control' => $number('width_cm', 'cm'), 'for' => 'taxship-width_cm'],
                ['label' => __('Height', 'taxmod-shipping'), 'control' => $number('height_cm', 'cm'), 'for' => 'taxship-height_cm'],
            ];
        }
        $countryRow = $this->countries()->root() > 0
            ? ['label' => __('Destination country', 'taxmod-shipping'), 'control' => $this->countries()->chooser($country)]
            : ['label' => __('Destination country', 'taxmod-shipping'), 'control' => ListPage::field(InputKind::Line, 'country', $country, ['id' => 'taxship-country', 'size' => '5']), 'for' => 'taxship-country', 'hint' => __('ISO code, e.g. DE, AT, NL.', 'taxmod-shipping')];

        // Stefan 20.11. 18:27 «den Button einfach zum Tarif vergleichen, also rechts daneben … wieder die Toolbar-Idee»: one toolbar
        // line. The stamp's own form stands outside this one; its dialog sends only to it.
        $stamp = self::canPrintPostage();

        return ($stamp ? $this->stampForm() : '') . '<form method="get" action="' . esc_url(admin_url('admin.php')) . '">'
            . '<input type="hidden" name="page" value="taxmod-lager-modul"><input type="hidden" name="module" value="' . esc_attr(Plugin::SLUG) . '">' . self::saleField()
            . ListPage::form([
                ...$templateRow,
                ...$sizeRows,
                $countryRow,
                ...$this->methodRow($source),
            // Nacht-Review 12.12., D2 (D-1683): no blue button on page level.
            ], ListPage::button(__('Compare rates', 'taxmod-shipping'), icon: 'search')
                . ($stamp ? ' ' . $this->stampDialog() : ''))
            . '</form>';
    }

    private function parcelControls(): ParcelControls
    {
        return $this->parcelControls ??= new ParcelControls();
    }

    private function countries(): Countries
    {
        return $this->countries ??= new Countries();
    }

    /** @return array<int, ShippingMethod> the shipping methods by id; [] without the node «Versandarten» */
    private function methods(): array
    {
        return $this->methods ??= (new ShippingMethodStore())->all();
    }

    /**
     * 2.0 G4: the method the parcel goes by — the one chosen in the form; before any choice, the sale's (the sales module
     * keeps it, preset from eBay's order); null for none.
     *
     * @param array<string, mixed> $source
     */
    private function method(array $source): ?ShippingMethod
    {
        $id = array_key_exists('method', $source)
            ? absint($source['method'])
            : (self::sale() > 0 ? absint(apply_filters(self::SALE_METHOD, 0, self::sale())) : 0);

        return $this->methods()[$id] ?? null;
    }

    /**
     * 2.0 G4: «Versandart» in the parcel form, from the records of «Versandarten»; none while there are none.
     *
     * @param array<string, mixed> $source
     * @return list<array{label: string, control: string, hint?: string}>
     */
    private function methodRow(array $source): array
    {
        if ($this->methods() === []) {
            return [];
        }

        $names = array_map(static fn (ShippingMethod $m): string => $m->name, $this->methods());
        $tree  = [['depth' => 0, 'name' => __('Shipping methods', 'taxmod-shipping'), 'records' => $names, 'node' => ShipmentStore::roles()->optional('shipping_method')]];

        return [[
            'label'   => __('Shipping method', 'taxmod-shipping'),
            'control' => RecordPick::field('method', $tree, $this->method($source)?->id),
            'hint'    => __('What the buyer chose; preset from the sale. Rates of its carrier come first.', 'taxmod-shipping'),
        ]];
    }

    /** 2.0 G4: what the chosen method says above the rates — its name and today's postage, or that no service fits it. */
    private function methodNote(?ShippingMethod $method, string $carrier): string
    {
        if ($method === null) {
            return '';
        }

        $price = $method->priceOn(current_time('Y-m-d'));
        $text  = $price === null
            ? sprintf(/* translators: %s: shipping method */ __('Shipping method: %s (no postage on record).', 'taxmod-shipping'), $method->name)
            : sprintf(/* translators: 1: shipping method, 2: postage */ __('Shipping method: %1$s, postage %2$s.', 'taxmod-shipping'), $method->name, self::euro((int) round($price * 100)));

        return '<p class="description">' . esc_html($text)
            . ($carrier === '' ? ' ' . esc_html__('Its carrier has no connected service here; all rates are shown.', 'taxmod-shipping') : '') . '</p>';
    }

    private function compare(Parcel $parcel): RateComparison
    {
        return RateComparison::of((array) apply_filters(Plugin::RATES, [], $parcel->toArray()));
    }

    private function offers(Parcel $parcel, ?ShippingMethod $method = null): string
    {
        $comparison = $this->compare($parcel);
        $cheapest = $comparison->cheapest();
        $carrier = $method === null ? '' : MethodRates::carrierOf($method->service, $method->carrier);
        $rows = [];

        // 2.0 G4: the rates of the chosen method's carrier first, marked; the order of each part stays cheapest first.
        foreach (MethodRates::first(array_values($comparison->offers), $carrier) as $i => $rate) {
            $rows[] = [
                esc_html(strtoupper($rate->carrier)),
                esc_html($rate->name) . ($rate === $cheapest ? ' <strong>(' . esc_html__('cheapest', 'taxmod-shipping') . ')</strong>' : '')
                    . (MethodRates::fits($rate, $carrier) ? ' <strong>(' . esc_html__('fits the shipping method', 'taxmod-shipping') . ')</strong>' : ''),
                esc_html(self::euro($rate->priceCents)),
                $rate->tracked ? esc_html__('yes', 'taxmod-shipping') : esc_html__('no', 'taxmod-shipping'),
                $rate->liabilityEuro > 0 ? esc_html(self::euro($rate->liabilityEuro * 100)) : '—',
                $this->buyDialog('taxship-buy-' . $i, $rate, $parcel),
            ];
        }

        $failed = '';
        foreach ($comparison->failures as $carrier => $reason) {
            $failed .= '<li><strong>' . esc_html(strtoupper($carrier)) . ':</strong> ' . esc_html($reason) . '</li>';
        }

        return $this->methodNote($method, $carrier) . Table::plain(
            [[__('Service', 'taxmod-shipping')], [__('Product', 'taxmod-shipping')], [__('Price', 'taxmod-shipping'), \Taxmod\WordPress\Draw\GridMarkup::NUMBER], [__('Tracking', 'taxmod-shipping')], [__('Liability', 'taxmod-shipping'), \Taxmod\WordPress\Draw\GridMarkup::NUMBER], [__('Actions', 'taxmod-shipping')]],
            $rows,
            esc_html__('No connected service has an offer for this shipment. Services are connected under Settings (e.g. DHL with an API key).', 'taxmod-shipping')
        ) . ($failed === '' ? '' : '<p class="description">' . esc_html__('No answer:', 'taxmod-shipping') . '</p><ul>' . $failed . '</ul>');
    }

    private function buyDialog(string $switch, Rate $rate, Parcel $parcel): string
    {
        $formId = $switch . '-form';
        $field = static fn (string $name, string $label): string => '<label class="taxmod-dialog-line"><span class="taxmod-dialog-line-label">' . esc_html($label) . '</span>'
            . ListPage::field($name === 'email' ? InputKind::Email : InputKind::Line, 'receiver[' . $name . ']', '', ['form' => $formId, 'size' => '24']) . '</label>';
        $hidden = self::saleField();
        foreach ($parcel->toArray() as $name => $value) {
            $hidden .= '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr((string) $value) . '">';
        }

        $shop = $rate->shopUrl !== '';
        $body = ($shop
            ? '<p>' . esc_html(sprintf(
                /* translators: 1: product, 2: price */
                __('%1$s for %2$s: you buy the stamp in the Post shop (PayPal works there too). Then enter it here; no money changes hands here.', 'taxmod-shipping'),
                $rate->name,
                self::euro($rate->priceCents)
            // Nacht-Review 12.12., Nr. 30 (D-1680): no target set by hand — the button opens a foreign site in a new tab and says so (↗).
            )) . '</p><p>' . ListPage::button(__('Open the Post shop', 'taxmod-shipping'), $rate->shopUrl) . '</p>'
                . '<label class="taxmod-dialog-line"><span class="taxmod-dialog-line-label">' . esc_html__('Tracking number', 'taxmod-shipping') . '</span>'
                . ListPage::field(InputKind::Line, 'number', '', ['form' => $formId, 'size' => '24', 'placeholder' => __('if any', 'taxmod-shipping')]) . '</label>'
            : '<p>' . esc_html(sprintf(
                /* translators: 1: carrier, 2: product, 3: price */
                __('Buy %1$s %2$s for %3$s. Payment follows on the service\'s page.', 'taxmod-shipping'),
                strtoupper($rate->carrier),
                $rate->name,
                self::euro($rate->priceCents)
            )) . '</p>')
            // D-1508: a receiver is a contact, chosen with the record chooser; none chosen means «new contact, typed below».
            . '<div class="taxmod-dialog-line"><span class="taxmod-dialog-line-label">' . esc_html__('Recipient', 'taxmod-shipping') . '</span>'
            . RecordPick::field('receiver_contact', (new Contacts())->pickTree(), null, $formId) . '</div>'
            . $field('name', __('Name', 'taxmod-shipping'))
            . $field('street', __('Street', 'taxmod-shipping')) . $field('number', __('House number', 'taxmod-shipping'))
            . $field('postal_code', __('Postcode', 'taxmod-shipping')) . $field('city', __('City', 'taxmod-shipping'))
            . $field('email', __('E-mail', 'taxmod-shipping'))
            . '<input type="hidden" name="receiver[country]" value="' . esc_attr($parcel->country) . '" form="' . esc_attr($formId) . '">';

        return '<form id="' . esc_attr($formId) . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . wp_nonce_field(self::BUY, '_wpnonce', true, false) . $hidden
            . '<input type="hidden" name="carrier" value="' . esc_attr($rate->carrier) . '"><input type="hidden" name="product" value="' . esc_attr($rate->product) . '">'
            . '<input type="hidden" name="price_cents" value="' . esc_attr((string) $rate->priceCents) . '"></form>'
            . ListPage::dialogAction($switch, $shop ? __('Buy in the Post shop and enter it here as bought', 'taxmod-shipping') : __('Buy label', 'taxmod-shipping'), $shop ? __('Buy a stamp from the Post', 'taxmod-shipping') : __('Buy label', 'taxmod-shipping'), $body, 'action', self::BUY, sprintf(
                /* translators: %s: price */
                $shop ? __('Enter as bought (%s)', 'taxmod-shipping') : __('Buy for %s', 'taxmod-shipping'),
                self::euro($rate->priceCents)
            ), $formId, 'cart');
    }

    /** @var array<int, Purchase>|null */
    private ?array $all = null;

    /**
     * @return array<int, Purchase>
     * @throws ShippingError
     */
    private function all(): array
    {
        return $this->all ??= (new ShipmentStore())->all();
    }

    /**
     * D-1515: shipments and the labels from mails that no shipment holds yet, as one list with their origin (D-1511: a label from a
     * mail is turned into a shipment in the stamp dialog by its row's button). With a limit, the newest ones and a link to all.
     */
    private function labels(?int $limit): string
    {
        try {
            $purchases = $this->all();
        } catch (ShippingError $failure) {
            return '<div class="notice notice-warning inline"><p>' . esc_html($failure->getMessage()) . '</p></div>';
        }

        $all = LabelRows::of($purchases, self::canPrintPostage() ? apply_filters(self::MAIL_LABELS, []) : []);
        $rows = [];

        foreach ($limit === null ? $all : array_slice($all, 0, $limit) as $row) {
            $purchase = $row['purchase'];
            $mail = $row['mail'];

            if ($purchase !== null) {
                $rows[] = [
                    esc_html(ListPage::date($purchase->createdAt)),
                    esc_html(self::originWord($row['origin'])),
                    $purchase->receiver === '' ? '—' : esc_html($purchase->receiver),
                    '<a href="' . esc_url(self::url(['label' => $purchase->id])) . '">' . esc_html(strtoupper($purchase->rate->carrier) . ' ' . $purchase->rate->name) . '</a>',
                    esc_html(self::euro($purchase->rate->priceCents)),
                    $purchase->isPaid() ? esc_html__('paid', 'taxmod-shipping') : esc_html__('awaiting payment', 'taxmod-shipping'),
                    $purchase->numbers === [] ? '—' : esc_html(implode(', ', $purchase->numbers)),
                    self::side($this->purchaseButtons($purchase)),
                ];
            } elseif ($mail !== null) {
                $pdf = wp_nonce_url(add_query_arg(['action' => self::MAIL_PDF, 'link' => rawurlencode($mail['link'])], admin_url('admin-post.php')), self::MAIL_PDF);
                $rows[] = [
                    esc_html(ListPage::date($mail['date'])),
                    esc_html(self::originWord($row['origin'])),
                    // Nacht-Review 12.12., Nr. 32: an empty value is «—», never an empty cell.
                    '—',
                    esc_html(strtoupper($mail['carrier']) . ' ' . $mail['cart']),
                    '—',
                    esc_html__('open (from mail)', 'taxmod-shipping'),
                    '—',
                    ListPage::iconButton('upload', __('Create shipment and print', 'taxmod-shipping'), action: 'taxship-mail-pdf',
                        attributes: ['data-taxship-mail-pdf' => esc_url_raw($pdf), 'data-taxship-mail-cart' => $mail['cart'], 'data-taxship-mail-carrier' => $mail['carrier']]),
                ];
            }
        }

        $more = $limit !== null && count($all) > $limit
            ? '<p>' . ListPage::button(sprintf(/* translators: %d: count */ __('All %d labels', 'taxmod-shipping'), count($all)), self::url(['view' => 'labels'])) . '</p>'
            : '';

        return Table::plain(
            [[__('Bought', 'taxmod-shipping')], [__('Origin', 'taxmod-shipping')], [__('Recipient', 'taxmod-shipping')], [__('Product', 'taxmod-shipping')], [__('Price', 'taxmod-shipping'), \Taxmod\WordPress\Draw\GridMarkup::NUMBER], [__('Status', 'taxmod-shipping')], [__('Tracking number', 'taxmod-shipping')], [__('Actions', 'taxmod-shipping')]],
            $rows,
            esc_html__('No labels yet.', 'taxmod-shipping')
        ) . $more;
    }

    /** Stefan 20.11. 18:27 «die Buttons sind jetzt übereinander … wir könnten die Buttons nebeneinander haben»: one line. */
    private static function side(string $buttons): string
    {
        return '<span class="taxmod-side-by-side">' . $buttons . '</span>';
    }

    private static function originWord(string $origin): string
    {
        return match ($origin) {
            LabelOrigin::MAIL   => __('from mail', 'taxmod-shipping'),
            LabelOrigin::UPLOAD => __('uploaded', 'taxmod-shipping'),
            LabelOrigin::SHOP   => __('bought in the shop', 'taxmod-shipping'),
            default             => __('bought from the service', 'taxmod-shipping'),
        };
    }

    private function purchaseButtons(Purchase $purchase): string
    {
        // `$ask`: the question the shared dialog asks before the form is sent.
        $post = static fn (string $action, string $icon, string $label, string $extra = '', string $ask = ''): string => '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline"' . ($ask === '' ? '' : ListPage::confirm($ask)) . '>'
            . wp_nonce_field($action . $purchase->id, '_wpnonce', true, false)
            . '<input type="hidden" name="action" value="' . esc_attr($action) . '"><input type="hidden" name="purchase" value="' . esc_attr($purchase->id) . '">' . $extra
            . ListPage::iconButton($icon, $label) . '</form>';
        // Nacht-Review 12.12., A13: a bought shipment never goes at one click — the shared dialog asks first and says what stays.
        $remove = $post(self::REMOVE, ListPage::ICON_DELETE, __('Delete shipment (can be undone)', 'taxmod-shipping'), '', sprintf(
            /* translators: %s: carrier and product of the shipment */
            __('Delete shipment «%s»? Only the entry here is deleted; what was bought from the service stays bought there.', 'taxmod-shipping'),
            trim(strtoupper($purchase->rate->carrier) . ' ' . $purchase->rate->name)
        ));
        $html = '';

        if (! $purchase->isPaid() && $purchase->payUrl !== '') {
            $html .= ListPage::iconButton('money-alt', __('Pay at the service', 'taxmod-shipping'), $purchase->payUrl) . ' ';
        }

        $html .= $post(self::STATUS, 'update', __('Check status', 'taxmod-shipping')) . ' ';

        // D-1513: a kept stamp prints from the store, without choosing the file again.
        if (self::canPrintPostage() && in_array(self::postageKey((int) $purchase->id), $this->keptKeys(), true)) {
            $url = wp_nonce_url(add_query_arg(['action' => self::KEPT_PDF, 'purchase' => $purchase->id], admin_url('admin-post.php')), self::KEPT_PDF . $purchase->id);
            $html .= ListPage::iconButton(ListPage::ICON_PRINT, __('Print saved stamp (62 mm)', 'taxmod-shipping'), action: 'taxship-kept-pdf',
                attributes: ['data-taxship-kept-pdf' => esc_url_raw($url), 'data-taxship-carrier' => $purchase->rate->carrier]) . ' ';

            return $html . $remove;
        }

        // D-1507: a stamp bought in the Post shop is a PDF on the owner's disk; the browser crops it to 62 mm and prints it on his click.
        if ($purchase->rate->carrier === LetterRates::CARRIER) {
            if (self::canPrintPostage()) {
                $html .= ListPage::iconButton(ListPage::ICON_PRINT, __('Print stamp from the Post shop (choose PDF, 62 mm)', 'taxmod-shipping'), action: 'label62-pick',
                    attributes: ['data-taxmod-label62-pick' => '', 'data-taxmod-label62-cut-marks' => '']) . ' ';
            }

            return $html . $remove;
        }

        $printers = array_values(array_column(($this->printers ??= new WorkplacePrinters())->all(), 'name'));

        foreach ($purchase->isPaid() ? $purchase->numbers : [] as $number) {
            $html .= ListPage::iconButton('pdf', __('Label as PDF', 'taxmod-shipping'), wp_nonce_url(add_query_arg(['action' => self::DOWNLOAD, 'purchase' => $purchase->id, 'number' => $number], admin_url('admin-post.php')), self::DOWNLOAD . $purchase->id)) . ' '
                . $post(self::PRINT, ListPage::ICON_PRINT, $printers === [] ? __('Print label', 'taxmod-shipping') : sprintf(/* translators: %s: printer */ __('Print label on %s', 'taxmod-shipping'), $printers[0]), '<input type="hidden" name="number" value="' . esc_attr($number) . '">') . ' ';
        }

        return $html . $remove;
    }

    /**
     * D-1507: «Gekaufte Marke hochladen». The stamp PDF from the Post shop is read in the browser only (assets/stamp-upload.js
     * fills this dialog from its text); «Eintragen und drucken» prints it on 62 mm and then records the purchase.
     */
    private function stampDialog(): string
    {
        $formId = self::STAMP_FORM;
        $line = static fn (string $name, string $label, array $options = []): string => '<label class="taxmod-dialog-line"><span class="taxmod-dialog-line-label">' . esc_html($label) . '</span>'
            . ListPage::field(InputKind::Line, $name, '', $options + ['form' => $formId, 'size' => '24', 'id' => 'taxship-stamp-' . preg_replace('/\W+/', '-', $name)]) . '</label>';
        $letters = '';
        // Nacht-Review 12.12., Nr. 29: the suggestions in the order of their names (free text stays possible, so it stays a suggestion list).
        $prices = LetterPrices::all();
        usort($prices, static fn (array $a, array $b): int => strnatcasecmp((string) $a['name'], (string) $b['name']));

        foreach ($prices as $letter) {
            $letters .= '<option value="' . esc_attr((string) $letter['name']) . '" data-cents="' . esc_attr((string) $letter['price_cents']) . '"></option>';
        }

        $body = '<p>' . esc_html__('Choose the stamp\'s PDF from the Post shop. It is only read here in the browser, not uploaded. Whatever can be read then appears in the fields; check it.', 'taxmod-shipping') . '</p>'
            . '<p>' . ListPage::button(__('Choose PDF', 'taxmod-shipping'), attributes: ['data-taxship-stamp-pick' => ''], icon: 'pdf', action: 'taxship-stamp-pick') . ' '
            . '<span data-taxship-stamp-state data-registered="' . esc_attr__('Registered mail', 'taxmod-shipping') . '" data-none="' . esc_attr__('No PDF chosen yet.', 'taxmod-shipping') . '" data-read="' . esc_attr__('Read:', 'taxmod-shipping') . '">' . esc_html__('No PDF chosen yet.', 'taxmod-shipping') . '</span></p>'
            . '<datalist id="taxship-stamp-letters">' . $letters . '</datalist>'
            . $line('product', __('Product', 'taxmod-shipping'), ['list' => 'taxship-stamp-letters'])
            . '<label class="taxmod-dialog-line"><span class="taxmod-dialog-line-label">' . esc_html__('Price', 'taxmod-shipping') . '</span>'
            . ListPage::field(InputKind::Decimal, 'price', '', ['form' => $formId, 'size' => '8', 'id' => 'taxship-stamp-price']) . ' €</label>'
            . $line('number', __('Tracking number', 'taxmod-shipping'))
            // D-1510: a receiver, if any, is a contact (D-1497); the stamp's address is shown, never stored (Stefan 20.11., privacy).
            . '<div class="taxmod-dialog-line"><span class="taxmod-dialog-line-label">' . esc_html__('Recipient (optional)', 'taxmod-shipping') . '</span>'
            . RecordPick::field('receiver_contact', (new Contacts())->pickTree(), null, $formId) . '</div>'
            . '<input type="hidden" name="stamp_pdf" value="" form="' . esc_attr($formId) . '">'
            . '<input type="hidden" name="mail_cart" value="" form="' . esc_attr($formId) . '"><input type="hidden" name="carrier" value="' . esc_attr(LetterRates::CARRIER) . '" form="' . esc_attr($formId) . '">'
            . '<p class="description" data-taxship-stamp-address data-label="' . esc_attr__('Address on the stamp (for viewing only, not saved):', 'taxmod-shipping') . '"></p>';

        return ListPage::dialogAction(self::STAMP_SWITCH, __('Stamp bought in the shop', 'taxmod-shipping'), __('Upload bought stamp', 'taxmod-shipping'), $body, 'action', self::STAMP, __('Enter and print', 'taxmod-shipping'), self::STAMP_FORM);
    }

    /** The stamp dialog's own form, empty: its fields join it by their form attribute, so it may stand outside any other form. */
    private function stampForm(): string
    {
        return '<form id="' . esc_attr(self::STAMP_FORM) . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-taxship-stamp-form>'
            . wp_nonce_field(self::STAMP, '_wpnonce', true, false) . self::saleField()
            . '<input type="hidden" name="action" value="' . esc_attr(self::STAMP) . '"></form>';
    }

    /** admin-post «Eintragen und drucken» (D-1507): capability → nonce → validate → record. The print happened in the browser. */
    public function stamp(): string
    {
        self::allowed();
        ListPage::nonce(self::STAMP);
        $text = static fn (string $name): string => sanitize_text_field(wp_unslash((string) ($_POST[$name] ?? '')));
        $product = $text('product');
        $price = DecimalText::typed($text('price'));
        $cents = $price === null ? 0 : Money::cents($price);

        if ($product === '' || $cents <= 0) {
            throw new ShippingError(__('The stamp\'s product and price are missing.', 'taxmod-shipping'));
        }

        $settings = new Settings();
        // Stefan 20.11.: the receiver is optional and never made from the stamp — no address is kept unless he picks a contact.
        $contact = absint($_POST['receiver_contact'] ?? 0);
        $name = $contact > 0 ? ((new Contacts())->names()[$contact] ?? '') : '';

        if ($contact > 0 && $name === '') {
            throw new ShippingError(__('This contact does not exist.', 'taxmod-shipping'));
        }

        // D-1511: a label from a mail may be DHL's; anything else is the Post shop's stamp.
        $carrier = $text('carrier');
        $carrier = in_array($carrier, MailLabels::CARRIERS, true) ? $carrier : LetterRates::CARRIER;
        $cart = (string) preg_replace('/[^A-Za-z0-9]/', '', $text('mail_cart'));
        $firm = $settings->carrierFirms()[$carrier] ?? 0;

        if ($firm === 0) {
            throw new ShippingError(sprintf(/* translators: %s: carrier */ __('Settings › Shipping lacks the company for %s.', 'taxmod-shipping'), strtoupper($carrier)));
        }

        $missing = ShipmentStore::roles()->missing();

        if ($missing !== []) {
            throw new ShippingError(__('The model does not know «Shipments» yet (missing roles):', 'taxmod-shipping') . ' ' . implode(', ', $missing));
        }

        $number = (string) preg_replace('/\s+/', '', $text('number'));
        $rate = new Rate($carrier, 'stamp', $product, $cents, $number !== '', 0);
        $reference = $cart === '' ? LabelOrigin::reference(LabelOrigin::UPLOAD, current_time('YmdHis')) : LabelOrigin::reference(LabelOrigin::MAIL, $cart);
        $purchase = Purchase::bought('', $rate, $name, ['carrier' => $carrier, 'reference' => $reference, 'state' => 'paid', 'numbers' => $number === '' ? [] : [$number]], current_time('mysql'));
        $id = (new ShipmentStore())->add($purchase, null, $contact, $settings->senderContact(), $firm, self::sale());
        $kept = $this->keep($id, (string) wp_unslash((string) ($_POST['stamp_pdf'] ?? '')));

        if ($cart !== '') {
            // Printed in the browser before this form was sent: the mail module now keeps the label two weeks, not thirty days.
            do_action(self::MAIL_LABEL_PRINTED, $cart);
        }

        return $kept === true ? self::url() : self::url(['taxship_unkept' => rawurlencode($kept)]);
    }

    /**
     * D-1513: the stamp's PDF, sent with the form as base64, sealed into the Etiketten module's store and marked printed (it was,
     * in the browser, before the form left). Answers true, or why it was not kept; the shipment stands either way.
     */
    private function keep(int $id, string $base64): bool|string
    {
        if ($base64 === '' || $id <= 0) {
            return true;
        }

        $pdf = base64_decode($base64, true);
        $answer = $pdf === false ? __('no PDF', 'taxmod-shipping') : apply_filters(self::POSTAGE_PUT, false, self::postageKey($id), $pdf);

        if ($answer === true) {
            do_action(self::POSTAGE_PRINTED, self::postageKey($id));

            return true;
        }

        return is_string($answer) ? $answer : __('The label module is missing.', 'taxmod-shipping');
    }

    private static function postageKey(int $id): string
    {
        return 'taxship-' . $id;
    }

    /** @var list<string>|null */
    private ?array $keptKeys = null;

    /** @return list<string> */
    private function keptKeys(): array
    {
        return $this->keptKeys ??= array_values(array_filter((array) apply_filters(self::POSTAGE_KEYS, []), 'is_string'));
    }

    /** admin-post «Kaufen»: capability → nonce → validate (the price shown is still the price) → act. */
    public function buy(): string
    {
        self::allowed();
        ListPage::nonce(self::BUY);

        $parcel = $this->parcelFromRequest($_POST);

        if (! $parcel instanceof Parcel) {
            throw new ShippingError(__('The shipment is incomplete.', 'taxmod-shipping'));
        }

        $carrier = sanitize_key(wp_unslash((string) ($_POST['carrier'] ?? '')));
        $product = sanitize_text_field(wp_unslash((string) ($_POST['product'] ?? '')));
        $shown = absint($_POST['price_cents'] ?? 0);
        $rate = $this->compare($parcel)->find($carrier, $product);

        if ($rate === null) {
            throw new ShippingError(__('This offer no longer exists. Please compare the rates again.', 'taxmod-shipping'));
        }

        if ($rate->priceCents !== $shown) {
            throw new ShippingError(sprintf(
                /* translators: 1: price shown, 2: price now */
                __('The price has changed (%1$s → %2$s). Nothing bought; please compare again.', 'taxmod-shipping'),
                self::euro($shown),
                self::euro($rate->priceCents)
            ));
        }

        $settings = new Settings();
        $contact = absint($_POST['receiver_contact'] ?? 0);
        $typed = Address::fromArray(array_map(static fn (mixed $v): string => is_scalar($v) ? sanitize_text_field(wp_unslash((string) $v)) : '', is_array($_POST['receiver'] ?? null) ? $_POST['receiver'] : []));
        $receiver = $contact > 0 ? (new Contacts())->address($contact) : $typed;

        if (! $receiver->isComplete()) {
            throw new ShippingError(__('Recipient incomplete: name, street, postcode and city are needed.', 'taxmod-shipping'));
        }

        // Everything the record needs is checked before the carrier is asked, so no cart is made that cannot be kept.
        $sender = $settings->sender();
        $firm = $settings->carrierFirms()[$rate->carrier] ?? 0;
        $missing = ShipmentStore::roles()->missing();

        if ($firm === 0) {
            throw new ShippingError(sprintf(/* translators: %s: carrier */ __('Settings › Shipping lacks the company for %s.', 'taxmod-shipping'), strtoupper($rate->carrier)));
        }

        if ($missing !== []) {
            throw new ShippingError(__('The model does not know «Shipments» yet (missing roles):', 'taxmod-shipping') . ' ' . implode(', ', $missing));
        }

        // D-1506: bought in the carrier's shop by the owner; this only records it, nothing is asked of a carrier module.
        $number = sanitize_text_field(wp_unslash((string) ($_POST['number'] ?? '')));
        $answer = $rate->shopUrl !== ''
            ? ['carrier' => $rate->carrier, 'reference' => LabelOrigin::reference(LabelOrigin::SHOP, current_time('YmdHis')), 'state' => 'paid', 'numbers' => $number === '' ? [] : [$number]]
            : apply_filters(Plugin::BUY, null, $rate->toArray(), ['sender' => $sender->toArray(), 'receiver' => $receiver->toArray(), 'email' => $settings->email()]);
        $purchase = Purchase::bought('', $rate, $receiver->name, is_array($answer) ? $answer : null, current_time('mysql'));
        (new ShipmentStore())->add($purchase, $parcel, $contact > 0 ? $contact : $typed, $settings->senderContact(), $firm, self::sale());

        return self::url();
    }

    public function status(): string
    {
        try {
            $purchase = $this->purchaseFromPost(self::STATUS);
            $answer = apply_filters(Plugin::STATUS, null, ['carrier' => $purchase->rate->carrier, 'reference' => $purchase->reference]);
            $updated = $purchase->withStatus(is_array($answer) ? $answer : null);

            if ($updated != $purchase) {
                (new ShipmentStore())->update((int) $purchase->id, $updated);
            }
        } catch (ShippingError $failure) {
            self::refused($failure);
        }

        return self::came();
    }

    /** What a label's act refuses is said on the view the act came from, not on the front page (Nacht-Review 12.12., Nr. 10). */
    private static function refused(ShippingError $failure): never
    {
        ListPage::fail($failure->getMessage(), self::came());
    }

    /**
     * Nacht-Review 12.12., Nr. 10 (D-1377): an act of a label goes back to the view it came from — the single label, «Alle
     * Etiketten» or the front. `$gone`: the shipment was removed, so its single view is no more and the list of all is the way back.
     */
    private static function came(bool $gone = false): string
    {
        parse_str((string) wp_parse_url((string) wp_get_referer(), PHP_URL_QUERY), $from);

        return ($from['module'] ?? '') === Plugin::SLUG ? self::url(LabelView::after($from, $gone)) : self::url();
    }

    /** Only on the owner's click (D-1496): one job to the default printer of his workplace (D-1502). */
    public function printLabel(): string
    {
        try {
            $purchase = $this->purchaseFromPost(self::PRINT);
            $number = $this->numberOf($purchase, $_POST);
            // D-1502: printed on the default printer of the person's workplace, as every label (Stefan 20.11.: no printer of the module's own).
            $queue = (new WorkplacePrinters())->queue(0);

            if ($queue === '') {
                throw new ShippingError(__('There is no printer at your workplace: assign one under Settings › Print › Workplaces and choose it under user settings.', 'taxmod-shipping'));
            }

            ModelDoor::shared()->queuePrint($this->label($purchase, $number), 'versand-' . $purchase->rate->carrier, $number, strtoupper($purchase->rate->carrier) . ' ' . $number, 1, ['queue' => $queue]);
        } catch (ShippingError $failure) {
            self::refused($failure);
        }

        return self::came();
    }

    /** The label PDF to the browser: the one place this module sends bytes itself (CD-8: a file, not markup). */
    public function download(): void
    {
        self::allowed();
        $id = sanitize_text_field(wp_unslash((string) ($_GET['purchase'] ?? '')));
        ListPage::nonce(self::DOWNLOAD . $id);
        $purchase = (new ShipmentStore())->find((int) $id) ?? throw new ShippingError(__('This shipment does not exist.', 'taxmod-shipping'));
        $number = $this->numberOf($purchase, $_GET);
        $pdf = $this->label($purchase, $number);

        nocache_headers();
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="etikett-' . $number . '.pdf"');
        header('Content-Length: ' . strlen($pdf));
        print $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary PDF
        exit;
    }

    /** D-1511: the PDF of a label from a mail, fetched by the mail module (stored links only), to the browser for reading and printing. */
    public function mailPdf(): void
    {
        self::allowed();
        ListPage::nonce(self::MAIL_PDF);
        $link = esc_url_raw(rawurldecode(wp_unslash((string) ($_GET['link'] ?? ''))));
        $pdf = apply_filters(self::MAIL_LABEL_PDF, null, $link);

        if (! is_string($pdf) || ! str_starts_with($pdf, '%PDF')) {
            throw new ShippingError(__('This stamp\'s PDF can no longer be fetched.', 'taxmod-shipping'));
        }

        nocache_headers();
        header('Content-Type: application/pdf');
        header('Content-Length: ' . strlen($pdf));
        print $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary PDF
        exit;
    }

    /** D-1513: a kept stamp from the Etiketten module's store to the browser, for printing again. */
    public function keptPdf(): void
    {
        self::allowed();
        $id = absint($_GET['purchase'] ?? 0);
        ListPage::nonce(self::KEPT_PDF . $id);
        $pdf = apply_filters(self::POSTAGE_GET, null, self::postageKey($id));

        if (! is_string($pdf) || ! str_starts_with($pdf, '%PDF')) {
            throw new ShippingError(__('This stamp is no longer stored (deleted 14 days after printing). Please choose the PDF again.', 'taxmod-shipping'));
        }

        nocache_headers();
        header('Content-Type: application/pdf');
        header('Content-Length: ' . strlen($pdf));
        print $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary PDF
        exit;
    }

    public function remove(): string
    {
        try {
            (new ShipmentStore())->remove((int) $this->purchaseFromPost(self::REMOVE)->id);
        } catch (ShippingError $failure) {
            self::refused($failure);
        }

        return self::came(true);
    }

    private function label(Purchase $purchase, string $number): string
    {
        $pdf = apply_filters(Plugin::LABEL, null, $purchase->rate->carrier, $number);

        if ($pdf instanceof \WP_Error) {
            throw new ShippingError($pdf->get_error_message());
        }

        if (! is_string($pdf) || ! str_starts_with($pdf, '%PDF')) {
            throw new ShippingError(__('The service delivers no label for this number.', 'taxmod-shipping'));
        }

        return $pdf;
    }

    /** @param array<string, mixed> $source */
    private function numberOf(Purchase $purchase, array $source): string
    {
        $number = preg_replace('/[^A-Za-z0-9]/', '', sanitize_text_field(wp_unslash((string) ($source['number'] ?? '')))) ?? '';

        if (! $purchase->isPaid() || ! in_array($number, $purchase->numbers, true)) {
            throw new ShippingError(__('The label is only available after payment.', 'taxmod-shipping'));
        }

        return $number;
    }

    private function purchaseFromPost(string $action): Purchase
    {
        self::allowed();
        $id = sanitize_text_field(wp_unslash((string) ($_POST['purchase'] ?? '')));
        ListPage::nonce($action . $id);

        return (new ShipmentStore())->find((int) $id) ?? throw new ShippingError(__('This shipment does not exist.', 'taxmod-shipping'));
    }

    private static function allowed(): void
    {
        if (! current_user_can(ShippingRights::SHIP)) {
            ListPage::fail(__('No permission.', 'taxmod-shipping'), self::url());
        }
    }

    /** Without the Etiketten module there is no postage print and no button for it. */
    private static function canPrintPostage(): bool
    {
        return wp_script_is(self::LABEL62, 'registered');
    }

    private static function euro(int $cents): string
    {
        return ListPage::number(Money::decimal($cents)) . ' €';
    }
}
