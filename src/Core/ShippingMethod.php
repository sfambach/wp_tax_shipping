<?php declare(strict_types=1);

namespace TaxmodShipping\Core;

/**
 * A shipping method an offer can name (Stefan 07.12.): eBay's service on ebay.de (code and carrier) and its postage over time —
 * each price holds from its date on («gültig ab»), so the 2027 tariffs can be entered ahead.
 */
final class ShippingMethod
{
    /**
     * @param list<array{from: string, amount: float}> $prices oldest first, `from` as Y-m-d
     * @param list<array{price: int, from: string, amount: float}> $parts the price records behind them, for a correction
     */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly string $service,
        public readonly string $carrier,
        public readonly array $prices,
        public readonly array $parts = [],
        /** The letter product («Briefprodukt») whose format the method keeps, 0 when none is linked. */
        public readonly int $letter = 0,
    ) {
    }

    /** The postage on that day (Y-m-d): the latest price from that day or before; null when none holds yet. */
    public function priceOn(string $day): ?float
    {
        $found = null;

        foreach ($this->prices as $price) {
            if ($price['from'] <= $day) {
                $found = $price['amount'];
            }
        }

        return $found;
    }

    /** @return array{from: string, amount: float}|null the first price after that day (Y-m-d), null when none is entered ahead */
    public function nextPrice(string $day): ?array
    {
        foreach ($this->prices as $price) {
            if ($price['from'] > $day) {
                return $price;
            }
        }

        return null;
    }

    /** @return array{id: int, name: string, service: string, carrier: string, price: ?float, prices: list<array{from: string, amount: float}>} */
    public function toArray(string $day): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'service' => $this->service, 'carrier' => $this->carrier, 'price' => $this->priceOn($day), 'prices' => $this->prices];
    }
}
