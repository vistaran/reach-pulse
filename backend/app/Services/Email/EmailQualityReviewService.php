<?php

namespace App\Services\Email;

use App\Models\CampaignEmailDraft;
use App\Services\Ai\AIProviderManager;
use App\Services\Ai\PromptVersions;
use App\Support\HtmlSanitizer;

class EmailQualityReviewService
{
    public function __construct(
        private readonly AIProviderManager $ai,
        private readonly HtmlSanitizer $sanitizer
    ) {}

    public function review(CampaignEmailDraft $draft): CampaignEmailDraft
    {
        $draft->loadMissing(['contact', 'companyResearch', 'generationJob']);
        $job = $draft->generationJob;
        $research = $draft->companyResearch?->research_data ?? [];
        $allowed = ['first_name', 'last_name', 'email', 'company', 'job_title', 'website', 'unsubscribe_url'];
        foreach (array_keys((array) $draft->contact?->custom_fields) as $key) {
            if (is_string($key) && preg_match('/^[a-zA-Z0-9_]+$/', $key)) {
                $allowed[] = $key;
            }
        }

        $unknown = $this->sanitizer->unknownMergeTokens(($draft->subject ?? '') . ' ' . ($draft->email_body ?? ''), $allowed);
        $result = $this->ai->complete(
            role: 'review',
            system: $this->system(),
            user: $this->user($draft, $research),
            promptVersion: PromptVersions::REVIEW,
            generationJobId: $job?->id,
            campaignId: $draft->campaign_id,
            contactId: $draft->contact_id,
            providerOverride: is_string($job?->settings['review_provider'] ?? null) ? $job->settings['review_provider'] : null
        );

        $parsed = $result['data'];
        $status = (string) ($parsed['status'] ?? 'needs_revision');
        if (!in_array($status, ['approved', 'needs_revision', 'rejected'], true)) {
            $status = 'needs_revision';
        }
        if ($unknown !== []) {
            $status = $status === 'rejected' ? 'rejected' : 'needs_revision';
        }
        if (($research['research_status'] ?? '') !== 'completed') {
            $status = 'rejected';
        }

        $score = $this->clamp($parsed['score'] ?? 0);
        $review = [
            'status' => $status,
            'score' => $score,
            'accuracy_score' => $this->clamp($parsed['accuracy_score'] ?? 0),
            'personalisation_score' => $this->clamp($parsed['personalisation_score'] ?? 0),
            'readability_score' => $this->clamp($parsed['readability_score'] ?? 0),
            'issues' => $this->strings($parsed['issues'] ?? []),
            'suggestions' => $this->strings($parsed['suggestions'] ?? []),
            'review_summary' => mb_substr(trim((string) ($parsed['review_summary'] ?? '')), 0, 1000),
            'provider' => $result['provider'],
            'model' => $result['model'],
            'prompt_version' => PromptVersions::REVIEW,
        ];
        if ($unknown !== []) {
            $review['issues'][] = 'Broken or unknown merge fields: ' . implode(', ', $unknown);
        }

        $draftStatus = match ($status) {
            'approved' => 'ready',
            'rejected' => 'ai_rejected',
            default => 'needs_revision',
        };

        $draft->fill([
            'quality_review' => $review,
            'quality_score' => $score,
            'status' => $draftStatus,
            'error_message' => null,
        ]);
        $draft->save();

        return $draft;
    }

    private function clamp(mixed $value): int
    {
        return max(0, min(100, (int) $value));
    }

    /**
     * @param  array<int, mixed>  $values
     * @return array<int, string>
     */
    private function strings(array $values): array
    {
        $items = [];
        foreach ($values as $value) {
            if (is_string($value) && trim($value) !== '') {
                $items[] = mb_substr(trim($value), 0, 300);
            }
        }

        return array_slice($items, 0, 8);
    }

    /**
     * @param  array<string, mixed>  $research
     */
    private function user(CampaignEmailDraft $draft, array $research): string
    {
        $settings = $draft->generationJob?->settings ?? [];
        $payload = [
            'contact' => [
                'first_name' => $draft->contact?->first_name,
                'job_title' => $draft->contact?->job_title,
                'company' => $draft->contact?->company,
            ],
            'campaign_instructions' => $settings['instructions'] ?? '',
            'tone' => $settings['tone'] ?? 'professional',
            'verified_observations' => $research['verified_observations'] ?? [],
            'subject' => $draft->subject,
            'email_body' => $draft->email_body,
            'facts_used' => $draft->facts_used ?? [],
        ];

        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '{}';
    }

    private function system(): string
    {
        return <<<'PROMPT'
You review a sales email against supplied research. Return a single JSON object.
An approved review does not approve the email for sending. A person must still approve it.
Reject factual claims about the company that are not present in verified_observations.
Flag generic writing, broken merge fields, unsafe HTML, the wrong name, and a pushy tone.
status must be approved, needs_revision, or rejected.
JSON keys: status, score, accuracy_score, personalisation_score, readability_score, issues, suggestions, review_summary.
Scores are integers from 0 to 100. issues and suggestions are arrays of short strings.
PROMPT;
    }
}
