<?php

namespace App\Services\Import;

use App\Jobs\Import\ImportBatchJob;
use App\Models\Import\BackgroundImportJob;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Sabre\VObject\Reader;
use Sabre\VObject\Splitter\VCard as VCardReader;

class ImportUploadService
{
    const BATCH_SIZE = 50;
    const DUPLICATE_WINDOW_SEC = 3600;

    public function __construct(
        private readonly string $disk = 'local'
    ) {}

    public function execute(UploadedFile $file, int $accountId, int $userId): BackgroundImportJob
    {
        $fileHash = hash_file('sha256', $file->getRealPath());
        $fileSize = $file->getSize();

        // Duplicate detection
        $existing = BackgroundImportJob::where('account_id', $accountId)
            ->where('file_hash', $fileHash)
            ->where('created_at', '>=', now()->subSeconds(self::DUPLICATE_WINDOW_SEC))
            ->whereNotIn('status', [
                BackgroundImportJob::STATUS_FAILED,
                BackgroundImportJob::STATUS_CANCELLED,
            ])
            ->first();

        if ($existing) {
            throw new \RuntimeException(
                "Duplicate import detected. An identical file was already imported (job #{$existing->id}). " .
                "Cancel or wait for it to complete, or re-upload after 1 hour."
            );
        }

        $storagePath  = $file->store("imports/{$accountId}", $this->disk);
        $originalName = $file->getClientOriginalName();
        $extension    = strtolower($file->getClientOriginalExtension());

        $totalRows = match ($extension) {
            'csv', 'txt'   => $this->countCsvRows($storagePath),
            'vcf', 'vcard' => $this->countVCardEntries($storagePath),
            default        => $this->countCsvRows($storagePath),
        };

        if ($totalRows === 0) {
            Storage::disk($this->disk)->delete($storagePath);
            throw new \RuntimeException('The uploaded file contains no importable rows.');
        }

        $importJob = BackgroundImportJob::create([
            'account_id'   => $accountId,
            'user_id'      => $userId,
            'filename'     => $originalName,
            'storage_path' => $storagePath,
            'file_hash'    => $fileHash,
            'file_size'    => $fileSize,
            'total_rows'   => $totalRows,
            'processed_rows' => 0,
            'failed_rows'  => 0,
            'batch_size'   => self::BATCH_SIZE,
            'status'       => BackgroundImportJob::STATUS_PENDING,
            'cancel_requested' => false,
            'errors'       => [],
        ]);

        // FIX: range() throws ValueError when step > (end - start).
        // e.g. range(0, 1, 50) crashes because step 50 > span of 1.
        // For files smaller than one batch, just dispatch a single job at offset 0.
        if ($totalRows <= self::BATCH_SIZE) {
            $offsets = [0];
        } else {
            $offsets = range(0, $totalRows - 1, self::BATCH_SIZE);
        }

        $jobs = array_map(
            fn (int $offset) => new ImportBatchJob($importJob->id, $offset, self::BATCH_SIZE),
            $offsets
        );

        Bus::chain($jobs)->dispatch();

        return $importJob;
    }

    private function countCsvRows(string $storagePath): int
    {
        $stream = Storage::disk($this->disk)->readStream($storagePath);
        if (! $stream) {
            return 0;
        }

        $count     = 0;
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

        $reader = new VCardReader(
            $stream,
            Reader::OPTION_FORGIVING + Reader::OPTION_IGNORE_INVALID_LINES
        );

        $count = 0;
        while (true) {
            try {
                $entry = $reader->getNext();
                if (! $entry) {
                    break;
                }
                $count++;
            } catch (\Throwable) {
                $count++;
            }
        }
        fclose($stream);

        return $count;
    }
}
