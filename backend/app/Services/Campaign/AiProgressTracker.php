<?php

namespace App\Services\Campaign;

use App\Models\AiGenerationJob;
use App\Models\CampaignEmailDraft;

class AiProgressTracker
{
    /**
     * @return array<string, int>
     */
    public function snapshot(AiGenerationJob $job): array
    {
        $counts = CampaignEmailDraft::query()
            ->where('generation_job_id', $job->id)
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $count = fn (string ...$statuses): int => array_sum(array_map(
            fn (string $status) => (int) ($counts[$status] ?? 0),
            $statuses
        ));

        $processing = $count('pending', 'researching', 'generating', 'reviewing');
        $failed = $count('research_failed', 'generation_failed', 'review_failed', 'insufficient_research', 'send_failed');
        $snapshot = [
            'total_contacts' => (int) $counts->sum(),
            'companies_researched' => (int) CampaignEmailDraft::query()
                ->where('generation_job_id', $job->id)
                ->whereNotNull('company_research_id')
                ->distinct()
                ->count('research_key'),
            'emails_generated' => $count('reviewing', 'review_failed', 'ready', 'needs_revision', 'ai_rejected', 'approved', 'rejected', 'skipped', 'queued', 'sent', 'send_failed'),
            'emails_reviewed' => $count('ready', 'needs_revision', 'ai_rejected', 'approved', 'rejected', 'skipped', 'queued', 'sent', 'send_failed'),
            'drafts_ready' => $count('ready', 'needs_revision'),
            'failed' => $failed,
            'processing' => $processing,
            'approved' => $count('approved', 'queued', 'sent'),
        ];

        $status = $job->status;
        if ($status === 'running' && $processing === 0) {
            $status = $failed > 0 ? 'completed_with_errors' : 'completed';
        }

        $job->update([
            'status' => $status,
            'total_contacts' => $snapshot['total_contacts'],
            'total_researched' => $snapshot['companies_researched'],
            'total_generated' => $snapshot['emails_generated'],
            'total_reviewed' => $snapshot['emails_reviewed'],
            'total_approved' => $snapshot['approved'],
            'total_failed' => $snapshot['failed'],
            'completed_at' => in_array($status, ['completed', 'completed_with_errors', 'failed'], true) ? ($job->completed_at ?? now()) : null,
        ]);

        return $snapshot;
    }
}
