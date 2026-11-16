# Changelog

All notable changes to `dashed-ecommerce-channable` will be documented in this file.

## v4.7.0 - 2026-11-16

### Added
- Het taakcentrum (het tabje Bezig) toont nu het verversen van de Channable-feed (handmatig als eigen taak, per uur en automatisch als één regel per dag) en de voorraadsync uit Channable als dagregel.
- Een feedjob die tegelijk met een handmatige start draait kan de taak van de beheerder niet meer afsluiten (`FeedProgress::claim()`).

## v4.6.1 - 2026-11-06

### Changed
- Order- en voorraadsync controleren eerst de instelling en lopen niet meer over elkaar.

## 1.0.0 - 202X-XX-XX

- initial release
