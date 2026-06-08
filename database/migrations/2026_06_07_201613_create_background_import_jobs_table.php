<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('background_import_jobs', function (Blueprint $table) {
            // ── Primary / foreign keys ────────────────────────────────────────
            $table->id();
            $table->unsignedBigInteger('account_id')->index();  // Scopes all queries; enables future sharding by account
            $table->unsignedBigInteger('user_id')->index();     // Audit: who triggered the import

            // ── File metadata ─────────────────────────────────────────────────
            $table->string('filename');                         // Original client filename shown to the user
            $table->string('storage_path');                     // Actual path on disk / S3 (differs from filename after store())
            $table->string('file_hash', 64)->nullable()->index(); // SHA-256 of file contents; used for duplicate detection
            $table->unsignedBigInteger('file_size')->default(0);  // Bytes; paired with file_hash for duplicate check

            // ── Progress counters ─────────────────────────────────────────────
            $table->unsignedInteger('total_rows')->default(0);       // Parsed once at upload time
            $table->unsignedInteger('processed_rows')->default(0);   // Incremented atomically by each batch
            $table->unsignedInteger('failed_rows')->default(0);      // Rows that failed validation / insertion
            $table->unsignedInteger('batch_size')->default(50);      // Configurable; stored so progress math is accurate

            // ── Status ────────────────────────────────────────────────────────
            // pending → processing → completed | failed | cancelled
            $table->enum('status', ['pending', 'processing', 'completed', 'failed', 'cancelled'])
                ->default('pending')
                ->index();

            // ── Cancellation support ──────────────────────────────────────────
            // A soft "poison pill": dispatched batch jobs check this flag before
            // processing. Set to true by the cancel endpoint.
            $table->boolean('cancel_requested')->default(false);

            // ── Error storage ─────────────────────────────────────────────────
            // JSON array of {row, name, email, phone, raw, message} objects.
            // Stored inline for fast retrieval on the progress endpoint.
            // ADR: We cap this at 1000 error entries (see ImportBatchJob) to
            // avoid unbounded column growth. A separate error_rows table would
            // be better at scale — but adds join overhead for the common case.
            $table->json('errors')->nullable();

            // ── Timestamps ───────────────────────────────────────────────────
            $table->timestamp('started_at')->nullable();    // Set when first batch begins
            $table->timestamp('completed_at')->nullable();  // Set when all batches finish (or fail/cancel)
            $table->timestamps();

            // ── Indexes ───────────────────────────────────────────────────────
            $table->index(['account_id', 'status']);  // List endpoint: WHERE account_id = ? AND status = ?
            $table->index(['account_id', 'created_at']); // Sorted list by recency
            $table->index(['status', 'started_at']);  // Stuck-job detection query
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('background_import_jobs');
    }
};
