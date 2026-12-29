<?php

namespace App\Jobs;

use App\Exceptions\AiException;
use App\Models\CampaignEmailDraft;
use App\Services\Campaign\AiProgressTracker;
use App\Services\Email\EmailQualityReviewService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class ReviewGeneratedEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(public int $draftId) {}

    public function handle(EmailQualityReviewService $reviewer, AiProgressTracker $progress): void
    {
        $draft = CampaignEmailDraft::query()->with('generationJob')->find($this->draftId);
        if (!$draft || $draft->status !== 'reviewing') {
            return;
        }
        if (in_array($draft->generationJob?->status, ['cancelled', 'failed'], true)) {
            return;
        }

        try {
            $reviewer->review($draft);
        } catch (AiException $exception) {
            if ($exception->transient && $this->attempts() < $this->tries) {
                $this->release($exception->retryAfter);
                return;
            }
            $draft->update([
                'status' => 'review_failed',
                'error_message' => mb_substr($exception->getMessage(), 0, 500),
            ]);
        }

        if ($draft->generationJob) {
            $progress->snapshot($draft->generationJob);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $draft = CampaignEmailDraft::query()->with('generationJob')->find($this->draftId);
        if ($draft && $draft->status === 'reviewing') {
            $draft->update([
                'status' => 'review_failed',
                'error_message' => mb_substr($exception?->getMessage() ?? 'Quality review failed.', 0, 500),
            ]);
        }

        if ($draft?->generationJob) {
            app(AiProgressTracker::class)->snapshot($draft->generationJob);
        }
    }
}
