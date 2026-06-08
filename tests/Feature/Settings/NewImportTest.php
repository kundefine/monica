<?php

namespace Tests\Feature\Settings;

use App\Jobs\Import\UploadImportFileJob;
use App\Models\Import\BackgroundImportJob;
use App\Models\User\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class NewImportTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['monica.signup_double_optin' => false]);

        $this->user = factory(User::class)->create();
        Storage::fake('local');
        Bus::fake();
        $this->withoutMiddleware();
    }

    /** @test */
    public function it_displays_the_new_import_page()
    {
        $response = $this->actingAs($this->user)->get('/settings/new_import');

        $response->assertStatus(200);
        $response->assertSee('New Import');
    }

    /** @test */
    public function it_uploads_a_csv_and_redirects_to_the_progress_page()
    {
        $file = UploadedFile::fake()->createWithContent(
            'contacts.csv',
            "first_name,last_name,email\nJohn,Doe,john@example.com\n"
        );

        $response = $this->actingAs($this->user)
            ->post('/settings/new_import', ['file' => $file]);

        $response->assertRedirect();

        $importJob = BackgroundImportJob::where('account_id', $this->user->account_id)->first();
        $this->assertNotNull($importJob);
        $this->assertSame('pending', $importJob->status);
        $this->assertNotEmpty($importJob->storage_path);

        Storage::disk('local')->assertExists($importJob->storage_path);
        Bus::assertDispatched(UploadImportFileJob::class);
    }

    /** @test */
    public function it_returns_a_no_store_status_payload_for_polling()
    {
        $importJob = factory(BackgroundImportJob::class)->create([
            'account_id'     => $this->user->account_id,
            'user_id'        => $this->user->id,
            'status'         => BackgroundImportJob::STATUS_PROCESSING,
            'total_rows'     => 500,
            'processed_rows' => 399,
            'failed_rows'    => 1,
        ]);

        $response = $this->actingAs($this->user)->get('/settings/new_import/' . $importJob->id . '/status');

        $response->assertStatus(200);
        $response->assertHeader('Cache-Control', 'max-age=0, must-revalidate, no-cache, no-store, private');
        $response->assertJson([
            'data' => [
                'id'            => $importJob->id,
                'filename'      => $importJob->filename,
                'total_rows'    => 500,
                'processed_rows'=> 399,
                'failed_rows'   => 1,
                'status'        => BackgroundImportJob::STATUS_PROCESSING,
                'progress_pct'  => 80,
            ],
        ]);
    }
}
