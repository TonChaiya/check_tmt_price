# Project engineering guide

This is a server-rendered PHP application with vanilla JS and CSS. Work in this checkout. Preserve user changes, the ignored local configuration and the workbook format. The README documents setup, workflows and recovery.

- `index.php` handles HTTP, CSRF, facility checks, sessions, rendered views and legacy export.
- `src/Config.php` and `src/Database.php` load connection settings and open PDO connections.
- `src/DataScope.php` verifies facility identity and stores facility-keyed scope outside the served tree. `src/Compatibility.php` inspects server metadata and gates writes.
- `src/ExcelReader.php` reads the first worksheet with locked PhpSpreadsheet. `src/DrugMatcher.php` matches, compares and writes conditional updates.
- `src/scope-settings.php`, `assets/` and `tests/` contain the scope view, browser presentation and focused regression fixtures.
- `.htaccess` and `tools/local-router.php` define Apache and local preview HTTP entry points. `tools/analyze_cdrug.php` is an offline workbook diagnostic.

Only write the three supported `cdrug` columns: `tmtcode`, `drugcode24`, `sell`. Treat every other table and column as read-only. Never change the database schema or engines. Verify the authorized host, port, schema and facility before tests. Use synthetic fixtures by default. A live write test requires an identified disposable row, an exact before-image, conditional restoration, and a verified after-image. MyISAM cannot roll back.

Keep PHP formatting close to PSR-12, validate server-side, escape at output, use prepared statements, and test keyboard and responsive behavior where relevant. Do not stage local credentials, logs, uploaded files, backups, or clinic workbooks. Do not claim certification or production readiness from focused checks.

The approved Emerald & Slate UI is frozen for v1.0.0. Table display abbreviations must never become input to matching, search, export, or updates. Keep screenshots containing actual facility data in the ignored local review folders. The owner accepted the known historical exposure documented in the changelog. Keep those historical files out of the current tree.
