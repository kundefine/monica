<?php

namespace App\Jobs\Import;

use App\Models\Import\BackgroundImportJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

class UploadImportFileJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        private readonly int $importJobId,
        private readonly string $disk = 'local',
    ) {}

    public function handle(): void
    {
        /** @var BackgroundImportJob|null $importJob */
        $importJob = BackgroundImportJob::find($this->importJobId);
        if (! $importJob || $importJob->cancel_requested) {
            return;
        }

        if ($importJob->storage_path === '' || ! Storage::disk($this->disk)->exists($importJob->storage_path)) {
            $importJob->update([
                'status'       => BackgroundImportJob::STATUS_FAILED,
                'completed_at' => now(),
                'errors'       => array_merge($importJob->errors ?? [], [[
                    'row'     => 0,
                    'message' => 'The uploaded file could not be found on disk.',
                ]]),
            ]);

            return;
        }

        $fileHash = hash_file('sha256', Storage::disk($this->disk)->path($importJob->storage_path));
        $existing = BackgroundImportJob::where('account_id', $importJob->account_id)
            ->where('file_hash', $fileHash)
            ->where('created_at', '>=', now()->subHour())
            ->whereNotIn('status', [
                BackgroundImportJob::STATUS_FAILED,
                BackgroundImportJob::STATUS_CANCELLED,
            ])
            ->where('id', '!=', $importJob->id)
            ->first();

        if ($existing) {
            $importJob->update([
                'status'       => BackgroundImportJob::STATUS_FAILED,
                'completed_at' => now(),
                'errors'       => array_merge($importJob->errors ?? [], [[
                    'row'     => 0,
                    'message' => "Duplicate import detected. An identical file was already uploaded (job #{$existing->id}).",
                ]]),
            ]);

            return;
        }

        $extension = strtolower(pathinfo($importJob->storage_path, PATHINFO_EXTENSION));
        $totalRows = match ($extension) {
            'vcf', 'vcard' => $this->countVCardEntries($importJob->storage_path),
            default        => $this->countCsvRows($importJob->storage_path),
        };

        if ($totalRows === 0) {
            $importJob->update([
                'status'       => BackgroundImportJob::STATUS_FAILED,
                'completed_at' => now(),
                'errors'       => array_merge($importJob->errors ?? [], [[
                    'row'     => 0,
                    'message' => 'The uploaded file contains no importable rows.',
                ]]),
            ]);

            return;
        }

        $importJob->update([
            'file_hash'        => $fileHash,
            'file_size'        => $importJob->file_size ?: (Storage::disk($this->disk)->size($importJob->storage_path) ?: 0),
            'total_rows'       => $totalRows,
            'status'           => BackgroundImportJob::STATUS_PROCESSING,
            'started_at'       => now(),
        ]);

        $batchSize = $importJob->batch_size ?: 50;
        $offsets = $totalRows <= $batchSize
            ? [0]
            : range(0, $totalRows - 1, $batchSize);

        $jobs = array_map(
            fn (int $offset) => (new ImportBatchJob($importJob->id, $offset, $batchSize))->onQueue('imports'),
            $offsets
        );

        Bus::chain($jobs)->dispatch();
    }

    private function countCsvRows(string $storagePath): int
    {
        $stream = Storage::disk($this->disk)->readStream($storagePath);
        if (! $stream) {
            return 0;
        }

        $count = 0;
        $firstLine = true;
        while (! feof($stream)) {
            $line = fgets($stream);
            if ($line === false) {
                break;
            }
            if ($firstLine) {
                $firstLine = false;
                continue;
            }
            if (trim($line) !== '') {
                $count++;
            }
        }
        fclose($stream);

        return $count;
    }

    private function countVCardEntries(string $storagePath): int
    {
        $stream = Storage::disk($this->disk)->readStream($storagePath);
        if (! $stream) {
            return 0;
        }

        $count = 0;
        while (! feof($stream)) {
            $line = fgets($stream);
            if ($line === false) {
                break;
            }

            if (strtoupper(trim($line)) === 'BEGIN:VCARD') {
                $count++;
            }
        }
        fclose($stream);

        return $count;
    }
}
