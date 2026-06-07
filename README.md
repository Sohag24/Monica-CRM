<p align="center">

![Monica’s Logo](https://user-images.githubusercontent.com/61099/242266547-63d98bd9-35f3-4dfe-92f4-a4a8dd75aa5c.png)

</p>
<h1 align="center">Document your life</h1>

---

# Envobyte Assignment — Reliable Background Import System

> Branch: `envobyte-assignment`. This section documents the feature added on top of
> Monica: a reliable, observable, background contact-import pipeline that replaces
> the old synchronous CSV/vCard import. Everything below this masthead is the
> assignment deliverable; the original Monica README continues underneath.

## 1. TL;DR

Importing contacts used to run **synchronously inside the HTTP request** (Monica's
`ImportVCard` service, invoked from the settings UI). Large files time out, blow
memory, and the user gets a spinner with zero progress feedback.

This change moves the work to a **Laravel queue with Bus batching**, adds an
`import_jobs` table for progress tracking, a fast JSON progress API, per-row error
isolation with a downloadable error CSV, cancellation, duplicate detection, and a
stuck-import recovery command. The whole feature is behind a feature flag
(`config/import.php` → `IMPORT_BACKGROUND_ENABLED`) so it can be rolled back cleanly.

## 2. How to run

This was developed and verified on **PHP 8.3 + SQLite** (queue driver `database`).
MySQL 8 / Redis work too — only env values change.

```bash
composer install
cp .env.example .env
php artisan key:generate

# SQLite (simplest). For MySQL set DB_CONNECTION=mysql + DB_* values instead.
#   DB_CONNECTION=sqlite      (file: database/database.sqlite — `touch` it)
#   QUEUE_CONNECTION=database (so imports run in the background)
#   FULL_TEXT_INDEX=false     (required on SQLite)
php artisan migrate

# Web server (either works):
php artisan serve
#   or, if `artisan serve` can't bind on your box:
php -S 127.0.0.1:8000 -t public public/index.php

# Run a queue worker to process imports (only needed when QUEUE_CONNECTION != sync):
php artisan queue:work --queue=imports,default

# Recover imports stuck in `processing` (scheduled every 5 min; can run manually):
php artisan import:recover-stuck
```

## 3. How to run the tests

```bash
php artisan test --filter=ImportContacts
# or the whole suite:
php artisan test
```

Tests run on an in-memory SQLite DB (configured in `phpunit.xml`), so no external
services are required. Coverage:

| Area (assignment) | Test |
| --- | --- |
| Import initiation & status tracking | `test_upload_creates_pending_import_and_dispatches_job`, `test_show_returns_progress`, `test_index_lists_user_imports_paginated` |
| Batch processing w/ per-row errors | `test_full_pipeline_creates_contacts_and_completes`, `test_per_row_errors_are_isolated_and_recorded`, `test_rows_are_processed_across_multiple_batches`, `test_all_rows_failing_marks_import_failed` |
| Import cancellation | `test_cancel_endpoint_marks_import_cancelled`, `test_cancelled_import_is_skipped_by_batch`, `test_cannot_cancel_terminal_import` |
| Error CSV generation | `test_errors_csv_contains_original_rows_plus_error`, `test_errors_endpoint_is_paginated` |
| Cache / invalidation | `test_show_is_cached_and_invalidates_on_update` |
| Recovery / failure | `test_missing_file_marks_import_failed` |
| Idempotency / scoping | `test_duplicate_upload_is_detected`, `test_imports_are_account_scoped` |
| Pure units | `ContactRowMapperTest`, `ContactCsvReaderTest`, `ImportJobProgressTest` |

## 4. Current implementation (problem analysis)

Flow today (vCard/CSV via the settings UI):

1. User uploads a file in the web UI.
2. The request handler reads the **entire file in the request** and loops over
   every card, calling `App\Domains\Contact\Dav\Services\ImportVCard::execute()`
   **once per contact, synchronously**.
3. Each call parses the card, runs importers, and writes the contact — all before
   the HTTP response is returned.

Problems (some beyond what the brief listed):

- **Request-bound work**: >100 contacts → PHP `max_execution_time` / gateway
  timeouts; the whole import is lost on timeout with no partial state.
- **Memory**: the file and parsed objects live in request memory.
- **No progress / no persistence of state**: nothing records how far it got, so a
  failure is invisible and unrecoverable.
- **All-or-nothing error handling**: one bad row can abort the run; the user can't
  see which rows failed or retry just those.
- **No idempotency**: re-submitting re-imports everything.

## 5. New architecture

```
POST /api/import ──► validate + store file + COUNT rows + create import_jobs(pending)
        │                                   └── returns 201 in <500ms
        ▼
   ProcessImport (queued orchestrator)
        │  marks processing, splits file into windows of N rows
        ▼
   Bus::batch([ ProcessImportBatch(offset,limit), ... ])   # N = import.batch_size (50)
        │           │ per row: map+validate → CreateContact ; bad row → record + skip
        │           │ atomic increment of processed_rows / failed_rows
        │  then/catch/finally
        ▼
   finalize: completed (even with some failed rows) | failed (all rows failed / batch threw)
```

Key files:

- `database/migrations/2026_06_05_000001_create_import_jobs_table.php`
- `app/Models/ImportJob.php`, `app/Models/ImportJobError.php`
- `app/Domains/Contact/ImportContacts/Jobs/ProcessImport.php` (orchestrator)
- `app/Domains/Contact/ImportContacts/Jobs/ProcessImportBatch.php` (per-batch worker)
- `app/Domains/Contact/ImportContacts/Support/` — `ContactCsvReader`, `ContactRowMapper`
- `app/Domains/Contact/ImportContacts/Api/Controllers/ImportController.php` (+ Resources/Requests)
- `app/Console/Commands/RecoverStuckImports.php`
- `config/import.php` (feature flag + tunables), `routes/api.php`

## 6. `import_jobs` schema (with justifications)

All required columns are present. Additional columns and why:

| Column | Type | Why |
| --- | --- | --- |
| `id` | bigint PK | Matches the public `"id": 1` sample; rows are account-scoped, never globally addressed, so no UUID needed. |
| `account_id` | uuid | Scoping/sharding; indexed (`account_id, created_at`). |
| `user_id` | uuid | Who started it. |
| **`vault_id`** | uuid | **Added** — Monica contacts always belong to a vault; the batch jobs need the target vault. |
| `filename` | string | Original upload name. |
| **`file_path`** | string | **Added** — where the upload is stored; batch jobs re-read by row offset and the error CSV needs the original rows. |
| **`file_hash`** | char(64) | **Added** — sha256 of content for duplicate detection (idempotency). |
| `total_rows` / `processed_rows` / `failed_rows` | uint | Counters; progress is computed from these only. |
| `status` | string | `pending` / `processing` / `completed` / `failed` / **`cancelled`** (added so a user abort is distinguishable from a failure). |
| `errors` | json | Capped, inline preview of the most recent errors so the progress endpoint never touches the errors table. |
| **`batch_id`** | uuid | **Added** — Laravel Bus batch id; powers cancel + stuck recovery. |
| **`total_batches`** | uint | **Added** — observability/recovery. |
| `started_at` / `completed_at` | timestamp | Timing; `started_at` feeds the ETA. |

A separate **`import_job_errors`** table (`import_job_id`, `row_number`,
`error_message`, `row_data` json) holds the full per-row error list. It exists so
the errors endpoint can paginate and the error CSV can stream without bloating the
`import_jobs` row or slowing the progress endpoint.

## 7. Progress API

| Method | Path | Notes |
| --- | --- | --- |
| `GET` | `/api/import` | Paginated list of the user's imports (status + `progress_pct`). |
| `POST` | `/api/import` | Upload; returns `201` with a `pending` row in <500ms. Duplicate content → `409`. |
| `GET` | `/api/import/{id}` | Detailed progress. **Reads only the `import_jobs` row** (no contact query), cached keyed by `updated_at`, so it stays <50ms. Includes `progress_pct`, `estimated_remaining_sec`, capped inline `errors`. |
| `POST` | `/api/import/{id}/cancel` | Cancels the Bus batch + flips status to `cancelled`. |
| `GET` | `/api/import/{id}/errors` | Paginated per-row errors (`{row, message}`). |
| `GET` | `/api/import/{id}/errors.csv` | Streamed CSV: original columns + an `error` column. |

`estimated_remaining_sec = (rows_remaining) / (rows_done / seconds_elapsed)` — derived
purely from counters + `started_at`.

## 8. Error isolation & the error CSV

- A row that fails validation (`ContactRowMapper` throws `RowValidationException`,
  e.g. `Invalid email: 'not-an-email'`, `Missing required field: name`) is **skipped**,
  `failed_rows` is incremented, and an `import_job_errors` row is written. The rest of
  the batch continues.
- After all batches finish the import is `completed` **even if some rows failed** —
  unless **every** row failed (`processed_rows == 0`), in which case it's `failed`.
- A genuinely unexpected error (file vanished, DB outage) is *not* swallowed: it
  bubbles out of the batch job, the Bus batch is marked failed, remaining batches are
  cancelled, and `catch()` marks the import `failed`.

**Reconstructing original row data for the CSV:** each `import_job_errors` row stores
`row_data` = the original header→value map for that row. The CSV endpoint reads the
**header from the original stored file** (falling back to the keys on the first error
row if the file was cleaned up), then for each error writes the original values in
column order plus the `error` message:

```
name,email,phone,error
"John Doe",not-an-email,,Invalid email: 'not-an-email'
,,555,Missing required field: name
```

This is streamed and chunked (`chunk(500)`) so memory stays flat for large error sets.

## 9. Concurrency, idempotency & recovery

- **Duplicate uploads** — we sha256 the file content and reject (HTTP 409) a second
  upload of identical content by the same account within `duplicate_window_minutes`
  (default 60, `0` disables). Chosen over filename+size+date because content hashing
  catches renamed-but-identical files and avoids false positives on legitimately
  different files that share a name. It's a soft guard (windowed, dismissible), not a
  hard unique constraint, so intentional re-imports remain possible by waiting out the
  window or disabling the flag.
- **Crashed batch mid-way** — the batch was running but never finished. `started_at`
  + `status=processing` past `stuck_after_minutes` (30) is the signal. `import:recover-stuck`
  (scheduled every 5 min) finds these: if the Bus batch still has retryable pending
  jobs it leaves them to the worker (`tries=3` per batch job → automatic retry);
  otherwise it marks the import `failed` so the user isn't stuck on a spinner.
- **Cancel during a running batch** — `cancel` calls `$batch->cancel()` (no new batch
  jobs start) and flips status to `cancelled`. The running `ProcessImportBatch` checks
  `$this->batch()->cancelled()` **before the batch and between every row**, so it stops
  promptly and gracefully without corrupting counters.

## 10. Observability & alerting

**Metrics to track** (emit as counters/gauges, e.g. via StatsD/Prometheus):
`imports.started`, `imports.completed`, `imports.failed`, `imports.cancelled`,
`import.rows.processed`, `import.rows.failed`, `import.batch.failed`, and timings
`import.duration_seconds`, `import.row_seconds` (avg processing time per row), plus a
gauge for current `processing` imports and queue depth on the `imports` queue.

**Stuck-import query** (processing > 30 min):

```sql
SELECT id, account_id, processed_rows, total_rows, started_at
FROM import_jobs
WHERE status = 'processing'
  AND started_at <= (NOW() - INTERVAL 30 MINUTE);
```

**Alert rule** — failure rate > 20% across all imports in the last hour:

```sql
SELECT SUM(failed_rows) AS failed,
       SUM(total_rows)  AS total,
       SUM(failed_rows) / NULLIF(SUM(total_rows), 0) AS failure_rate
FROM import_jobs
WHERE created_at >= (NOW() - INTERVAL 1 HOUR)
HAVING total > 0 AND failure_rate > 0.20;
```

If this returns a row, page the team (e.g. wire it to a scheduled check → Slack/PagerDuty).

## 11. Architecture Decision Records

### ADR-1: Progress tracking in the database, not Redis

**Decision:** store progress (`processed_rows`, `failed_rows`, `status`) in the
`import_jobs` row in the primary DB; counters are bumped with atomic `increment()`.

**Why:** progress must be durable and queryable (list endpoint, recovery query,
audit) and survive a Redis flush/restart — losing import progress is worse than the
small write cost. The progress endpoint reads a single indexed row and is cached by
`updated_at`, so it's already <50ms without Redis. Redis would add an availability
dependency and a consistency problem (two sources of truth) for a workload that is
write-light (one increment per row) and read-light (occasional polling).

**Trade-off / when this flips:** at very high row throughput, per-row `UPDATE` on one
row becomes a hot-row bottleneck. The escape hatch: have batch jobs increment a Redis
counter and flush to the DB once per batch (50 rows → 1 UPDATE), or simply increment
by the batch's processed count once at the end of each batch. The interface
(`ImportJob` counters) doesn't change, so this is a localized optimization.

### ADR-2: Batch size of 50 via Laravel Bus batching

**Decision:** fixed window of 50 rows per `ProcessImportBatch`, dispatched as one
`Bus::batch`. Tunable via `import.batch_size`.

**Why 50:** large enough to amortize job overhead (enqueue/pickup/teardown) and DB
round-trips, small enough to bound memory and to make cancellation/recovery
fine-grained (a crash loses at most ~50 rows of progress, and cancel takes effect
within one short batch). Bus batching gives us, for free: a batch id to cancel,
`then/catch/finally` lifecycle hooks to finalize status, and "stop remaining work on
first failure" semantics (we intentionally do **not** call `allowFailures()`).

**Trade-off:** batching vs streaming a single long job — streaming avoids fan-out
overhead but reverts to one long-running job that's hard to cancel/observe and memory-
heavy. Per-import queue vs one shared queue — a shared `imports` queue is simpler and
scales horizontally by adding workers; one big import can still hog workers, mitigated
by running dedicated workers on the `imports` queue and keeping batches small.

### ADR-3: Store the upload on disk, not in the database

**Decision:** the raw file is stored on the configured filesystem disk; only its path
+ hash live in the DB.

**Why:** keeps the DB small and the `import_jobs` row cheap to read for the fast
progress endpoint; lets batch jobs re-read by offset and the error CSV reconstruct
original rows. In production this disk should be S3 (shared across workers) — the
`import.disk` config is the single switch. **Questioning the brief:** storing the whole
CSV *in* the DB would couple file size to row size and bloat backups; disk/S3 is the
right call.

## 12. Production notes

- **10x scale:** add workers on the `imports` queue; move `import.disk` to S3; if the
  single-row counter UPDATE gets hot, apply ADR-1's batched-increment escape hatch;
  consider partitioning/pruning `import_jobs` + `import_job_errors` by `account_id` /
  age (a `model:prune`-style job).
- **Rollback:** flip `IMPORT_BACKGROUND_ENABLED=false` (endpoints 404, nothing
  dispatched). The migration is additive (two new tables) and reversible via
  `down()`; no existing table is touched.
- **Debugging a stuck import:** `SELECT * FROM import_jobs WHERE id = ?` for state →
  inspect the Bus batch (`job_batches` / `Bus::findBatch`) → `failed_jobs` table for
  the throwing batch → `import_job_errors` for per-row detail → run
  `php artisan import:recover-stuck --dry-run` to see what recovery would do.
- **Easy to remove:** one config flag, one self-contained domain folder
  (`app/Domains/Contact/ImportContacts`), two additive tables, and a handful of route
  lines — no edits to Monica's existing import code.

## 13. Assumptions

- CSV columns are flexible: the mapper accepts `first_name`/`last_name`, a single
  `name` (split into first/last), and optional `email`/`phone` (case-insensitive
  headers). Email/phone are attached only if the account has the matching contact
  information type; otherwise the contact is still created (best-effort, never fails
  the row).
- "Row number" in errors is the 1-based **data** row (header excluded), matching the
  `"row": 42` sample.
- API auth uses Monica's existing `auth:sanctum`; imports are scoped to the
  authenticated user's account (cross-account access → 404).

---

<div align="center">

[![Docker pulls](https://img.shields.io/docker/pulls/library/monica)](https://hub.docker.com/_/monica/)
![Lines of code](https://sloc.xyz/github/monicahq/monica/)
[![Code coverage](https://img.shields.io/sonar/coverage/monica?server=https%3A%2F%2Fsonarcloud.io&style=flat-square&label=Coverage%20Status)](https://sonarcloud.io/project/activity?custom_metrics=coverage&graph=custom&id=monica)
[![License](https://img.shields.io/github/license/monicahq/monica)](https://github.com/monicahq/monica/blob/main/LICENSE.md)

</div>

<p align="center">
  <a href="https://docs.monicahq.com">Docs</a>
  -
  <a href="https://github.com/monicahq/monica/issues/new?assignees=&amp;labels=bug&amp;template=bug_report.md">Bug report</a>
</p>

## Monica is an open source personal relationship management system, that lets you document your life.

> [!WARNING]
> This branch is in development. It’s our beta version.
>
> If you want to browse the stable and current version, see the [4.x branch](https://github.com/monicahq/monica/tree/4.x).

## Table of contents

- [Introduction](#introduction)
  - [Features](#features)
  - [Who is it for?](#who-is-it-for)
  - [What Monica isn’t](#what-monica-isnt)
- [Contribute](#contribute)
  - [Contribute as a community](#contribute-as-a-community)
  - [Contribute as a developer](#contribute-as-a-developer)
- [Principles, vision, goals and strategy](#principles-vision-goals-and-strategy)
  - [Principles](#principles)
  - [Vision](#vision)
  - [Goals](#goals)
  - [Why Open Source?](#why-open-source)
  - [Patreon](#patreon)
- [Contact](#contact)
- [Team](#team)
- [Thank you, open source](#thank-you-open-source)
- [License](#license)

## Introduction

Monica is an open-source web application that enables you to document your life, organize, and log your interactions with your family and friends. We call it a PRM, or Personal Relationship Management. Imagine a CRM—a commonly used tool by sales teams in the corporate world—for your friends and family.

### Features

- Add and manage contacts
- Define relationships between contacts
- Reminders
- Automatic reminders for birthdays
- Ability to add notes to a contact
- Ability to record how you met someone
- Management of activities with a contact
- Management of tasks
- Management of addresses and all the different ways to contact someone
- Management of contact field types
- Management of a contact’s pets
- Top of the art diary to keep track of what’s happening in your life
- Ability to record how your day went
- Upload documents and photos
- Ability to define custom genders
- Ability to define custom activity types
- Ability to favorite contacts
- Multiple vaults and users
- Labels to organize contacts
- Ability to define what section should appear on the contact sheet
- Multiple currencies
- Translated in 27 languages

### Who is it for?

This project is for people who want to document their lives and those who have difficulty remembering details about the lives of people they care about.

We’ve also had a lot of positive reviews from people with Asperger syndrome, Alzheimer’s disease, and introverts who use our app every day.

### What Monica isn’t

- Monica is not a social network and **it never will be**. It’s not meant to be social. It’s designed to be the opposite: it’s for your eyes only.
- Monica is not a smart assistant. It won’t guess what you want to do. It’s actually pretty dumb: it will only send you emails for the things you asked to be reminded of.
- Monica does not have built-in AI with integrations like ChatGPT.
- Monica is not a tool that will scan your data and do nasty things with it. It’s your data, your server, do whatever you want with it. You’re in control of your data.

## Contribute

Do you want to lend a hand? That’s great! We accept contributions from everyone, regardless of form.

Here are some of the things you can do to help.

### Contribute as a community

- Unlike Fight Club, the best way to help is **to actually talk about Monica** as much as you can in blog posts and articles, or on social media.
- You can answer questions in [the issue tracker](https://github.com/monicahq/monica/issues) to help other community members.
- You can financially support Monica’s development [on Patreon](https://www.patreon.com/monicahq) or by subscribing to [a paid account](https://monicahq.com/pricing).

### Contribute as a developer

- Read our [Contribution Guide](https://docs.monicahq.com/developers/contribution-guide).
- Install [the developer version locally](https://docs.monicahq.com/developers/setup-local-development) so you can start contributing.
- Look for [issues labelled ‘Bugs’](https://github.com/monicahq/monica/issues?q=is%3Aopen+is%3Aissue+label%3Abug) if you are looking to have an immediate impact on Monica.
- Look for [issues labelled ‘Help Wanted’](https://github.com/monicahq/monica/issues?q=is%3Aissue+is%3Aopen+label%3A%22help+wanted%22). These are issues that you can solve relatively easily.
- Look for [issues labelled ’Good First Issue’](https://github.com/monicahq/monica/labels/good%20first%20issue). These issues are for people who want to contribute, but try to work on a small feature first.
- If you are an advanced developer, you can try to tackle [issues labelled ‘Feature Requests’](https://github.com/monicahq/monica/issues?q=is%3Aopen+is%3Aissue+label%3A%22feature+request%22). These are harder to do and will require a lot of back-and-forth with the repository administrator to make sure we are going to the right direction with the product.

## Principles, vision, goals and strategy

We want to use technology in a way that does not harm human relationships, unlike big social networks.

### Principles

Monica has a few principles.

- It should help improve relationships.
- It should be simple to use, simple to contribute to, simple to understand, extremely simple to maintain.
- It is not a social network and never will be.
- It is not and never will be ad-supported.
- Users are not and never will be tracked.
- It should be transparent.
- It should be open-source.
- It should do one thing (documenting your life) extremely well, and nothing more.
- It should be well documented.

### Vision

Monica’s vision is to **help people have more meaningful relationships**.

### Goals

We want to provide a platform that is:

- **really easy to use**: we value simplicity over anything else.
- **open-source**: we believe everyone should be able to contribute to this tool, and see for themselves that nothing nasty is done behind the scenes that would go against the best interests of the users. We also want to leverage the community to build attractive features and do things that would not be possible otherwise.
- **easy to contribute to**: we want to keep the codebase as simple as possible. This has two big advantages: anyone can contribute, and it’s easily maintainable on the long run.
- **available everywhere**: Monica should be able to run on any desktop OS or mobile phone easily. This will be made possible by making sure the tool is easily installable by anyone who wants to either contribute or host the platform themselves.

### Why Open Source?

Why is Monica open source? Is it risky? Could someone steal my code and use it to start a for-profit business that could hurt my own? Why reveal our strategy to the world? We’ve already received these kinds of questions in our emails.

The answer is simple: yes, you can fork Monica and create a competing project, make money from it (even if the license is not ideal for that) and we won’t be aware. But that’s okay, we don’t mind.

We wanted to open source Monica for several reasons:

- **We believe that this tool can really change people’s lives.**
  We aim to make money from this project, but also want everyone to benefit. Open sourcing it will help Monica become much bigger than we imagine. We believe the software should follow our vision, but we must be humble enough to recognize that ideas come from everywhere and people may have better ideas than us.
- **You can’t make something great alone.**
  While Monica could become a company and hire a bunch of super smart people to work on it, you can’t beat the manpower of an entire community. Open sourcing the product means bugs will be fixed faster, features will be developed faster, and more importantly, developers will be able to contribute to a tool that positively changes their own lives and the lives of other people.
- **Doing things in a transparent way leads to formidable things.**
  People respect the project more when they can see how it’s being worked on. You can’t hide nasty things in the code. You can’t do things behind the backs of your users. Doing everything in the open is a major driving force that motivates you to keep doing what’s right.
- **Once you’ve created a community of passionate developers around your project, you’ve won.**
  Developers are powerful influencers: they create apps, discuss your product on forums, and share it with their networks. Nurture your relationship with developers – users will follow.

### Patreon

You can support the development of Monica [on Patreon](https://www.patreon.com/monicahq). Thanks for your help.

## Contact

## Team

Our team is made of two core members:

- [Regis (djaiss)](https://github.com/djaiss)
- [Alexis Saettler (asbiin)](https://github.com/asbiin)

We are also fortunate to have an amazing [community of developers](https://github.com/monicahq/monica/graphs/contributors) who help us greatly.

## Thank you, open source

Monica makes use of numerous open-source projects and we are deeply grateful. We hope that by offering Monica as a free, open-source project, we can help others in the same way these programs have helped us.

## License

Copyright © 2016–2023

Licensed under [the AGPL License](/LICENSE.md).
