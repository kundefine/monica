<?php

namespace Tests\Feature\Import;

use App\Models\Contact\Contact;
use App\Models\Import\BackgroundImportJob;
use App\Models\User\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Tests\TestCase;

class ImportBatchJobTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = factory(User::class)->create();
        Storage::fake('local');
    }

    // ── Batch processing ──────────────────────────────────────────────────────

    /** @test */
    public function it_processes_csv_batch_and_updates_counters()
    {
        $csvContent = "first_name,last_name,email\n"
            . "Alice,Smith,alice@example.com\n"
            . "Bob,Jones,bob@example.com\n";

        Storage::disk('local')->put('imports/test/contacts.csv', $csvContent);

        $importJob = factory(BackgroundImportJob::class)->create([
            'account_id'   => $this->user->account_id,
            'user_id'      => $this->user->id,
            'filename'     => 'contacts.csv',
            'storage_path' => 'imports/test/contacts.csv',
            'total_rows'   => 2,
            'batch_size'   => 50,
            'status'       => 'pending',
        ]);

        (new \App\Jobs\Import\ImportBatchJob($importJob->id, 0, 50))->handle();

        $importJob->refresh();
        $this->assertEquals('completed', $importJob->status);
        $this->assertEquals(2, $importJob->processed_rows);
        $this->assertEquals(0, $importJob->failed_rows);
        $this->assertNotNull($importJob->completed_at);

        // Verify contacts were actually created
        $this->assertEquals(2, Contact::where('account_id', $this->user->account_id)->count());
    }

    /** @test */
    public function it_skips_invalid_rows_and_records_errors()
    {
        // Row 1: missing name; Row 2: invalid email; Row 3: valid
        $csvContent = "first_name,last_name,email\n"
            . ",,notanemail\n"
            . "Carol,White,bad-email\n"
            . "Dave,Black,dave@example.com\n";

        Storage::disk('local')->put('imports/test/mixed.csv', $csvContent);

        $importJob = factory(BackgroundImportJob::class)->create([
            'account_id'   => $this->user->account_id,
            'user_id'      => $this->user->id,
            'filename'     => 'mixed.csv',
            'storage_path' => 'imports/test/mixed.csv',
            'total_rows'   => 3,
            'batch_size'   => 50,
            'status'       => 'pending',
        ]);

        (new \App\Jobs\Import\ImportBatchJob($importJob->id, 0, 50))->handle();

        $importJob->refresh();

        // Not all rows failed, so status = completed
        $this->assertEquals('completed', $importJob->status);
        $this->assertEquals(1, $importJob->processed_rows); // Dave only
        $this->assertEquals(2, $importJob->failed_rows);    // row 1 + row 2

        // Errors should be recorded
        $errors = $importJob->errors;
        if (is_string($errors)) {
            $errors = json_decode($errors, true) ?? [];
        }
        $this->assertCount(2, $errors);
    }

    /** @test */
    public function it_marks_import_as_failed_when_all_rows_fail()
    {
        // Both rows have no name — will fail validation
        $csvContent = "first_name,last_name\n"
            . ",\n"
            . ",\n";

        Storage::disk('local')->put('imports/test/bad.csv', $csvContent);

        $importJob = factory(BackgroundImportJob::class)->create([
            'account_id'   => $this->user->account_id,
            'user_id'      => $this->user->id,
            'storage_path' => 'imports/test/bad.csv',
            'total_rows'   => 2,
            'batch_size'   => 50,
            'status'       => 'pending',
        ]);

        (new \App\Jobs\Import\ImportBatchJob($importJob->id, 0, 50))->handle();

        $this->assertEquals('failed', $importJob->fresh()->status);
    }

    /** @test */
    public function it_sets_started_at_on_first_batch()
    {
        $csvContent = "first_name\nAlice\n";
        Storage::disk('local')->put('imports/test/a.csv', $csvContent);

        $importJob = factory(BackgroundImportJob::class)->create([
            'account_id'   => $this->user->account_id,
            'user_id'      => $this->user->id,
            'storage_path' => 'imports/test/a.csv',
            'total_rows'   => 1,
            'batch_size'   => 50,
            'status'       => 'pending',
            'started_at'   => null,
        ]);

        (new \App\Jobs\Import\ImportBatchJob($importJob->id, 0, 50))->handle();

        $this->assertNotNull($importJob->fresh()->started_at);
    }

    /** @test */
    public function it_skips_vcard_entries_with_invalid_email_and_records_errors()
    {
        $vcardContent = "BEGIN:VCARD\n"
            . "VERSION:3.0\n"
            . "N:Email;Invalid;;;\n"
            . "FN:Invalid Email\n"
            . "EMAIL:not-an-email\n"
            . "TEL:+1555010105\n"
            . "END:VCARD\n"
            . "BEGIN:VCARD\n"
            . "VERSION:3.0\n"
            . "N:Davis;Charlie;;;\n"
            . "FN:Charlie Davis\n"
            . "EMAIL:charlie.davis@example.com\n"
            . "TEL:+1555010107\n"
            . "END:VCARD\n";

        Storage::disk('local')->put('imports/test/contacts.vcf', $vcardContent);

        $importJob = factory(BackgroundImportJob::class)->create([
            'account_id'   => $this->user->account_id,
            'user_id'      => $this->user->id,
            'filename'     => 'contacts.vcf',
            'storage_path' => 'imports/test/contacts.vcf',
            'total_rows'   => 2,
            'batch_size'   => 50,
            'status'       => 'pending',
        ]);

        (new \App\Jobs\Import\ImportBatchJob($importJob->id, 0, 50))->handle();

        $importJob->refresh();
        $errors = is_string($importJob->errors)
            ? json_decode($importJob->errors, true)
            : $importJob->errors;

        $this->assertEquals('completed', $importJob->status);
        $this->assertEquals(1, $importJob->processed_rows);
        $this->assertEquals(1, $importJob->failed_rows);
        $this->assertCount(1, $errors);
        $this->assertEquals("Invalid email: 'not-an-email'", $errors[0]['message']);
        $this->assertDatabaseMissing('contact_fields', ['data' => 'not-an-email']);
    }

    // ── Cancellation ──────────────────────────────────────────────────────────

    /** @test */
    public function it_stops_processing_when_cancel_requested_is_set()
    {
        $csvContent = "first_name\nAlice\nBob\n";
        Storage::disk('local')->put('imports/test/cancel.csv', $csvContent);

        $importJob = factory(BackgroundImportJob::class)->create([
            'account_id'       => $this->user->account_id,
            'user_id'          => $this->user->id,
            'storage_path'     => 'imports/test/cancel.csv',
            'total_rows'       => 2,
            'batch_size'       => 50,
            'status'           => 'processing',
            'cancel_requested' => true,
        ]);

        (new \App\Jobs\Import\ImportBatchJob($importJob->id, 0, 50))->handle();

        $importJob->refresh();
        $this->assertEquals('cancelled', $importJob->status);
        $this->assertEquals(0, $importJob->processed_rows);
    }

    /** @test */
    public function it_skips_batches_for_already_completed_jobs()
    {
        $importJob = factory(BackgroundImportJob::class)->create([
            'account_id' => $this->user->account_id,
            'user_id'    => $this->user->id,
            'status'     => 'completed',
        ]);

        (new \App\Jobs\Import\ImportBatchJob($importJob->id, 0, 50))->handle();

        $this->assertEquals('completed', $importJob->fresh()->status);
    }

    // ── Error CSV generation ──────────────────────────────────────────────────

    /** @test */
    public function error_csv_contains_original_row_data_and_error_message()
    {
        Passport::actingAs($this->user);

        $importJob = factory(BackgroundImportJob::class)->create([
            'account_id' => $this->user->account_id,
            'user_id'    => $this->user->id,
            'filename'   => 'contacts.csv',
            'errors'     => json_encode([
                [
                    'row'     => 42,
                    'name'    => 'John Doe',
                    'email'   => 'not-an-email',
                    'phone'   => '',
                    'raw'     => '"John Doe",not-an-email,',
                    'message' => "Invalid email: 'not-an-email'",
                ],
            ]),
        ]);

        $response = $this->get("/api/import/{$importJob->id}/errors.csv")
            ->assertStatus(200);

        $content = $response->getContent();
        $this->assertStringContainsString('row,name,email,phone,raw_data,error', $content);
        $this->assertStringContainsString('John Doe', $content);
        $this->assertStringContainsString('not-an-email', $content);
        $this->assertStringContainsString("Invalid email: 'not-an-email'", $content);
    }

    // ── Progress endpoint performance ─────────────────────────────────────────

    /** @test */
    public function progress_endpoint_does_not_query_contacts_table()
    {
        Passport::actingAs($this->user);

        $importJob = factory(BackgroundImportJob::class)->create([
            'account_id'     => $this->user->account_id,
            'user_id'        => $this->user->id,
            'total_rows'     => 1000,
            'processed_rows' => 500,
            'status'         => 'processing',
        ]);

        $queries = [];
        \DB::listen(function ($q) use (&$queries) {
            $queries[] = $q->sql;
        });

        $this->getJson("/api/import/{$importJob->id}")->assertStatus(200);

        $contactQueries = array_filter($queries, function ($sql) {
            return stripos($sql, 'contacts') !== false;
        });

        $this->assertEmpty($contactQueries, 'Progress endpoint must not query the contacts table');
    }
}
