<?php

namespace App\Modules\ContactFinder\DTOs;

class ContactResult
{
    public function __construct(
        public readonly string $companyName,
        public readonly string $contactName,
        public readonly string $contactRole,
        public readonly string $contactEmailOrPhone,
        public readonly int    $confidenceScore,
        public readonly string $source,
        public readonly bool   $needsHumanReview,
        public readonly string $reason,
    ) {}

    public function toArray(): array
    {
        return [
            'company_name'           => $this->companyName,
            'contact_name'           => $this->contactName,
            'contact_role'           => $this->contactRole,
            'contact_email_or_phone' => $this->contactEmailOrPhone,
            'confidence_score'       => $this->confidenceScore,
            'source'                 => $this->source,
            'needs_human_review'     => $this->needsHumanReview ? 'true' : 'false',
            'reason'                 => $this->reason,
        ];
    }
}
