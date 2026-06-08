<?php

namespace App\Models\Import;

use App\Models\Account\Account;
use App\Models\User\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int    $id
 * @property int    $account_id
 * @property int    $user_id
 * @property string $filename
 * @property string $storage_path
 * @property string $file_hash
 * @property int    $file_size
 * @property int    $total_rows
 * @property int    $processed_rows
 * @property int    $failed_rows
 * @property int    $batch_size
 * @property string $status          pending|processing|completed|failed|cancelled
 * @property bool   $cancel_requested
 * @property array  $errors
 * @property \Carbon\Carbon|null $started_at
 * @property \Carbon\Carbon|null $completed_at
 * @property \Carbon\Carbon $created_at
 * @property \Carbon\Carbon $updated_at
 */
class BackgroundImportJob extends Model
{
    protected $table = 'background_import_jobs';

    protected $guarded = ['id'];

    protected $casts = [
        'errors'           => 'array',
        'cancel_requested' => 'boolean',
        'started_at'       => 'datetime',
        'completed_at'     => 'datetime',
    ];

    // ── Status constants ──────────────────────────────────────────────────────

    const STATUS_PENDING    = 'pending';
    const STATUS_PROCESSING = 'processing';
    const STATUS_COMPLETED  = 'completed';
    const STATUS_FAILED     = 'failed';
    const STATUS_CANCELLED  = 'cancelled';

    // Maximum number of per-row errors we persist inline.
    // Beyond this we truncate to avoid unbounded JSON growth.
    const MAX_INLINE_ERRORS = 1000;

    // ── Relationships ─────────────────────────────────────────────────────────

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    // ── Computed helpers ──────────────────────────────────────────────────────

    public function progressPct(): int
    {
        if ($this->total_rows === 0) {
            return 0;
        }

        return (int) round(($this->processed_rows / $this->total_rows) * 100);
    }

    /**
     * Rough ETA in seconds based on rows/sec rate since started_at.
     */
    public function estimatedRemainingSeconds(): ?int
    {
        if (! $this->started_at || $this->processed_rows === 0) {
            return null;
        }

        $elapsedSec = now()->diffInSeconds($this->started_at);
        $rowsPerSec = $this->processed_rows / max($elapsedSec, 1);
        $remaining  = $this->total_rows - $this->processed_rows;

        return (int) ceil($remaining / max($rowsPerSec, 0.001));
    }

    /**
     * Append a single row-level error. Truncates at MAX_INLINE_ERRORS.
     */
    public function appendError(array $error): void
    {
        $errors = $this->errors ?? [];
        if (count($errors) < self::MAX_INLINE_ERRORS) {
            $errors[] = $error;
            $this->errors = $errors;
        }
    }

    /**
     * Atomically increment processed_rows (safe with concurrent batch workers).
     */
    public function incrementProcessed(int $count): void
    {
        $this->increment('processed_rows', $count);
    }

    /**
     * Atomically increment failed_rows.
     */
    public function incrementFailed(int $count): void
    {
        $this->increment('failed_rows', $count);
    }
}
