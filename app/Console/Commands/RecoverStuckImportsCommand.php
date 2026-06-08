<?php

namespace App\Console\Commands;

use App\Jobs\Import\ImportBatchJob;
use App\Models\Import\BackgroundImportJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;

/**
 * Detects import jobs stuck in "processing" status and re-dispatches their
 * remaining batches.
 *
 * A job is considered "stuck" if:
 *   - status = processing
 *   - started_at is more than N minutes ago (default 30)
 *   - no batch has run recently (we infer this from updated_at being stale)
 *
 * Scheduled to run every 5 minutes via app/Console/Kernel.php:
 *   $schedule->command('import:recover-stuck --threshold=30')->everyFiveMinutes();
 *
 * Recovery strategy:
 *   Re-dispatch batches for rows not yet processed. Because ImportBatchJob
 *   checks cancel_requested and current status atomically, re-dispatching
 *   is idempotent: if the original batch is somehow still running, the
 *   duplicate batch will skip rows already processed (via offset comparison
 *   against processed_rows).
 *
 *   KNOWN LIMITATION: this can cause a row to be processed twice if the
 *   original batch was mid-way. Acceptable for a CRM import (duplicate
 *   contacts are a lower risk than losing data). A more robust solution
 *   would use batch-level idempotency keys — left as a future improvement.
 */
class RecoverStuckImportsCommand extends Command
{
    protected $signature = 'import:recover-stuck
                            {--threshold=30 : Minutes before a processing job is considered stuck}
                            {--dry-run      : Print stuck jobs without recovering them}';

    protected $description = 'Detect and recover background import jobs stuck in processing status';

    public function handle(): int
    {
        $thresholdMinutes = (int) $this->option('threshold');
        $dryRun           = (bool) $this->option('dry-run');

        // ── Query: stuck imports ──────────────────────────────────────────────
        // A job is stuck if it's been processing for > threshold minutes
        // AND hasn't been updated in the last 5 minutes (to avoid touching
        // jobs that are actively being processed right now).
        $stuckJobs = BackgroundImportJob::where('status', BackgroundImportJob::STATUS_PROCESSING)
            ->where('started_at', '<', now()->subMinutes($thresholdMinutes))
            ->where('updated_at', '<', now()->subMinutes(5))
            ->get();

        if ($stuckJobs->isEmpty()) {
            $this->info('No stuck import jobs found.');
            return self::SUCCESS;
        }

        $this->warn("Found {$stuckJobs->count()} stuck import job(s).");

        foreach ($stuckJobs as $job) {
            $this->line("  Job #{$job->id}: {$job->filename} | processed={$job->processed_rows}/{$job->total_rows} | stuck since {$job->started_at}");

            if ($dryRun) {
                continue;
            }

            $this->recover($job);
        }

        return self::SUCCESS;
    }

    private function recover(BackgroundImportJob $importJob): void
    {
        Log::warning("RecoverStuckImports: recovering job #{$importJob->id}");

        // Re-dispatch batches starting from where processing stalled.
        // We use processed_rows as the safe resume point.
        $resumeOffset = $importJob->processed_rows;
        $batchSize    = $importJob->batch_size;
        $totalRows    = $importJob->total_rows;

        if ($resumeOffset >= $totalRows) {
            // All rows already processed — just mark it complete.
            $allFailed = $importJob->failed_rows >= $totalRows;
            $importJob->update([
                'status'       => $allFailed
                    ? BackgroundImportJob::STATUS_FAILED
                    : BackgroundImportJob::STATUS_COMPLETED,
                'completed_at' => now(),
            ]);
            $this->info("  → Marked job #{$importJob->id} as completed (all rows already processed).");
            return;
        }

        $offsets = range($resumeOffset, $totalRows - 1, $batchSize);
        $jobs = array_map(
            fn (int $offset) => (new ImportBatchJob($importJob->id, $offset, $batchSize))->onQueue('imports'),
            $offsets
        );

        Bus::chain($jobs)->dispatch();

        $this->info("  → Re-dispatched " . count($jobs) . " batch(es) for job #{$importJob->id} starting at offset {$resumeOffset}.");
        Log::info("RecoverStuckImports: re-dispatched " . count($jobs) . " batches for job #{$importJob->id}");
    }
}
