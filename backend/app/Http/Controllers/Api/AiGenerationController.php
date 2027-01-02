<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\AuthorizesCampaignAccess;
use App\Http\Controllers\Controller;
use App\Jobs\RetryFailedGenerationJob;
use App\Jobs\StartCampaignAIGenerationJob;
use App\Models\AiGenerationJob;
use App\Models\Campaign;
use App\Services\Ai\AiConfig;
use App\Services\Campaign\AiProgressTracker;
use App\Services\Campaign\CampaignSendingService;
use App\Support\CompanyIdentity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AiGenerationController extends Controller
{
    use AuthorizesCampaignAccess;

    public function show(Request $request, Campaign $campaign, AiProgressTracker $progress, CampaignSendingService $campaigns): JsonResponse
    {
        $this->authorizeCampaign($request, $campaign);
        $job = $this->latestJob($campaign);
        if ($job && in_array($job->status, ['queued', 'running'], true)) {
            $progress->snapshot($job);
            $job->refresh();
        }

        return response()->json([
            'data' => $job,
            'progress' => $job ? $this->progressPayload($job) : null,
            'eligibility' => $this->eligibility($campaign, $campaigns),
            'campaign_status' => $campaign->status,
        ]);
    }

    public function store(Request $request, Campaign $campaign, AiConfig $config, CampaignSendingService $campaigns): JsonResponse
    {
        $this->authorizeCampaign($request, $campaign);
        if (in_array($campaign->status, ['cancelled', 'completed', 'failed', 'queued', 'sending', 'paused'], true)) {
            return response()->json(['message' => 'This campaign can no longer start AI generation.'], 422);
        }

        $validated = $request->validate([
            'research_depth' => ['required', 'in:basic,standard,deep'],
            'tone' => ['required', 'in:professional,friendly,direct,custom'],
            'length' => ['required', 'in:short,medium,detailed'],
            'instructions' => ['nullable', 'string', 'max:4000'],
            'objective' => ['nullable', 'string', 'max:2000'],
            'research_provider' => ['nullable', 'in:deepseek,gemini'],
            'writing_provider' => ['nullable', 'in:deepseek,gemini'],
            'review_provider' => ['nullable', 'in:deepseek,gemini'],
            'model' => ['nullable', 'string', 'max:100'],
        ]);

        foreach (['research_provider', 'writing_provider', 'review_provider'] as $field) {
            if (!empty($validated[$field]) && !$config->providerConfigured($validated[$field])) {
                return response()->json(['message' => 'The selected AI provider is not configured.'], 422);
            }
        }

        if ($config->configuredProviders() === []) {
            return response()->json(['message' => 'Configure a DeepSeek or Gemini API key before generating emails.'], 422);
        }

        $existing = AiGenerationJob::query()
            ->where('campaign_id', $campaign->id)
            ->whereNotIn('status', ['failed', 'cancelled'])
            ->latest('id')
            ->first();
        if ($existing) {
            return response()->json([
                'message' => 'AI generation already exists for this campaign. Retry failed contacts or regenerate individual drafts.',
                'data' => $existing,
            ], 409);
        }

        $eligibility = $this->eligibility($campaign, $campaigns);
        if ($eligibility['eligible_contacts'] === 0) {
            return response()->json(['message' => 'No eligible contacts found for this campaign.'], 422);
        }

        $settings = [
            ...$validated,
            'our_company_name' => $config->get('company_name'),
            'our_company_description' => $config->get('company_description'),
            'products_and_services' => $config->get('products_and_services'),
            'value_proposition' => $config->get('value_proposition'),
            'human_approval_required' => true,
        ];

        $job = AiGenerationJob::create([
            'campaign_id' => $campaign->id,
            'created_by' => $request->user()->id,
            'status' => 'queued',
            'total_contacts' => $eligibility['eligible_contacts'],
            'settings' => $settings,
        ]);

        $campaign->update(['uses_ai_personalization' => true]);
        StartCampaignAIGenerationJob::dispatch($job->id);

        return response()->json([
            'message' => 'AI generation started. Emails are not sent until you approve them.',
            'data' => $job->fresh(),
            'eligibility' => $eligibility,
        ], 202);
    }

    public function retryFailed(Request $request, Campaign $campaign): JsonResponse
    {
        $this->authorizeCampaign($request, $campaign);
        if (in_array($campaign->status, ['cancelled', 'completed', 'failed'], true)) {
            return response()->json(['message' => 'This campaign can no longer retry AI generation.'], 422);
        }

        $job = $this->latestJob($campaign);
        if (!$job) {
            return response()->json(['message' => 'No AI generation job exists for this campaign.'], 404);
        }

        RetryFailedGenerationJob::dispatch($job->id);

        return response()->json([
            'message' => 'Failed contacts were queued for retry. Completed drafts were left unchanged.',
            'data' => $job->fresh(),
        ]);
    }

    private function latestJob(Campaign $campaign): ?AiGenerationJob
    {
        return AiGenerationJob::query()->where('campaign_id', $campaign->id)->latest('id')->first();
    }

    /**
     * @return array<string, int>
     */
    private function progressPayload(AiGenerationJob $job): array
    {
        return [
            'total_contacts' => (int) $job->total_contacts,
            'companies_researched' => (int) $job->total_researched,
            'emails_generated' => (int) $job->total_generated,
            'emails_reviewed' => (int) $job->total_reviewed,
            'drafts_ready' => (int) $job->drafts()->whereIn('status', ['ready', 'needs_revision'])->count(),
            'failed' => (int) $job->total_failed,
            'processing' => (int) $job->drafts()->whereIn('status', ['pending', 'researching', 'generating', 'reviewing'])->count(),
            'approved' => (int) $job->total_approved,
        ];
    }

    /**
     * @return array{total_contacts: int, eligible_contacts: int, missing_company: int, companies: int}
     */
    private function eligibility(Campaign $campaign, CampaignSendingService $campaigns): array
    {
        $total = 0;
        $missing = 0;
        $companies = [];

        $campaigns->resolveEligibleContactsQuery($campaign)
            ->select(['id', 'company', 'website', 'email'])
            ->chunkById(200, function ($contacts) use (&$total, &$missing, &$companies) {
                foreach ($contacts as $contact) {
                    $total++;
                    if (!CompanyIdentity::hasResearchIdentity($contact)) {
                        $missing++;
                        continue;
                    }
                    $companies[CompanyIdentity::cacheKey($contact)] = true;
                }
            });

        return [
            'total_contacts' => $total,
            'eligible_contacts' => $total,
            'missing_company' => $missing,
            'companies' => count($companies),
        ];
    }
}
