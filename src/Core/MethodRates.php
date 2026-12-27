<?php declare(strict_types=1);

namespace TaxmodShipping\Core;

/**
 * 2.0 G4 (Stefan 27.12., card «Ja, in 2.0 bauen»): the shipping method chosen at a sale or a parcel, laid against the
 * carriers' rates. A method names eBay's service (code and carrier), a rate a carrier module's product — they meet at the
 * carrier: the rates of the method's carrier come first, the others stay below, cheapest first as before.
 */
final class MethodRates
{
    /** The carrier code of the rates a method goes with: by eBay's service code, else by the carrier's name; '' when neither says. */
    public static function carrierOf(string $service, string $carrier): string
    {
        $code = strtoupper(trim($service));

        if (str_starts_with($code, 'DE_DEPOST') || str_starts_with($code, 'DE_DPBUECHER') || str_starts_with($code, 'DE_DEUTSCHEPOST')) {
            return LetterRates::CARRIER;
        }

        if (str_starts_with($code, 'DHL') || str_starts_with($code, 'DE_DHL')) {
            return 'dhl';
        }

        $name = strtolower($carrier);

        return match (true) {
            str_contains($name, 'dhl')  => 'dhl',
            str_contains($name, 'post') => LetterRates::CARRIER,
            default                     => '',
        };
    }

    /**
     * The rates of that carrier first, each part in the order it came; all of them as they came when the carrier is ''.
     *
     * @param list<Rate> $rates
     * @return list<Rate>
     */
    public static function first(array $rates, string $carrier): array
    {
        if ($carrier === '') {
            return $rates;
        }

        $fits = array_values(array_filter($rates, static fn (Rate $rate): bool => self::fits($rate, $carrier)));

        return [...$fits, ...array_values(array_filter($rates, static fn (Rate $rate): bool => ! self::fits($rate, $carrier)))];
    }

    public static function fits(Rate $rate, string $carrier): bool
    {
        return $carrier !== '' && strtolower($rate->carrier) === $carrier;
    }
}
