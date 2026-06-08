# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Commands

```bash
# Start the app (re-seeds DB from scratch each run)
docker compose up

# Run tests
docker compose exec app php tests/test.php

# Run a single named test (tests are just closures — add/run the file directly)
docker compose exec app php tests/test.php
```

The app runs on http://localhost:8000. File changes on the host are reflected immediately (volume mount, no rebuild needed).

## Architecture

This is a plain PHP + SQLite app with no framework, no autoloader, and no package manager.

**Request flow:** Every page in `public/` includes `lib/bootstrap.php` (DB connection, `audit_log()`, helpers) and `lib/layout.php` (HTML shell via `render_header()` / `render_footer()`). There is no router — PHP's built-in server maps URLs directly to files.

**Database:** SQLite at `db.sqlite`. `seed.php` drops and recreates it from `schema.sql` on every `docker compose up`. The active schema is `schema.sql` plus any migration files you add.

**Auth:** There is no real auth. `current_staff()` always returns `staff.id = 1` (Freddy Folio). All staff actions are attributed to this user.

**Timezone:** `lib/bootstrap.php` sets `America/Chicago` as the PHP default. SQLite's `datetime('now')` is UTC. `publish_at` is also stored as UTC (via `gmdate`). Both are displayed in the browser's local timezone via `<time datetime="...">` elements reformatted by JS.

## Features to build

Three customer-requested features from the README:

1. **Scheduled publishing** — ✅ Done. `publish_at` (UTC) on `documents` via migration. Admin form has a datetime-local picker with local→UTC JS conversion. `view.php` gates access on both `?token=` and `?slug=` paths and shows "not yet available" with local-timezone display. Audit-logged on create and update (with `publish_at` and `slug` in details). Edit UI reuses the New Document form (`?doc=ID`).

2. **Human-readable document IDs** — ✅ Done. Optional `slug` field on `documents` via migration. Admin form has a slug input with live character validation (strips invalid chars, max 30). `view.php` accepts `?slug=` in addition to `?token=`. Collision handling via `unique_slug()` in `bootstrap.php` (appends random 4-char hex suffix). Audit-logged on create and edit. Public-link sharing logs type `slug` to audit_log; private token sharing logs type `token`.

3. **Share by name** — ✅ Done. Search form in the Documents section filters by title or slug using a parameterized SQLite `LIKE` (`%query%`). GET-based (`?q=`), server-side, no JS required. Case-insensitive for ASCII (SQLite default). "Clear" link shown when a filter is active. Distinct empty-state messages for no-match vs no-documents. Edit link preserves `?q=` so the filtered list stays visible while editing; redirect after save also carries `q` back.

## Requirements

- **Schema changes go in new migration files** (e.g. `migrations/001_add_publish_at.sql`), not by editing `schema.sql`. Update `seed.php` to apply them after the base schema, so `docker compose up` still works end-to-end from a fresh clone.
- At least one test per feature in `tests/test.php` following the existing `test()` / `assert_true()` pattern. The test file re-seeds before running.
- All document create, schedule, and share actions must call `audit_log($action, $entity_type, $entity_id, $details)`.
- Use `h()` for all HTML output and parameterized PDO statements for all queries.
