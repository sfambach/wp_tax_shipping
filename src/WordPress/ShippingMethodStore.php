<?php declare(strict_types=1);

namespace TaxmodShipping\WordPress;

use Taxmod\WordPress\ModelDoor;
use TaxmodShipping\Core\ShippingMethod;
use TaxmodShipping\Core\Packagings;
use TaxmodShipping\Core\ShippingMethods;

/**
 * The shipping methods (Stefan 07.12.) for other modules, read in a few queries whatever their number (CD-7):
 *
 * - `apply_filters('taxmod_shipping_methods', null, ['day' => 'Y-m-d'])` → list of {@see ShippingMethod::toArray()} with the
 *   price of that day (default today);
 * - `apply_filters('taxmod_shipping_methods_for', null, ['thing' => material])` → list of method ids the first holding
 *   «Versandregel» names (the modeller's rule book, D-1541: «Knoten» against the material's groups, then its filters); [] when none;
 * - `apply_filters('taxmod_shipping_method_of_service', 0, $code)` → the method with eBay's service code, 0 when none (2.0 G4).
 *
 * Seeding (Einstellungen › Versand): eBay's domestic services on ebay.de (`taxmod_ebay_shipping_services`) become methods, one
 * per service code, with the Post/DHL tariff of that code; a method without price gets it filled in, prices are his to change after.
 * Without the role «shipping_method» both answer what came in.
 */
final class ShippingMethodStore
{
    public const METHODS = 'taxmod_shipping_methods';
    public const FOR = 'taxmod_shipping_methods_for';
    public const EBAY_SERVICES = 'taxmod_ebay_shipping_services';
    public const SEED = 'taxship_seed_methods';
    public const CORRECT = 'taxship_correct_method_prices';
    private const NODE = 1;

    /** @var array<int, ShippingMethod>|null */
    private ?array $all = null;

    public static function register(): void
    {
        add_filter(self::METHODS, static fn (mixed $previous, mixed $args = []): mixed => is_array($previous) || ShipmentStore::roles()->optional('shipping_method') === 0
            ? $previous
            : array_values(array_map(static fn (ShippingMethod $m): array => $m->toArray(self::day($args)), (new self())->all())), 10, 2);
        add_filter(self::FOR, static fn (mixed $previous, mixed $args = []): mixed => is_array($previous) || ShipmentStore::roles()->optional('shipping_rule') === 0
            ? $previous
            : (new self())->forThing(is_array($args) ? (int) ($args['thing'] ?? 0) : 0), 10, 2);
        // 2.0 G4: the method of eBay's service code, so a sale from eBay is preset with what the buyer chose.
        add_filter(self::OF_SERVICE, static fn (mixed $previous, mixed $service = ''): mixed => (is_int($previous) && $previous > 0) || ShipmentStore::roles()->optional('shipping_method') === 0
            ? $previous
            : self::shared()->ofService(is_string($service) ? $service : ''), 10, 2);
        // Stefan 28.12. («so kann ich Großbrief vom Maxi nicht unterscheiden»): each method a choice offers says today's price, the next
        // one entered ahead and, for a letter, its format — in the offer's «Versandarten» and wherever else methods are chosen.
        add_filter(self::OFFER_WORDS, static fn (mixed $words, int $node = 0, array $records = []): mixed => $node <= 0 || $node !== ShipmentStore::roles()->optional('shipping_method')
            ? $words
            : (is_array($words) ? $words : []) + self::shared()->words(array_values(array_filter(array_map('intval', $records)))), 10, 3);
        // Stefan 22.12. («versandart + macht nix»): methods come from eBay's services, never by hand — the «+» of a chooser of
        // «Versandarten» leads to Einstellungen › Versand, where «Take over shipping methods from eBay» makes them.
        add_filter(self::CREATE_URL, static fn (mixed $url, int $node = 0): mixed => self::createUrl($url, $node, ShipmentStore::roles()->optional('shipping_method'), SettingsPage::url() . '#taxship-methods'), 5, 2);
    }

    /** The modeller's `taxmod_offer_words`: words after the records a choice offers. */
    public const OFFER_WORDS = 'taxmod_offer_words';

    /**
     * What tells the methods apart in a choice: «1,80 € · ab 01.01.2027 2,35 € · bis 35,3 × 25 × 2 cm, 500 g»; «ohne Preis» where none
     * holds today. The letter formats are read in two queries whatever the number of methods (CD-7).
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    public function words(array $ids): array
    {
        $all     = $this->all();
        $day     = current_time('Y-m-d');
        $methods = array_values(array_filter(array_map(static fn (int $id): ?ShippingMethod => $all[$id] ?? null, $ids)));
        $amounts = $this->priceWords($methods);
        $formats = $this->letterFormats();
        $out     = [];

        foreach ($methods as $method) {
            $now   = self::partOn($method, $day);
            $next  = $method->nextPrice($day);
            $parts = [$now === null ? __('no price', 'taxmod-shipping') : ($amounts[$now] ?? '')];

            if ($next !== null && ($word = $amounts[self::partFrom($method, $next['from'])] ?? '') !== '') {
                /* translators: 1: date, 2: price as the modeller shows it */
                $parts[] = sprintf(__('from %1$s %2$s', 'taxmod-shipping'), date_i18n(get_option('date_format') ?: 'd.m.Y', (int) strtotime($next['from'])), $word);
            }

            if (isset($formats[$method->letter])) {
                $parts[] = $formats[$method->letter];
            }

            $out[$method->id] = implode(' · ', array_filter($parts));
        }

        return $out;
    }

    /** The price record that holds on that day, null when none does. */
    private static function partOn(ShippingMethod $method, string $day): ?int
    {
        $found = null;

        foreach ($method->parts as $part) {
            if ($part['from'] <= $day && ($found === null || $part['from'] >= $found['from'])) {
                $found = $part;
            }
        }

        return $found === null ? null : $found['price'];
    }

    private static function partFrom(ShippingMethod $method, string $from): int
    {
        foreach ($method->parts as $part) {
            if ($part['from'] === $from) {
                return $part['price'];
            }
        }

        return 0;
    }

    /**
     * Design check 29.12. (G21): the amounts as the modeller shows them, currency from the record — one run for all (CD-7).
     *
     * @param list<ShippingMethod> $methods
     * @return array<int, string> price record → «1,80 €»
     */
    private function priceWords(array $methods): array
    {
        $field  = ShipmentStore::roles()->optional('price_valid_amount');
        $prices = array_values(array_unique(array_merge([], ...array_map(static fn (ShippingMethod $m): array => array_column($m->parts, 'price'), $methods))));

        return $field === 0 || $prices === [] ? [] : (ModelDoor::shared()->fieldWords($prices, [$field])[$field] ?? []);
    }

    /** @var array<int, string>|null letter product → «bis 35,3 cm × 25 cm × 2 cm, 500 g» */
    private ?array $formats = null;

    /**
     * The letter products' limits as the modeller shows them (G21: value and unit from the record, nothing formatted here).
     *
     * @return array<int, string>
     */
    private function letterFormats(): array
    {
        if ($this->formats !== null) {
            return $this->formats;
        }

        $r       = ShipmentStore::roles();
        $letters = array_keys($this->letterLimits());
        $edges   = array_values(array_filter(array_map(static fn (string $role): int => $r->optional($role), ['letter_max_length', 'letter_max_width', 'letter_max_height'])));
        $weight  = $r->optional('letter_max_weight');
        $words   = $letters === [] ? [] : ModelDoor::shared()->fieldWords($letters, array_values(array_filter([...$edges, $weight])));
        $out     = [];

        foreach ($letters as $id) {
            $size  = implode(' × ', array_filter(array_map(static fn (int $field): string => trim((string) ($words[$field][$id] ?? '')), $edges)));
            $grams = $weight > 0 ? trim((string) ($words[$weight][$id] ?? '')) : '';

            if ($size !== '' || $grams !== '') {
                /* translators: the letter's largest size and weight as the modeller shows them, such as «35,3 cm × 25 cm × 2 cm, 500 g» */
                $out[$id] = sprintf(__('up to %s', 'taxmod-shipping'), implode(', ', array_filter([$size, $grams])));
            }
        }

        return $this->formats = $out;
    }

    /** The modeller's `taxmod_record_create_url` (D-1666): where a record of a node is made from a record dialog. */
    public const CREATE_URL = 'taxmod_record_create_url';

    /** Einstellungen › Versand for the node of the shipping methods; any other node keeps what came in. */
    public static function createUrl(mixed $url, int $node, int $methods, string $settings): mixed
    {
        return $methods > 0 && $node === $methods ? $settings : $url;
    }

    private static ?self $shared = null;

    /** One store per request for the filters asked once per row (Prüftor D-1844, CD-7): all() reads the methods once. */
    public static function shared(): self
    {
        return self::$shared ??= new self();
    }

    /** 2.0 G4: `apply_filters('taxmod_shipping_method_of_service', 0, $code)` → the method with eBay's service code, or 0. */
    public const OF_SERVICE = 'taxmod_shipping_method_of_service';

    /** The first method (by name) with that eBay service code; 0 when none has it. */
    public function ofService(string $service): int
    {
        $service = trim($service);

        foreach ($service === '' ? [] : $this->all() as $method) {
            if (strcasecmp($method->service, $service) === 0) {
                return $method->id;
            }
        }

        return 0;
    }

    /** @return array<int, ShippingMethod> by name */
    public function all(): array
    {
        if ($this->all !== null) {
            return $this->all;
        }

        $r    = ShipmentStore::roles();
        $node = $r->optional('shipping_method');

        if ($node === 0) {
            return $this->all = [];
        }

        $door    = ModelDoor::shared();
        $records = $door->records($node);
        $prices  = self::pointedAt($records, [$r->optional('method_prices')]);
        $parts   = $prices === [] ? [] : $door->valuesOf($prices);
        $money   = self::pointedAt($parts, [$r->optional('price_valid_amount')]);
        $parts  += $money === [] ? [] : $door->valuesOf($money);

        return $this->all = ShippingMethods::of($r, $records, $parts);
    }

    /** @return list<int> the methods of the first rule that holds for this material; [] when none holds */
    public function forThing(int $thing): array
    {
        $r = ShipmentStore::roles();

        if ($thing <= 0 || $r->optional('shipping_rule') === 0) {
            return [];
        }

        $door    = ModelDoor::shared();
        $rules   = $door->records($r->optional('shipping_rule'));
        $filters = self::pointedAt($rules, [$r->optional('rule_filters')]);
        $filters = $filters === [] ? [] : $door->valuesOf($filters);
        $book    = [];
        $fields  = [];

        foreach ($rules as $id => $values) {
            $node = (int) (($values[$r->optional('rule_node')] ?? [])[0] ?? 0);
            $own  = [];

            foreach ($values[$r->optional('rule_filters')] ?? [] as $filter) {
                $f        = $filters[(int) $filter] ?? [];
                $field    = (int) (($f[$r->optional('filter_field')] ?? [])[0] ?? 0);
                $operator = trim((string) (($f[$r->optional('filter_operator')] ?? [])[0] ?? ''));

                if ($field > 0) {
                    $fields[] = $field;
                    // As the print rules: an empty operator is «gleich»; one not built is passed on and never holds (D-1541).
                    $own[] = ['field' => $field, 'value' => trim((string) (($f[$r->optional('filter_value')] ?? [])[0] ?? '')),
                        'operator' => $operator === '' || $operator === (string) $r->optional('operator_equals') ? 'equals' : $operator];
                }
            }

            if ($node > 0 && ($values[$r->optional('shipping_rule_methods')] ?? []) !== []) {
                $book[] = ['id' => (int) $id, 'position' => (int) (($values[$r->optional('shipping_rule_position')] ?? [])[0] ?? 0), 'conditions' => [self::NODE => $node], 'filters' => $own];
            }
        }

        if ($book === []) {
            return [];
        }

        $group  = $door->nodesOf([$thing])[$thing] ?? 0;
        $values = $fields === [] ? [] : ($door->valuesOf([$thing])[$thing] ?? []);
        $found  = $door->firstRule($book, [self::NODE => self::groupPath($group)], array_intersect_key($values, array_flip($fields)));

        return $found === null ? [] : array_values(array_map('intval', $rules[$found][$r->optional('shipping_rule_methods')] ?? []));
    }

    /** @return list<int> the material's group and every group above it */
    private static function groupPath(int $group): array
    {
        $root = ShipmentStore::roles()->optional('material_root');
        $tree = $root === 0 || $group === 0 ? [] : ModelDoor::shared()->tree($root);
        $path = [];

        for ($at = $group; $at > 0 && count($path) < 16; $at = $tree[$at]['parent'] ?? 0) {
            $path[] = $at;

            if (! isset($tree[$at])) {
                break;
            }
        }

        return $path;
    }

    /**
     * Seeds the methods from eBay's services: one record per service code not there yet, with the tariff of its code; a method
     * already there without any price gets that tariff filled in (22.12.). A method with a price keeps it — his to change.
     *
     * @param array<string, array{name: string, carrier: string}> $services code → name, carrier
     * @return int how many were made or filled
     */
    public function seed(array $services): int
    {
        $r    = ShipmentStore::roles();
        $node = $r->optional('shipping_method');

        if ($node === 0 || $services === []) {
            return 0;
        }

        $known = [];

        foreach ($this->all() as $method) {
            $known[$method->service] = $method;
        }

        $changes = [];
        $n       = 0;
        $letters = $this->letterProducts();

        foreach ($services as $code => $service) {
            $code = (string) $code;

            if ($code === '') {
                continue;
            }

            $prices = self::priceParts(ShippingMethods::tariffFor($code));

            $letter = $letters[ShippingMethods::LETTER_RANK_OF_CODE[$code] ?? -1] ?? 0;

            if (isset($known[$code])) {
                $fill = array_filter([
                    (string) $r->optional('method_prices') => $known[$code]->prices === [] ? $prices : [],
                    (string) $r->optional('method_letter') => $known[$code]->letter === 0 && $letter > 0 ? (string) $letter : '',
                ], static fn (mixed $v): bool => $v !== '' && $v !== []);

                if ($fill !== []) {
                    $changes[] = ['op' => 'set_values', 'record' => (string) $known[$code]->id, 'values' => $fill];
                    ++$n;
                }

                continue;
            }

            $ref       = 'm' . (++$n);
            $changes[] = ['op' => 'create_record', 'ref' => $ref, 'node' => (string) $node];
            $changes[] = ['op' => 'set_values', 'record' => '@' . $ref, 'values' => array_filter([
                (string) $r->optional('label')          => $service['name'],
                (string) $r->optional('method_service') => $code,
                (string) $r->optional('method_carrier') => $service['carrier'],
                (string) $r->optional('method_prices')  => $prices,
                (string) $r->optional('method_letter')  => $letter > 0 ? (string) $letter : '',
            ], static fn (mixed $v): bool => $v !== '' && $v !== [])];
        }

        if ($changes !== []) {
            ModelDoor::inAct(static fn () => ModelDoor::shared()->write($changes));
        }

        $this->all = null;

        return $n;
    }

    /** @return list<int> the letter products smallest first, for linking eBay's letter codes (28.12.); [] without the roles */
    private function letterProducts(): array
    {
        $r = ShipmentStore::roles();

        return $r->optional('letter_product') === 0 || $r->optional('method_letter') === 0 ? [] : ShippingMethods::lettersBySize($this->letterLimits());
    }

    /** @var array<int, array{grams: int, edges: list<int>}>|null letter product → its limits, read once (CD-7) */
    private ?array $limits = null;

    /** @return array<int, array{grams: int, edges: list<int>}> */
    private function letterLimits(): array
    {
        if ($this->limits !== null) {
            return $this->limits;
        }

        $r = ShipmentStore::roles();

        if ($r->optional('letter_product') === 0) {
            return $this->limits = [];
        }

        $door    = ModelDoor::shared();
        $records = $door->records($r->optional('letter_product'));
        $roles   = ['letter_max_length', 'letter_max_width', 'letter_max_height', 'letter_max_weight'];
        $parts   = self::pointedAt($records, array_map(static fn (string $role): int => $r->optional($role), $roles));
        $parts   = $parts === [] ? [] : $door->valuesOf($parts);
        $out     = [];

        foreach ($records as $id => $values) {
            $part  = static fn (string $role): array => $parts[(int) (($values[$r->optional($role)] ?? [])[0] ?? 0)] ?? [];
            $edges = array_values(array_filter([Packagings::scaled($r, $part('letter_max_length'), -3), Packagings::scaled($r, $part('letter_max_width'), -3), Packagings::scaled($r, $part('letter_max_height'), -3)]));
            rsort($edges);
            $out[(int) $id] = ['grams' => Packagings::scaled($r, $part('letter_max_weight'), 0), 'edges' => $edges];
        }

        return $this->limits = $out;
    }

    /**
     * The methods whose prices are still exactly what the seeding by name wrote before 22.12. and that their code prices
     * otherwise — what «Correct preset prices» changes; a price he changed keeps the method out.
     *
     * @return list<array{method: ShippingMethod, prices: list<array{from: string, amount: float}>}>
     */
    public function corrections(): array
    {
        $out = [];

        foreach ($this->all() as $method) {
            $prices = ShippingMethods::correction($method);

            if ($prices !== null) {
                $out[] = ['method' => $method, 'prices' => $prices];
            }
        }

        return $out;
    }

    /**
     * Writes {@see corrections()} in one act: each price takes the tariff of its day; where the code has none the guessed prices
     * go. The act's change number takes it back (undo_act).
     *
     * @return int how many methods were corrected
     */
    public function correct(): int
    {
        $r       = ShipmentStore::roles();
        $changes = [];
        $fixes   = $this->corrections();

        foreach ($fixes as ['method' => $method, 'prices' => $prices]) {
            $by = array_column($prices, 'amount', 'from');

            foreach ($method->parts as $part) {
                $changes[] = isset($by[$part['from']])
                    ? ['op' => 'set_values', 'record' => (string) $part['price'], 'values' => [(string) $r->optional('price_valid_amount') => ['0' => [
                        (string) $r->field('money_amount') => number_format($by[$part['from']], 2, '.', ''),
                    ]]]]
                    : ['op' => 'remove_record', 'record' => (string) $part['price']];
            }
        }

        if ($changes !== []) {
            ModelDoor::inAct(static fn () => ModelDoor::shared()->write($changes));
        }

        $this->all = null;

        return count($fixes);
    }

    /**
     * The price parts for write-data: each a new part «gültig ab» with its amount in the default currency.
     *
     * @param list<array{from: string, amount: float}> $tariff
     * @return array<string, array<string, mixed>>
     */
    private static function priceParts(array $tariff): array
    {
        $r   = ShipmentStore::roles();
        $out = [];

        foreach ($tariff as $i => $price) {
            $out['p' . $i] = [
                (string) $r->optional('price_valid_from')   => $price['from'] . ' 00:00:00',
                (string) $r->optional('price_valid_amount') => ['neu' => [
                    (string) $r->field('money_amount') => number_format($price['amount'], 2, '.', ''),
                    (string) $r->field('money_unit')   => (string) $r->value('currency_default'),
                ]],
            ];
        }

        return $out;
    }

    private static function day(mixed $args): string
    {
        $day = is_array($args) ? (string) ($args['day'] ?? '') : '';

        return preg_match('~^\d{4}-\d{2}-\d{2}$~', $day) === 1 ? $day : current_time('Y-m-d');
    }

    /**
     * @param array<int, array<int, list<string>>> $records
     * @param list<int>                            $fields
     * @return list<int>
     */
    private static function pointedAt(array $records, array $fields): array
    {
        $out = [];

        foreach ($records as $values) {
            foreach ($fields as $field) {
                foreach ($field > 0 ? ($values[$field] ?? []) : [] as $id) {
                    if ((int) $id > 0) {
                        $out[(int) $id] = true;
                    }
                }
            }
        }

        return array_keys($out);
    }
}
