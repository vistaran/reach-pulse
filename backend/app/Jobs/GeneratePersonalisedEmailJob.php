<?php

namespace App\Jobs;

use App\Exceptions\AiException;
use App\Models\CampaignEmailDraft;
use App\Services\Campaign\AiProgressTracker;
use App\Services\Email\PersonalisedEmailWriterService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class GeneratePersonalisedEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(public int $draftId, public ?string $feedback = null) {}

    public function handle(PersonalisedEmailWriterService $writer, AiProgressTracker $progress): void
    {
        $draft = CampaignEmailDraft::query()->with('generationJob')->find($this->draftId);
        if (!$draft || $draft->status !== 'generating') {
            return;
        }
        if (in_array($draft->generationJob?->status, ['cancelled', 'failed'], true)) {
            return;
        }

        try {
            $writer->write($draft, $this->feedback ?? $draft->regeneration_feedback);
            $draft->update(['status' => 'reviewing']);
            ReviewGeneratedEmailJob::dispatch($draft->id);
        } catch (AiException $exception) {
            if ($exception->transient && $this->attempts() < $this->tries) {
                $this->release($exception->retryAfter);
                return;
            }
            $status = $exception->kind === 'insufficient' ? 'insufficient_research' : 'generation_failed';
            $draft->update([
                'status' => $status,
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
        if (!$draft || $draft->status !== 'generating') {
            return;
        }

        $draft->update([
            'status' => 'generation_failed',
            'error_message' => mb_substr($exception?->getMessage() ?? 'Email generation failed.', 0, 500),
        ]);

        if ($draft->generationJob) {
            app(AiProgressTracker::class)->snapshot($draft->generationJob);
        }
    }
}
