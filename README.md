# Taxmod Versand

Shipping for the [Taxonomy Modeller](https://github.com/sfambach/wp-taxonomy-modeler): enter a parcel, compare the rates
of every connected carrier cheapest first, buy the chosen label on the owner's click, print it on request.

**Status 0.0.17** (needs modeller 0.2.191 and the Lager module's logistics frame): page *Logistik › Warenausgang › Versand*,
settings *Logistik › Einstellungen › Versand* (sender, confirmation e-mail, carrier firms; labels print on the workplace's default printer, D-1502). Carriers: DHL Online
Frankierung via [wp_tax_api_dhl](https://github.com/sfambach/wp_tax_api_dhl) 0.0.22 or later. Concept: [docs/konzept.md](docs/konzept.md).

## Size classes (Shop S2)

Stefan 06.12.2026 (card A): size classes klein / mittel / groß instead of fixed boxes — records of «Versandgrößenklassen» with
their largest edges («Höchstmaße»), heaviest and typical weight and a postage; packagings, materials («Größenklasse», «Stück je
Größenklasse») and sales point at them (roles `size_class`, `size_class_*`, `packaging_size_class`, `material_size_class`,
`material_size_count`, all optional). For other modules:

- `taxmod_shipping_size_classes` → the classes, smallest first, edges in millimetres (21,5 / 0,5 cm kept);
- `taxmod_shipping_size_class_suggest` (`['items' => [[material, quantity], …]]`) → `['class' => id|0, 'classes' => [id => name]]`:
  each piece takes its share of its own class («3 per klein» = a third); several kinds packed together are divided by the fill
  factor 0.8; the typical weight must not pass the class's heaviest; never below the pieces' own largest class (the
  «Kuvert» without tracking is the customer's choice, not proposed for a piece of «klein»). Used by the sales module at «Packen».

## Shipping method of a parcel (2.0 G4)

Stefan 27.12.2026 (card «Ja, in 2.0 bauen»): the parcel form has «Versandart», a record of «Versandarten». Opened for a sale
(«Zum Versand»), it is preset with the sale's method (`taxmod_sales_shipping_method`, the sales module: chosen at «Packen» or
eBay's of the order); a choice in the form wins. The rates of the method's carrier (by eBay's service code, else its carrier's
name) come first and are marked, the others stay below; its postage stands above them. For other modules:
`taxmod_shipping_method_of_service` (eBay service code) → the method with that code, 0 when none.

## Development

`composer install`, then `vendor/bin/phpunit` (core suite, no WordPress).
