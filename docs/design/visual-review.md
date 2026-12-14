# Phase 3 visual revision

[Homepage reference](homepage-reference.png) defines the emerald navigation, facility strip, split import panel, seven metrics and the paired comparison and filter panels. The results toolbar exposes the search handler and existing filter reset. Download remains on the update page with its original selection semantics. Screenshots show actual application values and the empty result state of a fresh session.

Browser layout checked across all four routes at 2560, 1920, 1600, 1440, 1366, 1280, 1024, 768 and 390 CSS pixels. Checked DC24 visibility, keyboard open/close and focus return in the connection dialog, and the category 06 editor. The existing real MySQL write acceptance remains separate.

Local screenshots are stored in `docs/design/visual-review/` for owner review.

## Final polish

Populated screenshots are in `docs/design/final-polish/`. The existing left summary and navbar were retained. The right panel groups filters, the results table gives long names dedicated space, and the connection dialog pairs related fields.

The local APPROVED workbook showed 597 Excel rows, 245 scoped matches, 220 excluded matches, and 132 genuinely missing. JHCIS totals were 7,444 overall, 359 scoped and 7,085 excluded. The workspace and Downloads did not contain the referenced `all_drug.xls`, so its row-level counts were not reverified. Browser checks covered populated filters and navigation, coverage search, Export Excel, modal focus and category 06 selection. All four routes showed no page-level horizontal overflow at the nine requested widths. No JHCIS writes were performed.

## Compact tables

DC24 shows five characters and three dots when shortened. The shared popover reveals and copies the full original text. Drug names and descriptions wrap to two lines each in cells, with the complete Thai or English text in the popover. Search, sort keys, comparison and export continue using full values.

Populated local captures are in `docs/design/compact-table/`. The 245-row comparison was checked at 390, 768, 1280, 1366, 1440, 1920 and 2560 CSS pixels, alongside Coverage, Update and Settings. MySQL write acceptance was verified separately and is recorded in the README.

The owner accepted this design for v1.0.0. The populated review images are local evidence and are excluded from publication because they show actual facility data. The reference mockup remains available for design context.
