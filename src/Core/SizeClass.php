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
        public readonly int $lengthCm,
        public readonly int $widthCm,
        public readonly int $heightCm,
        public readonly int $maxGrams,
        public readonly int $typicalGrams,
        public readonly ?float $postage,
    ) {
    }

    /** cm³; 0 while the edges are not kept. */
    public function volume(): int
    {
        return $this->lengthCm * $this->widthCm * $this->heightCm;
    }

    /** @return array{id: int, name: string, length_cm: int, width_cm: int, height_cm: int, max_g: int, typical_g: int, postage: ?float} */
    public function toArray(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'length_cm' => $this->lengthCm, 'width_cm' => $this->widthCm, 'height_cm' => $this->heightCm,
            'max_g' => $this->maxGrams, 'typical_g' => $this->typicalGrams, 'postage' => $this->postage];
    }
}
