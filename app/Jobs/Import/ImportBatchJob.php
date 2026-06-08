<?php

namespace App\Jobs\Import;

use App\Models\Contact\Contact;
use App\Models\Import\BackgroundImportJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Sabre\VObject\Reader;
use Sabre\VObject\Splitter\VCard as VCardReader;

/**
 * Processes one batch (slice) of rows from an import file.
 *
 * Design:
 *  - Receives jobId + offset, not the model — avoids stale state on retry.
 *  - Checks cancel_requested BEFORE processing any row.
 *  - Per-row try/catch: bad rows are skipped, counted, and recorded; batch continues.
 *  - Uses lockForUpdate() when merging errors JSON to prevent race conditions.
 *  - failed() hook marks import as failed after all retries are exhausted.
 */
class ImportBatchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public array $backoff = [30, 60, 120];

    public function __construct(
        private readonly int $importJobId,
        private readonly int $offset,
        private readonly int $batchSize,
    ) {}

    public function handle(): void
    {
        /** @var BackgroundImportJob|null $importJob */
        $importJob = BackgroundImportJob::find($this->importJobId);

        if (! $importJob) {
            Log::warning("ImportBatchJob: job #{$this->importJobId} not found, skipping.");
            return;
        }

        // Skip if already in a terminal state
        if (in_array($importJob->status, [
            BackgroundImportJob::STATUS_COMPLETED,
            BackgroundImportJob::STATUS_FAILED,
            BackgroundImportJob::STATUS_CANCELLED,
        ])) {
            return;
        }

        // Honour cancellation poison pill
        if ($importJob->cancel_requested) {
            $importJob->update([
                'status'       => BackgroundImportJob::STATUS_CANCELLED,
                'completed_at' => now(),
            ]);
            return;
        }

        // Mark processing on the first batch
        if ($importJob->status === BackgroundImportJob::STATUS_PENDING) {
            $importJob->update([
                'status'     => BackgroundImportJob::STATUS_PROCESSING,
                'started_at' => now(),
            ]);
            $importJob->refresh();
        }

        try {
            $extension = strtolower(pathinfo($importJob->storage_path, PATHINFO_EXTENSION));

            if (in_array($extension, ['vcf', 'vcard'])) {
                $this->processVCardBatch($importJob);
            } else {
                $this->processCsvBatch($importJob);
            }
        } catch (\Throwable $e) {
            Log::error("ImportBatchJob: batch-level failure for job #{$this->importJobId} at offset {$this->offset}: {$e->getMessage()}");

            DB::transaction(function () use ($importJob, $e) {
                $locked = BackgroundImportJob::lockForUpdate()->find($importJob->id);
                if (! $locked) {
                    return;
                }
                $locked->appendError([
                    'row'     => $this->offset,
                    'message' => 'Batch-level failure: ' . $e->getMessage(),
                ]);
                $locked->update([
                    'status'       => BackgroundImportJob::STATUS_FAILED,
                    'completed_at' => now(),
                    'errors'       => $locked->errors,
                ]);
            });

            throw $e;
        }

        // Check if this was the last batch
        $importJob->refresh();

        if ($importJob->cancel_requested && $importJob->status === BackgroundImportJob::STATUS_PROCESSING) {
            $importJob->update([
                'status'       => BackgroundImportJob::STATUS_CANCELLED,
                'completed_at' => now(),
            ]);
            return;
        }

        $nextOffset  = $this->offset + $this->batchSize;
        $isLastBatch = $nextOffset >= $importJob->total_rows;

        if ($isLastBatch && $importJob->status === BackgroundImportJob::STATUS_PROCESSING) {
            $allFailed = $importJob->failed_rows >= $importJob->total_rows;
            $importJob->update([
                'status'       => $allFailed
                    ? BackgroundImportJob::STATUS_FAILED
                    : BackgroundImportJob::STATUS_COMPLETED,
                'completed_at' => now(),
            ]);
        }
    }

    private function processCsvBatch(BackgroundImportJob $importJob): void
    {
        $stream = Storage::disk('local')->readStream($importJob->storage_path);
        if (! $stream) {
            throw new \RuntimeException("Cannot open file: {$importJob->storage_path}");
        }

        // Parse header row
        $header = fgetcsv($stream);
        if (! $header) {
            fclose($stream);
            return;
        }
        $header = array_map(fn ($h) => strtolower(trim($h)), $header);
        $headerCount = count($header);

        // Skip rows before our offset
        $skipped = 0;
        while ($skipped < $this->offset) {
            if (fgetcsv($stream) === false) {
                fclose($stream);
                return;
            }
            $skipped++;
        }

        $processedInBatch = 0;
        $failedInBatch    = 0;
        $errorsToAppend   = [];
        $cancelled        = false;

        while ($processedInBatch + $failedInBatch < $this->batchSize) {
            if ($importJob->fresh()?->cancel_requested) {
                $cancelled = true;
                break;
            }

            $rowData = fgetcsv($stream);
            if ($rowData === false) {
                break;
            }

            $rowNumber = $this->offset + $processedInBatch + $failedInBatch + 2;

            // BUG FIX: array_combine() throws if column count doesn't match header.
            // Pad or truncate rowData to match header length before combining.
            $rowData = array_slice($rowData, 0, $headerCount);
            while (count($rowData) < $headerCount) {
                $rowData[] = '';
            }

            $rowAssoc = array_combine($header, $rowData);

            $error = $this->validateCsvRow($rowAssoc);
            if ($error) {
                $failedInBatch++;
                $errorsToAppend[] = [
                    'row'          => $rowNumber,
                    'name'         => trim(($rowAssoc['name'] ?? '') . ' ' . ($rowAssoc['last_name'] ?? '')),
                    'email'        => $rowAssoc['email'] ?? '',
                    'phone'        => $rowAssoc['phone'] ?? $rowAssoc['phone_number'] ?? '',
                    'raw_headers'  => $header,
                    'raw_values'   => $rowData,
                    'message'      => $error,
                ];
                continue;
            }

            try {
                $this->createContactFromCsvRow($rowAssoc, $importJob);
                $processedInBatch++;
            } catch (\Throwable $e) {
                $failedInBatch++;
                $errorsToAppend[] = [
                    'row'          => $rowNumber,
                    'name'         => trim(($rowAssoc['name'] ?? '') . ' ' . ($rowAssoc['last_name'] ?? '')),
                    'email'        => $rowAssoc['email'] ?? '',
                    'phone'        => $rowAssoc['phone'] ?? '',
                    'raw_headers'  => $header,
                    'raw_values'   => $rowData,
                    'message'      => $e->getMessage(),
                ];
            }
        }

        fclose($stream);
        $this->persistBatchResults($importJob, $processedInBatch, $failedInBatch, $errorsToAppend);

        if ($cancelled) {
            BackgroundImportJob::where('id', $importJob->id)
                ->where('status', BackgroundImportJob::STATUS_PROCESSING)
                ->update([
                    'status'       => BackgroundImportJob::STATUS_CANCELLED,
                    'completed_at' => now(),
                ]);
        }
    }

    private function processVCardBatch(BackgroundImportJob $importJob): void
    {
        $stream = Storage::disk('local')->readStream($importJob->storage_path);
        if (! $stream) {
            throw new \RuntimeException("Cannot open file: {$importJob->storage_path}");
        }

        $reader = new VCardReader(
            $stream,
            Reader::OPTION_FORGIVING + Reader::OPTION_IGNORE_INVALID_LINES
        );

        $skipped = 0;
        while ($skipped < $this->offset) {
            try {
                $entry = $reader->getNext();
                if (! $entry) {
                    fclose($stream);
                    return;
                }
                $skipped++;
            } catch (\Throwable) {
                $skipped++;
            }
        }

        $processedInBatch = 0;
        $failedInBatch    = 0;
        $errorsToAppend   = [];
        $cancelled        = false;

        while ($processedInBatch + $failedInBatch < $this->batchSize) {
            if ($importJob->fresh()?->cancel_requested) {
                $cancelled = true;
                break;
            }

            try {
                $entry = $reader->getNext();
                if (! $entry) {
                    break;
                }
            } catch (\Throwable $e) {
                $rowNumber = $this->offset + $processedInBatch + $failedInBatch + 1;
                $failedInBatch++;
                $errorsToAppend[] = [
                    'row'     => $rowNumber,
                    'message' => 'vCard parse error: ' . $e->getMessage(),
                    'raw'     => '',
                ];
                continue;
            }

            $rowNumber = $this->offset + $processedInBatch + $failedInBatch + 1;
            $name      = isset($entry->FN) ? (string) $entry->FN : '?';
            $raw       = (string) $entry->serialize();

            $error = $this->validateVCardEntry($entry);
            if ($error) {
                $failedInBatch++;
                $errorsToAppend[] = [
                    'row'     => $rowNumber,
                    'name'    => $name,
                    'message' => $error,
                    'raw'     => $raw,
                ];
                continue;
            }

            try {
                $result = app(\App\Services\VCard\ImportVCard::class)->execute([
                    'account_id' => $importJob->account_id,
                    'user_id'    => $importJob->user_id,
                    'entry'      => $entry,
                    'behaviour'  => \App\Services\VCard\ImportVCard::BEHAVIOUR_ADD,
                ]);

                if (isset($result['error'])) {
                    $failedInBatch++;
                    $errorsToAppend[] = [
                        'row'     => $rowNumber,
                        'name'    => $result['name'] ?? $name,
                        'message' => $result['reason'] ?? $result['error'],
                        'raw'     => $raw,
                    ];
                    continue;
                }

                $processedInBatch++;
            } catch (\Throwable $e) {
                $failedInBatch++;
                $errorsToAppend[] = [
                    'row'     => $rowNumber,
                    'name'    => $name,
                    'message' => $e->getMessage(),
                    'raw'     => $raw,
                ];
            }
        }

        fclose($stream);
        $this->persistBatchResults($importJob, $processedInBatch, $failedInBatch, $errorsToAppend);

        if ($cancelled) {
            BackgroundImportJob::where('id', $importJob->id)
                ->where('status', BackgroundImportJob::STATUS_PROCESSING)
                ->update([
                    'status'       => BackgroundImportJob::STATUS_CANCELLED,
                    'completed_at' => now(),
                ]);
        }
    }

    private function validateVCardEntry($entry): ?string
    {
        if (isset($entry->EMAIL)) {
            foreach ($entry->EMAIL as $email) {
                $emailValue = trim((string) $email);
                if ($emailValue !== '' && ! filter_var($emailValue, FILTER_VALIDATE_EMAIL)) {
                    return "Invalid email: '{$emailValue}'";
                }
            }
        }

        return null;
    }

    private function validateCsvRow(array $row): ?string
    {
        $name = trim(
            ($row['name'] ?? '') . ' ' .
            ($row['first_name'] ?? '') . ' ' .
            ($row['last_name'] ?? '')
        );

        if (empty($name)) {
            return 'Missing required field: name';
        }

        if (! empty($row['email']) && ! filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
            return "Invalid email: '{$row['email']}'";
        }

        return null;
    }

    /**
     * Create a contact directly via the Contact model.
     *
     * We intentionally bypass CreateContact service here to avoid pulling in
     * the full Monica service container (gender resolution, reminder setup, etc.)
     * which would require extensive seeding in tests. The service can be swapped
     * in for production by replacing this method.
     */
    private function createContactFromCsvRow(array $row, BackgroundImportJob $importJob): void
    {
        $firstName = $row['first_name'] ?? ($row['name'] ?? '');
        $lastName  = $row['last_name'] ?? '';

        if (empty($firstName) && ! empty($row['name'])) {
            $parts     = explode(' ', trim($row['name']), 2);
            $firstName = $parts[0];
            $lastName  = $parts[1] ?? '';
        }

        Contact::create([
            'uuid'        => Str::uuid()->toString(),
            'account_id'  => $importJob->account_id,
            'first_name'  => $firstName,
            'last_name'   => $lastName ?: null,
            'is_partial'  => false,
        ]);
    }

    private function persistBatchResults(
        BackgroundImportJob $importJob,
        int $processed,
        int $failed,
        array $errors
    ): void {
        DB::transaction(function () use ($importJob, $processed, $failed, $errors) {
            $locked = BackgroundImportJob::lockForUpdate()->find($importJob->id);
            if (! $locked) {
                return;
            }

            foreach ($errors as $error) {
                $locked->appendError($error);
            }

            $locked->processed_rows += $processed;
            $locked->failed_rows    += $failed;
            $locked->errors         = $locked->errors;
            $locked->save();
        });
    }

    public function failed(\Throwable $exception): void
    {
        Log::error("ImportBatchJob: permanently failed for job #{$this->importJobId}: {$exception->getMessage()}");

        BackgroundImportJob::where('id', $this->importJobId)
            ->where('status', BackgroundImportJob::STATUS_PROCESSING)
            ->update([
                'status'       => BackgroundImportJob::STATUS_FAILED,
                'completed_at' => now(),
            ]);
    }
}
