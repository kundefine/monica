## Assignment Notes

This repository now includes a background import flow for CSV and vCard uploads.

Approach:

- Upload requests only validate, store the file, create a `background_import_jobs` row, and dispatch batch jobs.
- Batch workers process rows in chunks of 50 to keep memory bounded.
- Progress is read from the import job record only, so the status endpoint stays fast.
- Per-row validation failures are recorded and skipped; a single bad row does not abort the whole import.
- A recovery command exists for stuck jobs and is scheduled in the console kernel.

Assumptions:

- Duplicate detection is based on SHA-256 file content within a short time window.
- Error CSV export reconstructs the original row data from the stored row snapshot.
- Database-backed progress tracking is preferred over Redis because the progress API must remain queryable after worker restarts.

Trade-offs:

- Batch jobs are simpler to retry and observe than streaming a single long-lived import.
- Storing inline errors keeps the common case fast, but it caps the number of retained errors to avoid unbounded JSON growth.
- Row counting at upload time is still done synchronously for now, which is the main remaining cost on very large files.

Monitoring:

- Imports started, completed, failed, cancelled.
- Average processing time per row.
- Batch failure rate.
- Rows processed per minute.

Stuck-import query:

```sql
SELECT id, account_id, user_id, filename, status, started_at, updated_at
FROM background_import_jobs
WHERE status = 'processing'
  AND started_at < NOW() - INTERVAL 30 MINUTE;
```

Alert rule:

- Notify the team when `SUM(failed_rows) / NULLIF(SUM(total_rows), 0) > 0.20` across imports created in the last hour.

Testing:

Run the full suite with:

```bash
php artisan test
```

## Status Summary

Done:

- Background import jobs for CSV and vCard files.
- Batch-based processing with per-row validation and error capture.
- Import progress tracking from the `background_import_jobs` table.
- Import cancellation support.
- Error list and error CSV endpoints.
- Recovery command for stuck imports.
- Settings UI for the new import flow at `/settings/new_import`.
- New sidebar entry for "New Import" in the settings navigation.
- Upload form that accepts CSV and vCard files from the UI.
- Dedicated progress page that polls the status API every 2 seconds and updates the progress bar until completion.
- Automated tests for the import flow and the new settings page.
- README notes for approach, assumptions, trade-offs, monitoring, and ADRs.

Not done yet:

- The public `/api/import` upload path is still not fully optimized to guarantee the `<500ms` target for large files.
- The original Monica import screen still exists alongside the new settings import screen.
- vCard error CSV reconstruction is more limited than the CSV path because vCard rows are not naturally tabular.

## Implemented UI Flow

- The settings sidebar now includes a `New Import` link.
- `/settings/new_import` is the upload entry point for the new background import flow.
- The form accepts CSV and vCard files and starts the background import process.
- `/settings/new_import/{id}` shows a live progress panel for the selected import job.
- The progress UI polls the status endpoint every 2 seconds.
- The progress bar, counters, badge, and message update from the `background_import_jobs` record.
- When the job reaches `completed`, the UI forces the progress bar to `100%` and stops polling.

## Basic Run Guide

### Requirements

- PHP 8.x
- Composer
- Node.js 20.x
- Yarn 1.22.x
- MySQL 8+
- Redis if you want to run queue workers against a Redis backend

### Install

```bash
composer install
yarn install
```

### Configure

Copy `.env.example` to `.env`, then set the database, queue, cache, and mail values for your machine.

```bash
php artisan key:generate
php artisan optimize:clear
```

### Database

```bash
php artisan migrate
php artisan db:seed
```

### Assets

```bash
yarn development
```

### Queue worker

Start a worker for the import queue:

```bash
php artisan queue:work --queue=imports,default
```

### Run the app

```bash
php artisan serve
```

### Tests

Run all tests:

```bash
php artisan test
```

Run the import-focused slice:

```bash
vendor/bin/phpunit tests/Feature/Settings/NewImportTest.php tests/Feature/Import/ImportApiTest.php tests/Feature/Import/ImportBatchJobTest.php tests/Unit/Import/BackgroundImportJobTest.php
```

## Architecture Decisions

ADR 1: Use the database for import progress tracking instead of Redis.

Reason: the progress API needs durable state, low operational overhead, and visibility across worker restarts.

ADR 2: Use 50-row batches for import processing.

Reason: 50 keeps each job small enough to avoid memory spikes while still reducing queue overhead and update chatter.
