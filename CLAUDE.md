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

**Timezone:** Set to `America/Chicago` in `lib/bootstrap.php`. All `datetime('now')` SQLite values are UTC; display conversion is not currently handled.

## Features to build

Three customer-requested features from the README:

1. **Scheduled publishing** — `publish_at` column on `documents`; `view.php` should gate on it and show a "not yet available" message. Admin UI needs a datetime picker on create. Log scheduling changes to `audit_log`.

2. **Human-readable document IDs** — a short, readable slug on each document. Consider collision handling, guessability vs. privacy, and how it interacts with the existing opaque share token on `shares.token`.

3. **Share by name** — search/filter on the admin documents list by title. SQLite `LIKE` or FTS5 are available options.

## Requirements

- **Schema changes go in new migration files** (e.g. `migrations/001_add_publish_at.sql`), not by editing `schema.sql`. Update `seed.php` to apply them after the base schema, so `docker compose up` still works end-to-end from a fresh clone.
- At least one test per feature in `tests/test.php` following the existing `test()` / `assert_true()` pattern. The test file re-seeds before running.
- All document create, schedule, and share actions must call `audit_log($action, $entity_type, $entity_id, $details)`.
- Use `h()` for all HTML output and parameterized PDO statements for all queries.
