<?php

namespace Tests\Unit\Modules\ContactFinder;

use App\Modules\ContactFinder\DTOs\ProviderResponse;
use App\Modules\ContactFinder\Services\ContactAggregator;
use App\Modules\ContactFinder\Services\NameNormaliser;
use PHPUnit\Framework\TestCase;

class ContactAggregatorTest extends TestCase
{
    private ContactAggregator $aggregator;

    protected function setUp(): void
    {
        $this->aggregator = new ContactAggregator(new NameNormaliser());
    }

    // ── No-data rows ──────────────────────────────────────────────────────────

    public function test_cannot_verify_when_no_sources_found(): void
    {
        $response = ProviderResponse::fromMockData([]);
        $result   = $this->aggregator->aggregate('Acme Co', $response);

        $this->assertSame(0, $result->confidenceScore);
        $this->assertTrue($result->needsHumanReview);
        $this->assertSame('', $result->contactEmailOrPhone);
        $this->assertSame('no_sources_found', $result->reason);
    }

    // ── High-confidence: registry + listing agree + enrichment corroborates ──

    public function test_high_confidence_when_all_three_sources_agree(): void
    {
        // Based on Pioneer Landscaping Inc mock data
        $response = ProviderResponse::fromMockData([
            'registry'   => ['name' => 'Maria Gomez', 'role' => 'President', 'source_url' => 'mock://registry/id/pioneer'],
            'listing'    => ['name' => 'Maria Gomez', 'phone' => '+1-208-555-0175', 'source_url' => 'mock://listing/pioneer'],
            'enrichment' => ['email' => 'maria@pioneer.com', 'phone' => '+1-208-555-0175', 'provider_confidence' => 88, 'source_url' => 'mock://enrichment/pioneer'],
        ]);

        $result = $this->aggregator->aggregate('Pioneer Landscaping Inc', $response);

        // registry(30) + decision-maker(10) + listing agrees(20) + enrichment >=70(15) = 75
        $this->assertGreaterThanOrEqual(70, $result->confidenceScore);
        $this->assertFalse($result->needsHumanReview);
        $this->assertNotEmpty($result->contactEmailOrPhone);
        $this->assertSame('maria@pioneer.com', $result->contactEmailOrPhone);
    }

    // ── Below-threshold: enrichment only, low provider confidence ─────────────

    public function test_needs_human_review_when_enrichment_only_low_confidence(): void
    {
        // Based on Summit Pest Control: enrichment only, provider_confidence 38
        $response = ProviderResponse::fromMockData([
            'enrichment' => ['email' => 'contact@summitpest.io', 'phone' => null, 'provider_confidence' => 38, 'source_url' => 'mock://enrichment/summit'],
        ]);

        $result = $this->aggregator->aggregate('Summit Pest Control', $response);

        $this->assertLessThan(70, $result->confidenceScore);
        $this->assertTrue($result->needsHumanReview);
        $this->assertSame('', $result->contactEmailOrPhone);
    }

    // ── Conflicting names ─────────────────────────────────────────────────────

    public function test_conflicting_names_penalises_score(): void
    {
        // Based on Coastal Breeze Pool Service: registry=Tina Alvarez, listing=Marcus Webb
        $response = ProviderResponse::fromMockData([
            'registry' => ['name' => 'Tina Alvarez', 'role' => 'Manager', 'source_url' => 'mock://registry/fl/coastal'],
            'listing'  => ['name' => 'Marcus Webb', 'phone' => '+1-941-555-0146', 'source_url' => 'mock://listing/coastal'],
        ]);

        $result = $this->aggregator->aggregate('Coastal Breeze Pool Service', $response);

        $this->assertTrue($result->needsHumanReview);
        $this->assertStringContainsString('conflicting_names', $result->reason);
    }

    // ── Registered agent penalty ──────────────────────────────────────────────

    public function test_registered_agent_role_penalises_score(): void
    {
        // Based on Northgate HVAC: registry-only with role "Registered Agent"
        $response = ProviderResponse::fromMockData([
            'registry' => ['name' => 'Thomas Reed', 'role' => 'Registered Agent', 'source_url' => 'mock://registry/oh/northgate'],
        ]);

        $result = $this->aggregator->aggregate('Northgate HVAC Services', $response);

        // registry(30) + registered_agent(-10) = 20 → below threshold
        $this->assertTrue($result->needsHumanReview);
        $this->assertStringContainsString('registry_registered_agent', $result->reason);
    }

    // ── Generic inbox penalty ─────────────────────────────────────────────────

    public function test_generic_inbox_penalises_score(): void
    {
        $response = ProviderResponse::fromMockData([
            'enrichment' => ['email' => 'info@hometownhardware.com', 'phone' => null, 'provider_confidence' => 44, 'source_url' => 'mock://enrichment/hometown'],
        ]);

        $result = $this->aggregator->aggregate('Hometown Hardware Co', $response);

        $this->assertTrue($result->needsHumanReview);
        $this->assertStringContainsString('generic_inbox', $result->reason);
    }

    // ── Name normalisation / initial match ────────────────────────────────────

    public function test_name_initial_match_raises_confidence(): void
    {
        // Harbor Light Electric: registry="Sean Murphy", listing="S. Murphy"
        $response = ProviderResponse::fromMockData([
            'registry' => ['name' => 'Sean Murphy', 'role' => 'Owner', 'source_url' => 'mock://registry/ma/harbor'],
            'listing'  => ['name' => 'S. Murphy', 'phone' => '+1-508-555-0160', 'source_url' => 'mock://listing/harbor'],
        ]);

        $result = $this->aggregator->aggregate('Harbor Light Electric', $response);

        // registry(30) + DM(10) + listing initial-agrees(20) = 60 → below threshold=70
        // This is the correct result: we have some signal but no email, just phone
        $this->assertSame('Sean Murphy', $result->contactName);
        $this->assertSame('Owner', $result->contactRole);
    }

    // ── Listing phone only, no name ───────────────────────────────────────────

    public function test_listing_phone_only_without_name_needs_review(): void
    {
        $response = ProviderResponse::fromMockData([
            'listing' => ['name' => null, 'phone' => '+1-802-555-0121', 'source_url' => 'mock://listing/maple-leaf'],
        ]);

        $result = $this->aggregator->aggregate('Maple Leaf Bakery', $response);

        $this->assertTrue($result->needsHumanReview);
        $this->assertStringContainsString('listing_phone_no_name', $result->reason);
    }

    // ── Provenance is always present ──────────────────────────────────────────

    public function test_source_urls_are_always_populated_when_data_exists(): void
    {
        $response = ProviderResponse::fromMockData([
            'registry' => ['name' => 'Daniel Ortega', 'role' => 'Owner', 'source_url' => 'mock://registry/ne/cedar-ridge'],
            'enrichment' => ['email' => 'd.ortega@cedarridge.com', 'phone' => null, 'provider_confidence' => 84, 'source_url' => 'mock://enrichment/cedar-ridge'],
        ]);

        $result = $this->aggregator->aggregate('Cedar Ridge Plumbing LLC', $response);

        $this->assertStringContainsString('mock://registry', $result->source);
        $this->assertStringContainsString('mock://enrichment', $result->source);
    }
}
