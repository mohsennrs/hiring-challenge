<?php

namespace App\Modules\ContactFinder\DTOs;

class ProviderResponse
{
    public function __construct(
        public readonly ?string $registryName,
        public readonly ?string $registryRole,
        public readonly ?string $registrySourceUrl,

        public readonly ?string $listingName,
        public readonly ?string $listingPhone,
        public readonly ?string $listingSourceUrl,

        public readonly ?string $enrichmentEmail,
        public readonly ?string $enrichmentPhone,
        public readonly ?int    $enrichmentConfidence,
        public readonly ?string $enrichmentSourceUrl,
    ) {}

    public static function fromMockData(array $data): self
    {
        $registry   = $data['registry']   ?? [];
        $listing    = $data['listing']    ?? [];
        $enrichment = $data['enrichment'] ?? [];

        return new self(
            registryName:         $registry['name']        ?? null,
            registryRole:         $registry['role']        ?? null,
            registrySourceUrl:    $registry['source_url']  ?? null,
            listingName:          $listing['name']         ?? null,
            listingPhone:         $listing['phone']        ?? null,
            listingSourceUrl:     $listing['source_url']   ?? null,
            enrichmentEmail:      $enrichment['email']     ?? null,
            enrichmentPhone:      $enrichment['phone']     ?? null,
            enrichmentConfidence: isset($enrichment['provider_confidence'])
                                    ? (int) $enrichment['provider_confidence']
                                    : null,
            enrichmentSourceUrl:  $enrichment['source_url'] ?? null,
        );
    }

    public function hasAnyData(): bool
    {
        return $this->registryName !== null
            || $this->listingName !== null
            || $this->listingPhone !== null
            || $this->enrichmentEmail !== null
            || $this->enrichmentPhone !== null;
    }
}
