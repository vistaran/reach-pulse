<?php

namespace App\Jobs;

use App\Exceptions\AiException;
use App\Models\AiGenerationJob;
use App\Models\CampaignEmailDraft;
use App\Services\Campaign\AiProgressTracker;
use App\Services\Research\CompanyResearchService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class ResearchCompanyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 180;

    public function __construct(
        public int $generationJobId,
        public string $researchKey,
        public bool $force = false
    ) {}

    public function handle(CompanyResearchService $research, AiProgressTracker $progress): void
    {
        $job = AiGenerationJob::query()->find($this->generationJobId);
        if (!$job || in_array($job->status, ['cancelled', 'failed'], true)) {
            return;
        }

        $drafts = CampaignEmailDraft::query()
            ->with('contact')
            ->where('generation_job_id', $job->id)
            ->where('research_key', $this->researchKey)
            ->whereIn('status', $this->force
                ? ['pending', 'researching', 'research_failed', 'insufficient_research']
                : ['pending', 'researching'])
            ->get()
            ->filter(fn (CampaignEmailDraft $draft) => $draft->contact !== null);

        if ($drafts->isEmpty()) {
            $progress->snapshot($job);
            return;
        }

        CampaignEmailDraft::query()->whereIn('id', $drafts->pluck('id'))->update([
            'status' => 'researching',
            'error_message' => null,
        ]);

        try {
            $record = $research->research($drafts->first()->contact, $job, $this->force);
        } catch (AiException $exception) {
            if ($exception->transient && $this->attempts() < $this->tries) {
                $this->release($exception->retryAfter);
                return;
            }
            $this->mark($drafts->pluck('id')->all(), 'research_failed', $exception->getMessage());
            $progress->snapshot($job);
            return;
        } catch (LockTimeoutException) {
            $this->release(15);
            return;
        }

        $failedStatus = $record->research_status === 'completed' ? null : ($record->research_status === 'insufficient' ? 'insufficient_research' : 'research_failed');
        if ($failedStatus) {
            CampaignEmailDraft::query()->whereIn('id', $drafts->pluck('id'))->update([
                'company_research_id' => $record->id,
                'status' => $failedStatus,
                'source_urls' => $record->source_urls,
                'error_message' => $record->error_message,
            ]);
            $progress->snapshot($job);
            return;
        }

        foreach ($drafts as $draft) {
            $draft->update([
                'company_research_id' => $record->id,
                'source_urls' => $record->source_urls,
                'status' => 'generating',
                'error_message' => null,
            ]);
            GeneratePersonalisedEmailJob::dispatch($draft->id);
        }

        $progress->snapshot($job);
    }

    /**
     * @param  array<int, int>  $ids
     */
    private function mark(array $ids, string $status, string $message): void
    {
        CampaignEmailDraft::query()->whereIn('id', $ids)->update([
            'status' => $status,
            'error_message' => mb_substr($message, 0, 500),
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        CampaignEmailDraft::query()
            ->where('generation_job_id', $this->generationJobId)
            ->where('research_key', $this->researchKey)
            ->whereIn('status', ['pending', 'researching'])
            ->update([
                'status' => 'research_failed',
                'error_message' => mb_substr($exception?->getMessage() ?? 'Research failed.', 0, 500),
            ]);

        $job = AiGenerationJob::query()->find($this->generationJobId);
        if ($job) {
            app(AiProgressTracker::class)->snapshot($job);
        }
    }
}
