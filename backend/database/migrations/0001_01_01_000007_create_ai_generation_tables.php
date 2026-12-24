<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_settings', function (Blueprint $table) {
            $table->id();
            $table->string('default_provider')->default('deepseek');
            $table->string('research_provider')->default('deepseek');
            $table->string('writing_provider')->default('deepseek');
            $table->string('review_provider')->default('deepseek');
            $table->string('fallback_provider')->nullable();
            $table->string('deepseek_model')->nullable();
            $table->string('gemini_model')->nullable();
            $table->text('deepseek_api_key')->nullable();
            $table->text('gemini_api_key')->nullable();
            $table->string('firecrawl_base_url')->nullable();
            $table->text('firecrawl_api_key')->nullable();
            $table->string('searxng_base_url')->nullable();
            $table->unsignedSmallInteger('max_search_queries')->default(3);
            $table->unsignedSmallInteger('max_pages')->default(6);
            $table->unsignedTinyInteger('max_crawl_depth')->default(2);
            $table->unsignedInteger('max_content_chars')->default(12000);
            $table->unsignedTinyInteger('max_retries')->default(2);
            $table->unsignedSmallInteger('max_concurrent_jobs')->default(3);
            $table->unsignedInteger('max_tokens')->default(120000);
            $table->unsignedSmallInteger('cache_hours')->default(168);
            $table->decimal('cost_limit_usd', 10, 4)->default(25);
            $table->unsignedSmallInteger('requests_per_minute')->default(30);
            $table->string('company_name')->nullable();
            $table->text('company_description')->nullable();
            $table->text('products_and_services')->nullable();
            $table->text('value_proposition')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_generation_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->string('status')->default('queued')->index();
            $table->unsignedInteger('total_contacts')->default(0);
            $table->unsignedInteger('total_researched')->default(0);
            $table->unsignedInteger('total_generated')->default(0);
            $table->unsignedInteger('total_reviewed')->default(0);
            $table->unsignedInteger('total_approved')->default(0);
            $table->unsignedInteger('total_failed')->default(0);
            $table->json('settings')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['campaign_id', 'status']);
        });

        Schema::create('company_research', function (Blueprint $table) {
            $table->id();
            $table->string('company_name')->nullable();
            $table->string('normalized_domain')->index();
            $table->string('website')->nullable();
            $table->string('industry')->nullable();
            $table->json('research_data')->nullable();
            $table->json('source_urls')->nullable();
            $table->string('confidence')->nullable();
            $table->string('research_status')->index();
            $table->text('error_message')->nullable();
            $table->timestamp('researched_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('campaign_email_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained()->cascadeOnDelete();
            $table->foreignId('company_research_id')->nullable()->constrained('company_research')->nullOnDelete();
            $table->foreignId('generation_job_id')->nullable()->constrained('ai_generation_jobs')->nullOnDelete();
            $table->string('research_key')->nullable()->index();
            $table->string('subject')->nullable();
            $table->longText('email_body')->nullable();
            $table->text('personalisation_summary')->nullable();
            $table->json('facts_used')->nullable();
            $table->json('source_urls')->nullable();
            $table->json('quality_review')->nullable();
            $table->unsignedTinyInteger('quality_score')->nullable();
            $table->json('versions')->nullable();
            $table->text('regeneration_feedback')->nullable();
            $table->string('provider')->nullable();
            $table->string('model')->nullable();
            $table->string('prompt_version')->nullable();
            $table->string('confidence')->nullable();
            $table->string('status')->default('pending')->index();
            $table->text('error_message')->nullable();
            $table->boolean('human_edited')->default(false);
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['campaign_id', 'contact_id']);
            $table->index(['campaign_id', 'status']);
            $table->index(['generation_job_id', 'status']);
        });

        Schema::create('ai_generation_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('generation_job_id')->nullable()->constrained('ai_generation_jobs')->nullOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider');
            $table->string('model')->nullable();
            $table->string('operation');
            $table->string('prompt_version')->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->decimal('cost', 12, 6)->default(0);
            $table->string('status');
            $table->text('error_message')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['generation_job_id', 'operation']);
        });

        Schema::table('campaigns', function (Blueprint $table) {
            $table->boolean('uses_ai_personalization')->default(false)->after('idempotency_key');
        });

        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->string('subject_override')->nullable()->after('email');
            $table->longText('html_override')->nullable()->after('subject_override');
            $table->foreignId('ai_draft_id')->nullable()->after('html_override')->constrained('campaign_email_drafts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ai_draft_id');
            $table->dropColumn(['subject_override', 'html_override']);
        });

        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropColumn('uses_ai_personalization');
        });

        Schema::dropIfExists('ai_generation_logs');
        Schema::dropIfExists('campaign_email_drafts');
        Schema::dropIfExists('company_research');
        Schema::dropIfExists('ai_generation_jobs');
        Schema::dropIfExists('ai_settings');
    }
};
