<?php

namespace Tests\Feature\Import;

use App\Jobs\Import\ImportBatchJob;
use App\Models\Import\BackgroundImportJob;
use App\Models\User\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Tests\TestCase;

class ImportApiTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = factory(User::class)->create();
        Storage::fake('local');
        Bus::fake();
    }

    // ── POST /api/import ──────────────────────────────────────────────────────

    /** @test */
    public function it_accepts_a_valid_csv_upload_and_returns_pending_job()
    {
        Passport::actingAs($this->user);

        $csvContent = "first_name,last_name,email\nJohn,Doe,john@example.com\nJane,Smith,jane@example.com\n";
        $file = UploadedFile::fake()->createWithContent('contacts.csv', $csvContent);

        $response = $this->postJson('/api/import', ['file' => $file]);

        $response->assertStatus(201)
            ->assertJsonStructure(['data' => [
                'id', 'filename', 'total_rows', 'processed_rows',
                'failed_rows', 'status', 'created_at',
            ]])
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.filename', 'contacts.csv')
            ->assertJsonPath('data.processed_rows', 0);

        $this->assertDatabaseHas('background_import_jobs', [
            'account_id' => $this->user->account_id,
            'user_id'    => $this->user->id,
            'filename'   => 'contacts.csv',
            'status'     => 'pending',
        ]);
    }

    /** @test */
    public function it_rejects_upload_without_file()
    {
        Passport::actingAs($this->user);

        $this->postJson('/api/import', [])->assertStatus(422);
    }

    /** @test */
    public function it_rejects_duplicate_file_uploads_within_one_hour()
    {
        Passport::actingAs($this->user);

        $csvContent = "first_name,last_name\nJohn,Doe\n";

        $file1 = UploadedFile::fake()->createWithContent('contacts.csv', $csvContent);
        $this->postJson('/api/import', ['file' => $file1])->assertStatus(201);

        $file2 = UploadedFile::fake()->createWithContent('contacts.csv', $csvContent);
        $response = $this->postJson('/api/import', ['file' => $file2]);

        $response->assertStatus(422);
        $this->assertStringContainsString('Duplicate', $response->json('error'));
    }

    /** @test */
    public function it_dispatches_batch_jobs_on_upload()
    {
        Passport::actingAs($this->user);

        $lines = ["first_name,last_name\n"];
        for ($i = 1; $i <= 10; $i++) {
            $lines[] = "Contact{$i},Last{$i}\n";
        }
        $file = UploadedFile::fake()->createWithContent('contacts.csv', implode('', $lines));

        $response = $this->postJson('/api/import', ['file' => $file]);
        $response->assertStatus(201);
        $response->assertJsonPath('data.total_rows', 10);

        // Verify a job record was created with pending status
        $this->assertDatabaseHas('background_import_jobs', [
            'account_id' => $this->user->account_id,
            'status'     => 'pending',
            'total_rows' => 10,
        ]);

        // Verify Bus dispatched a chain (Bus::fake records chained jobs as dispatched)
        Bus::assertDispatched(ImportBatchJob::class);
    }

    // ── GET /api/import ───────────────────────────────────────────────────────

    /** @test */
    public function it_lists_imports_for_current_account_only()
    {
        Passport::actingAs($this->user);

        $otherUser = factory(User::class)->create();

        factory(BackgroundImportJob::class)->create(['account_id' => $this->user->account_id, 'user_id' => $this->user->id]);
        factory(BackgroundImportJob::class)->create(['account_id' => $this->user->account_id, 'user_id' => $this->user->id]);
        factory(BackgroundImportJob::class)->create(['account_id' => $otherUser->account_id,  'user_id' => $otherUser->id]);

        $response = $this->getJson('/api/import')
            ->assertStatus(200)
            ->assertJsonStructure(['data', 'meta' => ['current_page', 'per_page', 'total', 'last_page']]);

        $this->assertCount(2, $response->json('data'));
        $this->assertEquals(2, $response->json('meta.total'));
    }

    /** @test */
    public function list_endpoint_supports_pagination()
    {
        Passport::actingAs($this->user);

        factory(BackgroundImportJob::class, 15)->create([
            'account_id' => $this->user->account_id,
            'user_id'    => $this->user->id,
        ]);

        $response = $this->getJson('/api/import?per_page=5&page=2')->assertStatus(200);

        $this->assertCount(5, $response->json('data'));
        $this->assertEquals(2, $response->json('meta.current_page'));
        $this->assertEquals(15, $response->json('meta.total'));
    }

    // ── GET /api/import/{id} ──────────────────────────────────────────────────

    /** @test */
    public function it_returns_detailed_status_with_progress_and_errors()
    {
        Passport::actingAs($this->user);

        $errorsArray = [
            ['row' => 42, 'message' => "Invalid email: 'not-an-email'"],
            ['row' => 87, 'message' => 'Missing required field: name'],
        ];

        $importJob = factory(BackgroundImportJob::class)->create([
            'account_id'     => $this->user->account_id,
            'user_id'        => $this->user->id,
            'total_rows'     => 500,
            'processed_rows' => 320,
            'failed_rows'    => 2,
            'status'         => 'processing',
            'started_at'     => now()->subMinutes(5),
            // Store as JSON string — legacy factories don't auto-cast
            'errors'         => json_encode($errorsArray),
        ]);

        $response = $this->getJson("/api/import/{$importJob->id}")
            ->assertStatus(200)
            ->assertJsonStructure(['data' => [
                'id', 'filename', 'total_rows', 'processed_rows', 'failed_rows',
                'status', 'progress_pct', 'errors', 'estimated_remaining_sec',
            ]]);

        $this->assertEquals(64, $response->json('data.progress_pct'));
        // errors in response is decoded array
        $this->assertCount(2, $response->json('data.errors'));
    }

    /** @test */
    public function it_returns_404_for_import_belonging_to_another_account()
    {
        Passport::actingAs($this->user);

        $otherUser = factory(User::class)->create();
        $importJob = factory(BackgroundImportJob::class)->create([
            'account_id' => $otherUser->account_id,
            'user_id'    => $otherUser->id,
        ]);

        $this->getJson("/api/import/{$importJob->id}")->assertStatus(404);
    }

    // ── POST /api/import/{id}/cancel ──────────────────────────────────────────

    /** @test */
    public function it_sets_cancel_requested_on_a_processing_import()
    {
        Passport::actingAs($this->user);

        $importJob = factory(BackgroundImportJob::class)->create([
            'account_id' => $this->user->account_id,
            'user_id'    => $this->user->id,
            'status'     => 'processing',
        ]);

        $this->postJson("/api/import/{$importJob->id}/cancel")->assertStatus(200);

        $this->assertTrue((bool) $importJob->fresh()->cancel_requested);
    }

    /** @test */
    public function it_rejects_cancel_on_completed_import()
    {
        Passport::actingAs($this->user);

        $importJob = factory(BackgroundImportJob::class)->create([
            'account_id' => $this->user->account_id,
            'user_id'    => $this->user->id,
            'status'     => 'completed',
        ]);

        $this->postJson("/api/import/{$importJob->id}/cancel")->assertStatus(422);
    }

    // ── GET /api/import/{id}/errors ───────────────────────────────────────────

    /** @test */
    public function it_returns_paginated_errors()
    {
        Passport::actingAs($this->user);

        $errors = [];
        for ($i = 1; $i <= 25; $i++) {
            $errors[] = ['row' => $i, 'message' => "Error at row {$i}", 'name' => '', 'email' => '', 'phone' => '', 'raw' => ''];
        }

        $importJob = factory(BackgroundImportJob::class)->create([
            'account_id' => $this->user->account_id,
            'user_id'    => $this->user->id,
            'errors'     => json_encode($errors),
        ]);

        $response = $this->getJson("/api/import/{$importJob->id}/errors?per_page=10&page=1")
            ->assertStatus(200);

        $this->assertCount(10, $response->json('data'));
        $this->assertEquals(25, $response->json('meta.total'));
        $this->assertEquals(3, $response->json('meta.last_page'));
    }

    // ── GET /api/import/{id}/errors.csv ──────────────────────────────────────

    /** @test */
    public function it_downloads_error_csv_with_correct_content()
    {
        Passport::actingAs($this->user);

        $importJob = factory(BackgroundImportJob::class)->create([
            'account_id' => $this->user->account_id,
            'user_id'    => $this->user->id,
            'filename'   => 'contacts.csv',
            'errors'     => json_encode([
                [
                    'row'         => 42,
                    'raw_headers' => ['name', 'email', 'phone'],
                    'raw_values'  => ['John Doe', 'not-an-email', ''],
                    'message'     => "Invalid email: 'not-an-email'",
                ],
                [
                    'row'         => 87,
                    'raw_headers' => ['name', 'email', 'phone'],
                    'raw_values'  => ['Jane', '', ''],
                    'message'     => 'Missing required field: name',
                ],
            ]),
        ]);

        $response = $this->get("/api/import/{$importJob->id}/errors.csv")
            ->assertStatus(200);

        $content = $response->getContent();
        $this->assertStringContainsString('name,email,phone,error', $content);
        $this->assertStringContainsString('Invalid email', $content);
        $this->assertStringContainsString('Missing required field: name', $content);
    }
}
