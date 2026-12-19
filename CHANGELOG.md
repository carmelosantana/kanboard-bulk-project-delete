# Changelog

All notable changes to BulkProjectDelete are documented here.
This project follows [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).

---

## 1.3.0 — 2026-12-19

### Added

- An MCP tool for agents, with McpServer 0.7.0 or later: `bulkdelete_preview` counts what deleting up to 50 projects would destroy and returns a link. Deletion stays in the browser, behind the typed word.
- The confirmation opens as a page of its own, so that link works. It deletes nothing until an administrator types `DELETE`.

### Changed

- The counts use grouped queries. A project with a very large number of tasks no longer sends every task id to the database.

## 1.2.1 — 2026-12-11

- The confirmation label stays on one line and the count reads "1 project".
- Buttons, the checkbox column and the impact table fit Harbor's sizes; the table scrolls when it is wide.

## 1.2.0 — 2026-11-30

### Changed

- Use Harbor 2.3.0 theme tokens and typed confirmation styles for bulk project deletion, with standalone CSS fallbacks.
- Load the bulk delete stylesheet and script only on the project list and confirmation routes.
## 1.1.0 — 2026-11-25
### Security

- **Server-side delete confirmation** — the bulk delete endpoint now requires the
  typed `DELETE` confirmation and a matching project count; before, only the
  browser enforced it.
- **Audit log** — each deleted project is logged with the acting user id and
  username, the project id and name.
- **Audit-first deletion** — the audit line is written before anything is
  deleted, phrased as the deletion being attempted; if logging fails, nothing is
  deleted for that project and it is reported as not deleted. Nothing fallible
  runs after core removes the project's files, so a logging failure can no
  longer roll back a project whose attachments are already gone from disk.
- **Unambiguous audit fields** — the username in the audit line is now a
  JSON-encoded string like the project name, so a username containing spaces or
  text such as `user_id=999` cannot forge extra fields.
- **Required project count** — a delete request without a numeric
  `project_count` now deletes nothing; before, leaving it out skipped the count
  check.

## [1.0.1] — 2026-07-03

### Fixed

- **Dark-theme surfaces** — the confirm modal (and toolbar chrome) rendered on a
  hard-coded white background, jarringly light on ShadcnTheme's dark UI. All
  surface/text/border/danger colours now use ShadcnTheme design tokens
  (`--card`, `--card-foreground`, `--border`, `--destructive`,
  `--alert-*-error`, …) with the original light values kept as fallbacks, so the
  plugin themes correctly under ShadcnTheme **and** still looks right stand-alone.

---

## [1.0.0] — 2026-07-02

### Added

- **Bulk-delete UI** — selection toolbar injected into the admin Projects list
  via `template:project-list:menu:after` hook. Adds per-row checkboxes,
  a Select-all toggle, and a live selected-count badge. Toolbar is
  admin-only and list-page-only; does not override core templates so it
  coexists with theme plugins.
- **Impact pre-flight** (`GET /bulk-project-delete/confirm`) — read-only
  confirmation page showing per-project counts of tasks, subtasks, comments,
  and files (with total bytes) before any data is touched.
- **Typed-DELETE confirmation modal** — the confirmation page requires the
  admin to type `DELETE` before the destructive form can be submitted.
  CSRF-protected via Kanboard's standard form token.
- **Bulk-delete endpoint** (`POST /bulk-project-delete/remove`) — loops
  `ProjectModel::remove()` per project inside a per-project transaction.
  Explicitly deletes `custom_filters` and `invites` rows (the two tables
  Kanboard core's FK cascade omits) before calling the core remove. One
  project failure never aborts the rest; a partial-success flash report is
  shown after completion.
- **Zero-orphan guarantee** — all child rows removed via FK cascade
  (columns, swimlanes, categories, tasks and everything under tasks —
  subtasks → subtask\_time\_tracking, comments, files, metadata, tags, links,
  external links, transitions, activities, stats, actions + action\_has\_params,
  roles, restrictions, notifications); physical files removed from disk
  (dedup-aware); `custom_filters` + `invites` cleaned explicitly.
- **Admin-only gate** — `isAdmin()` checked in every controller action;
  `AccessForbiddenException` thrown for non-admins.
- **PHPUnit test suite** — `PluginTest`, `ConfirmImpactTest`,
  `RemoveEndpointTest` (exhaustive table coverage, on-disk file removal,
  dedup semantics, admin gate, CSRF enforcement, partial-failure, messy-id
  list, empty-list safety).
- **`plugin.json`** metadata (`name`, `version`, `description`, `author`,
  `homepage`, `kanboard_version >=1.2.47`, `php_version >=8.4`).
