<?php

namespace App\Jobs;

use App\Models\AiGenerationJob;
use App\Models\CampaignEmailDraft;
use App\Models\CompanyResearch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class RetryFailedGenerationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public int $generationJobId) {}

    public function handle(): void
    {
        $job = AiGenerationJob::query()->find($this->generationJobId);
        if (!$job) {
            return;
        }

        $job->update(['status' => 'running', 'completed_at' => null]);
        $researchKeys = [];

        CampaignEmailDraft::query()
            ->where('generation_job_id', $job->id)
            ->whereIn('status', ['research_failed', 'insufficient_research', 'generation_failed', 'review_failed'])
            ->orderBy('id')
            ->chunkById(100, function ($drafts) use (&$researchKeys) {
                foreach ($drafts as $draft) {
                    if (in_array($draft->status, ['research_failed', 'insufficient_research'], true)) {
                        $draft->update(['status' => 'pending', 'error_message' => null]);
                        $researchKeys[$draft->research_key] = true;
                        continue;
                    }

                    if ($draft->status === 'review_failed' && trim((string) $draft->email_body) !== '') {
                        $draft->update(['status' => 'reviewing', 'error_message' => null]);
                        ReviewGeneratedEmailJob::dispatch($draft->id);
                        continue;
                    }

                    $research = $draft->company_research_id
                        ? CompanyResearch::query()->find($draft->company_research_id)
                        : null;
                    if ($research && $research->research_status === 'completed') {
                        $draft->update(['status' => 'generating', 'error_message' => null]);
                        GeneratePersonalisedEmailJob::dispatch($draft->id);
                        continue;
                    }

                    $draft->update(['status' => 'pending', 'error_message' => null]);
                    $researchKeys[$draft->research_key] = true;
                }
            });

        foreach (array_keys($researchKeys) as $key) {
            if (is_string($key) && $key !== '') {
                ResearchCompanyJob::dispatch($job->id, $key, true);
            }
        }
    }
}
