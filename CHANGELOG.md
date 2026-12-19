# Changelog

## 1.2.0 — 2026-12-19

### Added

- Two MCP tools for agents, with McpServer 0.7.0 or later: `featuresync_preview` compares projects and `featuresync_copy` adds what is missing. Replace stays on the settings page.
- The report says how many automatic actions were skipped because the target lacks something they need.

### Fixed

- Replace no longer deletes closed tasks. A column that holds only closed tasks was treated as empty and removed together with its tasks.
- The replace preview lists the columns it keeps because they hold tasks. The warning never appeared before.
- Automatic actions are copied last, so an action that uses a column, category or swimlane copied in the same run is no longer skipped.
- A project that does not exist is refused before anything is written.
- A failed feature shows "could not copy" in the report. It used to show 0. The database error goes to the log.
- The number of added items no longer counts items the database refused.

## 1.1.1 — 2026-12-11

- The source project can no longer be ticked as a target.
- The settings sidebar marks Feature Sync as the current page.
- Sentence-case labels, neutral fills and lighter dividers.

## 1.1.0 — 2026-11-30

### Changed

- Use Harbor 2.3.0 theme tokens with standalone fallbacks and load wizard assets only on Feature Sync routes.

### Fixed

- Require typing `replace` on the preview page before replacing target project features.
- Replace the leftover Step 5 placeholder with directions to apply from the preview page (Kanboard #7649).

## 1.0.1 — 2026-07-03

### Fixed

- **Dark-theme cleanup.** The stylesheet used hard-coded light colours
  (`#ddd`, `#f9f9f9`, the heavy green/red mode boxes), so the page looked out of
  place on ShadcnTheme's dark UI. All surfaces now use ShadcnTheme design tokens
  (`--border`, `--muted`, `--destructive`, `--primary`, `--alert-*-error`, …) with
  the original light values as fallbacks, so it themes dark AND still reads well
  stand-alone.
- **List bullets removed** from the "Choose Features to Copy" list (`ul.listing`).

## 1.0.0 — 2026-07-02

First stable release. Complete end-to-end workflow for syncing project features across Kanboard projects.

### Features

- **Admin page** (Settings → Feature Sync): single-page workflow guarded by admin-only + CSRF protection.
- **Source & feature selection**: pick a source project; choose any combination of automated actions, tags, board columns, categories, and swimlanes.
- **Multi-target selection**: select one or more destination projects; the source project is excluded from the list.
- **Sync modes**:
  - *Add missing* — copies source items absent from the target; idempotent (safe to re-run).
  - *Replace* — removes all existing target items then copies the full source set; task-holding columns/swimlanes are left in place (safe fallback).
- **Read-only preview (diff)**: shows exactly what would be added, skipped, or replaced per target before any writes occur; highlights columns/swimlanes that hold tasks.
- **Apply + per-target report**: writes changes to each target independently; reports per-feature counts and any errors per target; a failed feature on one target does not abort other targets.
- **Action param re-mapping**: column-id parameters in copied actions are resolved to the target project's corresponding column (by title), not the source column id.
- **74 unit tests / 411 assertions** covering add, replace, idempotency, task-holding item safety, diff/apply count consistency, partial-failure isolation, and the feature-key whitelist.

## 0.1.0 — 2026-07-02

- Initial skeleton: plugin loads, admin-only Feature Sync page reachable from Settings sidebar.
- Controller `FeatureSyncController::index()` guards admin access; renders 5-step workflow shell.
- Step wiring (source → features → targets → preview → apply) to follow in tasks 02–06.
