<?php

namespace Tests\Unit\Import;

use App\Models\Import\BackgroundImportJob;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class BackgroundImportJobTest extends TestCase
{
    use DatabaseTransactions;

    /** @test */
    public function progress_pct_is_zero_when_total_rows_is_zero()
    {
        $job = new BackgroundImportJob(['total_rows' => 0, 'processed_rows' => 0]);
        $this->assertEquals(0, $job->progressPct());
    }

    /** @test */
    public function progress_pct_calculates_correctly()
    {
        $job = new BackgroundImportJob(['total_rows' => 500, 'processed_rows' => 320]);
        $this->assertEquals(64, $job->progressPct());
    }

    /** @test */
    public function progress_pct_is_100_when_all_rows_processed()
    {
        $job = new BackgroundImportJob(['total_rows' => 100, 'processed_rows' => 100]);
        $this->assertEquals(100, $job->progressPct());
    }

    /** @test */
    public function estimated_remaining_seconds_returns_null_when_not_started()
    {
        $job = new BackgroundImportJob([
            'total_rows'     => 500,
            'processed_rows' => 100,
            'started_at'     => null,
        ]);
        $this->assertNull($job->estimatedRemainingSeconds());
    }

    /** @test */
    public function estimated_remaining_seconds_returns_null_when_no_rows_processed()
    {
        $job = new BackgroundImportJob([
            'total_rows'     => 500,
            'processed_rows' => 0,
            'started_at'     => now()->subSeconds(10),
        ]);
        $this->assertNull($job->estimatedRemainingSeconds());
    }

    /** @test */
    public function estimated_remaining_seconds_is_reasonable()
    {
        $job = new BackgroundImportJob([
            'total_rows'     => 500,
            'processed_rows' => 250,
            'started_at'     => now()->subSeconds(25),
        ]);

        $eta = $job->estimatedRemainingSeconds();
        $this->assertNotNull($eta);
        $this->assertGreaterThan(0, $eta);
        $this->assertLessThan(120, $eta);
    }

    /** @test */
    public function append_error_stores_error_in_array()
    {
        $job = new BackgroundImportJob(['errors' => null]);
        $job->appendError(['row' => 1, 'message' => 'Bad email']);

        $this->assertCount(1, $job->errors);
        $this->assertEquals('Bad email', $job->errors[0]['message']);
    }

    /** @test */
    public function append_error_does_not_exceed_max_inline_errors()
    {
        $existing = array_fill(0, BackgroundImportJob::MAX_INLINE_ERRORS, ['row' => 1, 'message' => 'err']);
        $job = new BackgroundImportJob(['errors' => $existing]);

        $job->appendError(['row' => 9999, 'message' => 'overflow']);

        $this->assertCount(BackgroundImportJob::MAX_INLINE_ERRORS, $job->errors);
    }

    /** @test */
    public function append_error_adds_to_existing_errors()
    {
        $job = new BackgroundImportJob([
            'errors' => [['row' => 1, 'message' => 'first']],
        ]);
        $job->appendError(['row' => 2, 'message' => 'second']);

        $this->assertCount(2, $job->errors);
    }
}
