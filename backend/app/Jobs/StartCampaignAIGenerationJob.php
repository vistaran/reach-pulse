<?php

namespace App\Jobs;

use App\Models\AiGenerationJob;
use App\Models\CampaignEmailDraft;
use App\Services\Campaign\AiProgressTracker;
use App\Services\Campaign\CampaignSendingService;
use App\Support\CompanyIdentity;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class StartCampaignAIGenerationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 180;

    public function __construct(public int $generationJobId) {}

    public function handle(CampaignSendingService $campaigns, AiProgressTracker $progress): void
    {
        $job = AiGenerationJob::with('campaign')->find($this->generationJobId);
        if (!$job || !$job->campaign || in_array($job->status, ['cancelled', 'failed'], true)) {
            return;
        }
        if (in_array($job->campaign->status, ['cancelled', 'completed', 'failed'], true)) {
            $job->update(['status' => 'cancelled', 'completed_at' => now()]);

            return;
        }

        $job->update(['status' => 'running', 'started_at' => $job->started_at ?? now()]);
        $keys = [];

        $campaigns->resolveEligibleContactsQuery($job->campaign)
            ->select(['id', 'company', 'website', 'email'])
            ->chunkById(200, function ($contacts) use ($job, &$keys) {
                foreach ($contacts as $contact) {
                    $researchKey = CompanyIdentity::cacheKey($contact);
                    $identity = CompanyIdentity::hasResearchIdentity($contact);
                    $draft = CampaignEmailDraft::query()->firstOrCreate(
                        ['campaign_id' => $job->campaign_id, 'contact_id' => $contact->id],
                        [
                            'generation_job_id' => $job->id,
                            'research_key' => $researchKey,
                            'status' => $identity ? 'pending' : 'insufficient_research',
                            'error_message' => $identity ? null : 'This contact has no company name, website, or company email domain.',
                        ]
                    );

                    if (!$draft->wasRecentlyCreated || !$identity) {
                        continue;
                    }

                    $keys[$researchKey] = true;
                }
            });

        foreach (array_keys($keys) as $key) {
            ResearchCompanyJob::dispatch($job->id, $key);
        }

        $progress->snapshot($job->fresh());
    }

    public function failed(?Throwable $exception): void
    {
        AiGenerationJob::query()->whereKey($this->generationJobId)->update([
            'status' => 'failed',
            'completed_at' => now(),
        ]);
    }
}
