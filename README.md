# Taxmod Nexar

Nexar (Octopart) connection for the [Taxonomy Modeller](https://github.com/sfambach/wp-taxonomy-modeler) (WordPress plugin).

**Status 0.0.1 (needs modeller 0.2.343: limited HTTP port D-1713 and `StoredSecrets`; Taxmod Stock with `breaks` (Lager #347)):**

- **Supply search** (Nexar GraphQL API, `supSearch`): with the client ID and client secret of an app at portal.nexar.com
  (scope `supply.domain`) — tab «Nexar», stored encrypted in the modeller's vault, or `TAXNEXAR_CLIENT_ID` /
  `TAXNEXAR_CLIENT_SECRET` in wp-config.php — the purchasing page «Einkauf» of [Taxmod Stock](https://github.com/sfambach/wp_tax_stock)
  shows the offers of the **authorized distributors** Nexar knows (Mouser, DigiKey, Farnell, TME …; not Reichelt) per position
  (filter `taxmod_supplier_offers`, D-1027 E6). Each offer goes out **under the distributor's name**, so it lands in that shop's
  column; Nexar's spellings are mapped to the register's (`Digi-Key` → `DigiKey`). The tab has a **checklist of the
  distributors** (the usual ones plus every one Nexar has brought so far); **Mouser is off from the start**, as it has a module
  of its own. A distributor not yet listed is shown until it is switched off. The filter runs after the own supplier modules (priority 20): where Mouser's own API already offers the same
  number, that offer stays.
- Per offer: order number, maker and maker number, stock, minimum and multiple, and the price breaks **as read** in the
  distributor's currency (euro when quoted, else the first one; the modeller converts, Taxmod Stock picks the break).
- **Quota:** Nexar's plans count matched parts a month (Standard 2000). A search asks for 3 parts and is kept for a day; every
  call goes through the modeller's limited HTTP port (D-1713: at most 1 call a second and 21 a day — the daily token plus 20
  searches, 60 parts). The access token is kept for its day.
- **BOM:** when Taxmod Stock asks a shop for a whole demand, it first names all numbers (action `taxmod_supplier_offers_prefetch`); the module asks them in `supMultiMatch` calls of 20 and keeps each answer as if searched alone — a BOM of 30 lines takes 2 calls instead of 30 (Nexar still counts every part).
- **Not yet:** cart and orders.

Every shop connection is a module of its own (D-1006,
[concept](https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/import/module-schnitt.md)).

## Setup

1. Activate this module.
2. *Logistik → Einstellungen → Module → Nexar*: enter the keys under «API», tick the distributors and try the test search.

## Development

`composer install`, then `vendor/bin/phpunit` (core suite, no WordPress) and `php scripts/dev/load-order-check.php`.
The fixture in `tests/Core/fixtures` follows the documented answer shape and is synthetic.

## License

Copyright (C) 2026 Stefan Fambach (SteFam), https://www.fambach.net — [PolyForm Noncommercial 1.0.0](LICENSE.md).
Commercial use needs the owner's prior consent.

## Authors

- **Stefan Fambach** (SteFam) – idea and concept, review and testing – https://www.fambach.net
- **Claude** (Anthropic AI) – implementation, via Claude Code

## AI disclosure

This project is built with AI assistance. Stefan Fambach had the idea, wrote the concept and reviews and tests every change; the implementation (code and documentation) is written largely by Claude (Anthropic) via Claude Code.
