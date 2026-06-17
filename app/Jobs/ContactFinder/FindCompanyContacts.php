<?php

namespace App\Jobs\ContactFinder;

use App\Modules\ContactFinder\DTOs\ContactResult;
use App\Modules\ContactFinder\Services\ContactAggregator;
use App\Modules\ContactFinder\Services\NameNormaliser;
use App\Modules\ContactFinder\Services\Providers\MockProviderRepository;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class FindCompanyContacts implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        private readonly string $csvInputPath,
        private readonly string $csvOutputPath,
        private readonly string $mockDataPath,
    ) {}

    public function handle(): void
    {
        $repository  = new MockProviderRepository($this->mockDataPath);
        $aggregator  = new ContactAggregator(new NameNormaliser());

        $companies = $this->readCsv($this->csvInputPath);

        Log::info('FindCompanyContacts started', [
            'input'    => $this->csvInputPath,
            'output'   => $this->csvOutputPath,
            'total'    => count($companies),
        ]);

        $results = [];

        foreach ($companies as $row) {
            $companyName = trim($row['company_name'] ?? '');

            if ($companyName === '') {
                continue;
            }

            $response = $repository->find($companyName);
            $result   = $aggregator->aggregate($companyName, $response);
            $results[] = $result;

            Log::info('Contact resolved', [
                'company'          => $companyName,
                'confidence_score' => $result->confidenceScore,
                'needs_review'     => $result->needsHumanReview,
            ]);
        }

        $this->writeCsv($this->csvOutputPath, $results);

        Log::info('FindCompanyContacts completed', [
            'total'         => count($results),
            'auto_resolved' => count(array_filter($results, fn (ContactResult $r) => !$r->needsHumanReview)),
            'needs_review'  => count(array_filter($results, fn (ContactResult $r) => $r->needsHumanReview)),
            'output'        => $this->csvOutputPath,
        ]);
    }

    /** @return array<int, array<string, string>> */
    private function readCsv(string $path): array
    {
        if (!file_exists($path)) {
            throw new \RuntimeException("CSV input file not found: {$path}");
        }

        $handle = fopen($path, 'r');
        $header = fgetcsv($handle);
        $header = array_map('trim', $header);

        $rows = [];
        while (($line = fgetcsv($handle)) !== false) {
            $rows[] = array_combine($header, $line);
        }

        fclose($handle);
        return $rows;
    }

    /** @param ContactResult[] $results */
    private function writeCsv(string $path, array $results): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $handle = fopen($path, 'w');

        if (empty($results)) {
            fclose($handle);
            return;
        }

        // Header
        fputcsv($handle, array_keys($results[0]->toArray()));

        foreach ($results as $result) {
            fputcsv($handle, $result->toArray());
        }

        fclose($handle);
    }
}
