<?php

namespace App\Modules\ContactFinder\Services\Providers;

use App\Modules\ContactFinder\DTOs\ProviderResponse;

class MockProviderRepository
{
    private array $data;

    public function __construct(string $mockFilePath)
    {
        $raw = file_get_contents($mockFilePath);
        $this->data = json_decode($raw, true) ?? [];
    }

    public function find(string $companyName): ProviderResponse
    {
        $entry = $this->data[$companyName] ?? [];
        return ProviderResponse::fromMockData($entry);
    }
}
