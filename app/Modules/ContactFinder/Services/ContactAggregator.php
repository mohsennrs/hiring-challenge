<?php

namespace App\Modules\ContactFinder\Services;

use App\Modules\ContactFinder\DTOs\ContactResult;
use App\Modules\ContactFinder\DTOs\ProviderResponse;

/**
 * Core aggregation logic.
 *
 * Scoring rubric (from PLAN.md, threshold calibrated to clarifications):
 *   Registry name present                          +30
 *   Registry role is a direct decision-maker       +10
 *   Listing name agrees with registry              +20
 *   Enrichment name agrees with registry/listing   +10
 *   Enrichment provider_confidence >= 70           +15
 *   Enrichment provider_confidence 50-69           +5
 *   Generic inbox email (info@, office@, …)        -10
 *   Conflicting names across sources               -20
 *   Registry role is "Registered Agent"            -10
 *
 * Threshold (from CLARIFICATIONS.md): 70
 * Below threshold → contact fields empty, needs_human_review = true.
 */
class ContactAggregator
{
    public const CONFIDENCE_THRESHOLD = 70;

    /** Roles that indicate a real business operator */
    private const DECISION_MAKER_ROLES = [
        'ap manager', 'accounts payable', 'accounts payable manager',
        'owner', 'founder', 'co-founder',
        'cfo', 'chief financial officer', 'finance lead', 'finance manager',
        'president', 'director', 'managing director',
        'office manager', 'manager',
    ];

    private const GENERIC_EMAIL_PREFIXES = [
        'info', 'office', 'sales', 'contact', 'hello', 'support',
        'admin', 'billing', 'accounts', 'reception', 'enquiries',
    ];

    public function __construct(private readonly NameNormaliser $nameNormaliser) {}

    public function aggregate(string $companyName, ProviderResponse $response): ContactResult
    {
        if (!$response->hasAnyData()) {
            return $this->cannotVerify($companyName, 'no_sources_found');
        }

        $score   = 0;
        $sources = [];
        $reasons = [];

        // ── Registry ──────────────────────────────────────────────────────────
        $resolvedName = null;
        $resolvedRole = null;

        if ($response->registryName !== null) {
            $score += 30;
            $sources[] = $response->registrySourceUrl;
            $resolvedName = $response->registryName;
            $resolvedRole = $response->registryRole;

            $roleKey = mb_strtolower($response->registryRole ?? '');

            if ($roleKey === 'registered agent') {
                $score -= 10;
                $reasons[] = 'registry_registered_agent';
            } elseif ($this->isDirectDecisionMaker($roleKey)) {
                $score += 10;
            }
        }

        // ── Listing ───────────────────────────────────────────────────────────
        $listingNameAgreement = false;

        if ($response->listingSourceUrl !== null) {
            $sources[] = $response->listingSourceUrl;
        }

        if ($response->listingName !== null) {
            if ($resolvedName !== null) {
                if ($this->nameNormaliser->isSamePerson($resolvedName, $response->listingName)) {
                    $score += 20;
                    $listingNameAgreement = true;
                } else {
                    // Conflicting names
                    $score -= 20;
                    $reasons[] = 'conflicting_names';
                }
            } else {
                // Listing is the only name source
                $resolvedName = $response->listingName;
                // Extract clean name from informal strings like "Jeff (manager)"
                $resolvedName = $this->extractCleanName($resolvedName);
                $resolvedRole = $resolvedRole ?? 'Unknown';
            }
        }

        // ── Enrichment ────────────────────────────────────────────────────────
        $enrichmentContact = null;

        if ($response->enrichmentSourceUrl !== null) {
            $sources[] = $response->enrichmentSourceUrl;

            // Name agreement bonus
            $enrichmentName = $this->deriveEnrichmentName($response->enrichmentEmail);
            if ($resolvedName !== null && $enrichmentName !== null) {
                if ($this->nameNormaliser->isSamePerson($resolvedName, $enrichmentName)) {
                    $score += 10;
                }
            }

            // Provider confidence bonus
            $pc = $response->enrichmentConfidence ?? 0;
            if ($pc >= 70) {
                $score += 15;
            } elseif ($pc >= 50) {
                $score += 5;
            }

            // Pick the best contact channel from enrichment
            $enrichmentContact = $response->enrichmentEmail ?? $response->enrichmentPhone;

            // Generic inbox penalty
            if ($response->enrichmentEmail !== null && $this->isGenericEmail($response->enrichmentEmail)) {
                $score -= 10;
                $reasons[] = 'generic_inbox';
                if ($resolvedRole === null || $resolvedRole === 'Unknown') {
                    $resolvedRole = 'Unknown (generic inbox)';
                }
            }
        }

        // ── Pick best contact channel ─────────────────────────────────────────
        $contactChannel = $enrichmentContact
            ?? $response->listingPhone
            ?? null;

        // ── Listing-phone-only case (no name at all) ──────────────────────────
        if ($contactChannel === $response->listingPhone && $resolvedName === null) {
            $reasons[] = 'listing_phone_no_name';
            $score = min($score, 40); // cap low — cannot identify person
        }

        $score = max(0, min(100, $score));
        $sourceString = implode(', ', array_unique(array_filter($sources)));

        // ── Apply threshold (from CLARIFICATIONS.md: 70) ─────────────────────
        if ($score < self::CONFIDENCE_THRESHOLD) {
            $reasons[] = empty($reasons) ? 'below_confidence_threshold' : 'below_confidence_threshold';
            return new ContactResult(
                companyName:         $companyName,
                contactName:         $resolvedName ?? '',
                contactRole:         $resolvedRole ?? '',
                contactEmailOrPhone: '',
                confidenceScore:     $score,
                source:              $sourceString,
                needsHumanReview:    true,
                reason:              implode('; ', array_unique($reasons)) ?: 'below_confidence_threshold',
            );
        }

        return new ContactResult(
            companyName:         $companyName,
            contactName:         $resolvedName ?? '',
            contactRole:         $resolvedRole ?? '',
            contactEmailOrPhone: $contactChannel ?? '',
            confidenceScore:     $score,
            source:              $sourceString,
            needsHumanReview:    false,
            reason:              implode('; ', array_unique($reasons)),
        );
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function cannotVerify(string $companyName, string $reason): ContactResult
    {
        return new ContactResult(
            companyName:         $companyName,
            contactName:         '',
            contactRole:         '',
            contactEmailOrPhone: '',
            confidenceScore:     0,
            source:              '',
            needsHumanReview:    true,
            reason:              $reason,
        );
    }

    private function isDirectDecisionMaker(string $role): bool
    {
        $role = mb_strtolower($role);
        foreach (self::DECISION_MAKER_ROLES as $dm) {
            if (str_contains($role, $dm)) {
                return true;
            }
        }
        return false;
    }

    private function isGenericEmail(string $email): bool
    {
        $local = mb_strtolower(explode('@', $email)[0] ?? '');
        return in_array($local, self::GENERIC_EMAIL_PREFIXES, true);
    }

    /**
     * Attempts to infer a first name from an enrichment email local-part.
     * e.g. "d.ortega@..." → null (too ambiguous), "karen@..." → "karen"
     * Only used for name-agreement check, not surfaced in output.
     */
    private function deriveEnrichmentName(? string $email): ?string
    {
        if ($email === null) {
            return null;
        }
        $local = explode('@', $email)[0];
        // If it looks like a generic prefix, skip
        if ($this->isGenericEmail($email)) {
            return null;
        }
        // "first.last" → try to derive last name
        if (str_contains($local, '.')) {
            $parts = explode('.', $local);
            return implode(' ', $parts); // "d ortega" — normaliser handles initials
        }
        return $local;
    }

    /**
     * Strips parenthetical role hints from listing names.
     * "Jeff (manager)" → "Jeff"
     */
    private function extractCleanName(string $name): string
    {
        return trim(preg_replace('/\s*\(.*?\)/', '', $name));
    }
}
