# Changelog

All notable changes to `dashed-ecommerce-channable` will be documented in this file.

## v4.9.2 - 2026-12-11

### Fixed
- `FeedHostGuard` eist per taal het eigen domein als die taal er een heeft, in plaats van elk domein van de site toe te laten.

## v4.9.1 - 2026-12-11

### Fixed
- `FeedHostGuard` laat links naar elk domein uit `dashed__site_domains` toe. Voorheen faalde de feed met "product linkt naar lovoraliving.de, terwijl de site lovora.nl is" zodra een site een tweede domein kreeg.

## v4.9.0 - 2026-12-11

### Added
- Eigen feedbestand per site (`channable-feed-{site}-{taal}.json`) voor sites met afwijkende prijs, voorraad of zichtbaarheid.

Vereist dashed-ecommerce-core >= 4.250 voor die bestanden.

## v4.8.1 - 2026-12-10

### Fixed
- `CreateJSONFeedsJob` neemt alleen openbare producten (`public = 1`) op. Een product dat na het bouwen van zijn feedrij op niet-openbaar werd gezet, bleef in de feed staan (en kreeg bij Google 'Productpagina niet beschikbaar' of een redirect). Zo stonden 15 verborgen familiebeeldjes-varianten in de feed.

## v4.8.0 - 2026-12-10

### Added
- `FeedHostGuard`: `CreateJSONFeedsJob` schrijft geen feedbestand en faalt met een duidelijke fout als `app.url` een lokale omgeving is (`.test`, `.local`, localhost, IP) of als een feedlink bij een andere host hoort dan `app.url` (www telt niet mee). Extra toegestane hosts via `config('dashed-ecommerce-channable.allowed_feed_hosts')`. Reden: een lokale run schreef via de gedeelde `dashed`-disk 1143 `https://lovora.test`-links in de live feed en Google Merchant Center keurde die producten af. Regels zonder of met een relatieve link tellen mee in een waarschuwing in de log, maar houden de feed niet tegen.
- De job faalt direct (geen tien nieuwe pogingen) en een sync-run via `channable:create-json-feeds` stopt met de foutmelding.

### Changed
- `ChannableProductResource` gebruikt de eigen variant-URL (`getUrl(null, true)`), net als `ProductFeedResource` in ec-core.

## v4.7.0 - 2026-11-16

### Added
- Het taakcentrum (het tabje Bezig) toont nu het verversen van de Channable-feed (handmatig als eigen taak, per uur en automatisch als één regel per dag) en de voorraadsync uit Channable als dagregel.
- Een feedjob die tegelijk met een handmatige start draait kan de taak van de beheerder niet meer afsluiten (`FeedProgress::claim()`).

## v4.6.1 - 2026-11-06

### Changed
- Order- en voorraadsync controleren eerst de instelling en lopen niet meer over elkaar.

## 1.0.0 - 202X-XX-XX

- initial release
