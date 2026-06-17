<?php

namespace Tests\Feature\ContactFinder;

use App\Jobs\ContactFinder\FindCompanyContacts;
use Illuminate\Foundation\Testing\WithFaker;
use Tests\TestCase;

class FindCompanyContactsJobTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/contact_finder_test_' . uniqid();
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        array_map('unlink', glob("{$this->tmpDir}/*"));
        rmdir($this->tmpDir);
    }

    public function test_job_produces_csv_with_expected_columns(): void
    {
        $csvInput  = $this->tmpDir . '/companies.csv';
        $csvOutput = $this->tmpDir . '/companies_scores.csv';
        $mockPath  = base_path('challenge/mocks/enrichment_responses.json');

        file_put_contents($csvInput, implode("\n", [
            'company_name,mailing_address',
            '"Cedar Ridge Plumbing LLC","4821 Maple Ave, Lincoln, NE 68504"',
            '"Summit Pest Control","6310 Highland Blvd, Reno, NV 89506"',
        ]));

        $job = new FindCompanyContacts($csvInput, $csvOutput, $mockPath);
        $job->handle();

        $this->assertFileExists($csvOutput);

        $rows = $this->parseCsv($csvOutput);
        $this->assertCount(2, $rows);

        $expectedColumns = [
            'company_name', 'contact_name', 'contact_role',
            'contact_email_or_phone', 'confidence_score', 'source',
            'needs_human_review', 'reason',
        ];
        foreach ($expectedColumns as $col) {
            $this->assertArrayHasKey($col, $rows[0], "Missing column: {$col}");
        }
    }

    public function test_job_emits_high_confidence_row_for_well_matched_company(): void
    {
        $csvInput  = $this->tmpDir . '/companies.csv';
        $csvOutput = $this->tmpDir . '/companies_scores.csv';
        $mockPath  = base_path('challenge/mocks/enrichment_responses.json');

        file_put_contents($csvInput, implode("\n", [
            'company_name,mailing_address',
            '"Pioneer Landscaping Inc","940 Prairie View Dr, Boise, ID 83704"',
        ]));

        (new FindCompanyContacts($csvInput, $csvOutput, $mockPath))->handle();

        $rows = $this->parseCsv($csvOutput);
        $this->assertCount(1, $rows);
        $this->assertSame('false', $rows[0]['needs_human_review']);
        $this->assertGreaterThanOrEqual(70, (int) $rows[0]['confidence_score']);
        $this->assertNotEmpty($rows[0]['contact_email_or_phone']);
    }

    public function test_job_flags_cannot_verify_rows(): void
    {
        $csvInput  = $this->tmpDir . '/companies.csv';
        $csvOutput = $this->tmpDir . '/companies_scores.csv';
        $mockPath  = base_path('challenge/mocks/enrichment_responses.json');

        // "Unknown Company" is not in the mock data → no sources
        file_put_contents($csvInput, implode("\n", [
            'company_name,mailing_address',
            '"Unknown Company XYZ","123 Nowhere St"',
        ]));

        (new FindCompanyContacts($csvInput, $csvOutput, $mockPath))->handle();

        $rows = $this->parseCsv($csvOutput);
        $this->assertSame('true', $rows[0]['needs_human_review']);
        $this->assertSame('', $rows[0]['contact_email_or_phone']);
        $this->assertSame('no_sources_found', $rows[0]['reason']);
    }

    public function test_job_processes_all_rows_in_full_csv(): void
    {
        $csvInput  = base_path('challenge/data/companies.csv');
        $csvOutput = $this->tmpDir . '/companies_scores.csv';
        $mockPath  = base_path('challenge/mocks/enrichment_responses.json');

        (new FindCompanyContacts($csvInput, $csvOutput, $mockPath))->handle();

        $inputRows  = $this->parseCsv($csvInput);
        $outputRows = $this->parseCsv($csvOutput);

        $this->assertCount(count($inputRows), $outputRows);
    }

    public function test_job_never_emits_contact_for_below_threshold_rows(): void
    {
        $csvInput  = base_path('challenge/data/companies.csv');
        $csvOutput = $this->tmpDir . '/companies_scores.csv';
        $mockPath  = base_path('challenge/mocks/enrichment_responses.json');

        (new FindCompanyContacts($csvInput, $csvOutput, $mockPath))->handle();

        $rows = $this->parseCsv($csvOutput);

        foreach ($rows as $row) {
            if ($row['needs_human_review'] === 'true') {
                $this->assertSame(
                    '',
                    $row['contact_email_or_phone'],
                    "Row for {$row['company_name']} has needs_human_review=true but non-empty contact"
                );
            }
        }
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /** @return array<int, array<string, string>> */
    private function parseCsv(string $path): array
    {
        $handle = fopen($path, 'r');
        $header = fgetcsv($handle);
        $rows   = [];
        while (($line = fgetcsv($handle)) !== false) {
            $rows[] = array_combine($header, $line);
        }
        fclose($handle);
        return $rows;
    }
}
