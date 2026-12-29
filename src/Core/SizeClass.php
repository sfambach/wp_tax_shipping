<?php declare(strict_types=1);

namespace TaxmodShipping\Core;

/**
 * A size class (Shop S2, Shop-Konzept «Größenklassen statt fester Kartons», Stefan 06.12. Karte A): klein, mittel, groß with
 * their largest edges, the heaviest and the typical weight and a postage. Packagings, materials and sales point at it.
 */
final class SizeClass
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly int $lengthMm,
        public readonly int $widthMm,
        public readonly int $heightMm,
        public readonly int $maxGrams,
        public readonly int $typicalGrams,
        public readonly ?float $postage,
    ) {
    }

    /** mm³ (edges kept to the millimetre: 21,5 × 15 × 0,5 cm); 0 while the edges are not kept. */
    public function volume(): int
    {
        return $this->lengthMm * $this->widthMm * $this->heightMm;
    }

    /** @return array{id: int, name: string, length_mm: int, width_mm: int, height_mm: int, max_g: int, typical_g: int, postage: ?float} */
    public function toArray(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'length_mm' => $this->lengthMm, 'width_mm' => $this->widthMm, 'height_mm' => $this->heightMm,
            'max_g' => $this->maxGrams, 'typical_g' => $this->typicalGrams, 'postage' => $this->postage];
    }
}
