# Changelog

## 1.0.0 — 2026-12-14

The owner accepted the UI and approved release with the known historical Git exposure of standard JHCIS credentials, internal database addresses, and facility workbooks. Those historical files are excluded from the v1.0.0 tree. Real MyISAM acceptance passed with a dedicated synthetic row, exact readback, verified deletion, and unchanged existing records. InnoDB results are simulated.

- Phase 1 adds XLS/XLSX, one-pass TMT/DC24/price comparison and independent display filters.
- Phase 2 adds persistent facility-specific scope, category item selection and PCUCODE verification.
- Phase 3 adds responsive presentation, database compatibility checks, engine-aware update reporting, HTTP file restrictions and handover documentation.
- Compact tables abbreviate DC24 and long descriptions in cells. The shared popover displays and copies full values.

The prior untagged baseline is the initial commit, with XLSX comparison, coverage, database updates and Excel-compatible export.
