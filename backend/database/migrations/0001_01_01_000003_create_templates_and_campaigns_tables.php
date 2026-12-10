<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->string('name');
            $table->string('category')->default('general');
            $table->string('subject')->nullable();
            $table->longText('html_content');
            $table->longText('plain_text_content')->nullable();
            $table->longText('design_json')->nullable(); // GrapesJS JSON
            $table->boolean('is_draft')->default(false);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['owner_id', 'category']);
        });

        Schema::create('campaigns', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sender_identity_id')->constrained()->restrictOnDelete();
            $table->foreignId('email_template_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->enum('type', ['marketing', 'outreach', 'transactional'])->default('outreach');
            $table->string('subject');
            $table->string('preview_text')->nullable();
            $table->string('reply_to_email')->nullable();
            $table->longText('html_content');
            $table->longText('plain_text_content')->nullable();
            $table->json('target_group_ids')->nullable();
            $table->json('target_segment_ids')->nullable();
            $table->json('exclude_group_ids')->nullable();
            $table->enum('status', [
                'draft',
                'pending_approval',
                'scheduled',
                'queued',
                'sending',
                'paused',
                'completed',
                'failed',
                'cancelled',
            ])->default('draft');
            $table->string('pause_reason')->nullable();
            $table->integer('batch_size')->default(50);
            $table->integer('send_rate_per_second')->default(5);
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();

            // Aggregated counters for fast analytics
            $table->unsignedInteger('total_recipients')->default(0);
            $table->unsignedInteger('attempted_count')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->unsignedInteger('delivered_count')->default(0);
            $table->unsignedInteger('hard_bounce_count')->default(0);
            $table->unsignedInteger('soft_bounce_count')->default(0);
            $table->unsignedInteger('complaint_count')->default(0);
            $table->unsignedInteger('reject_count')->default(0);
            $table->unsignedInteger('delay_count')->default(0);
            $table->unsignedInteger('open_count')->default(0);
            $table->unsignedInteger('unique_open_count')->default(0);
            $table->unsignedInteger('click_count')->default(0);
            $table->unsignedInteger('unique_click_count')->default(0);
            $table->unsignedInteger('unsubscribe_count')->default(0);

            $table->string('idempotency_key')->nullable()->unique();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['user_id', 'status']);
            $table->index(['status', 'scheduled_at']);
        });

        Schema::create('campaign_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained()->cascadeOnDelete();
            $table->string('email');
            $table->string('ses_message_id')->nullable()->index();
            $table->string('tracking_token', 64)->unique();
            $table->enum('status', [
                'pending',
                'queued',
                'sent',
                'delivered',
                'bounced',
                'complained',
                'rejected',
                'failed',
                'skipped',
            ])->default('pending');
            $table->string('bounce_type')->nullable(); // Permanent, Transient
            $table->text('bounce_reason')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('clicked_at')->nullable();
            $table->timestamp('unsubscribed_at')->nullable();
            $table->unsignedInteger('open_count')->default(0);
            $table->unsignedInteger('click_count')->default(0);
            $table->timestamps();

            $table->unique(['campaign_id', 'contact_id']);
            $table->index(['campaign_id', 'status']);
        });

        Schema::create('campaign_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $table->foreignId('campaign_recipient_id')->nullable()->constrained()->nullOnDelete();
            $table->string('event_type'); // send, delivery, bounce, complaint, reject, delay, open, click, unsubscribe
            $table->string('ses_message_id')->nullable()->index();
            $table->string('url')->nullable();
            $table->string('user_agent')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('occurred_at')->useCurrent();
            $table->timestamps();

            $table->index(['campaign_id', 'event_type', 'occurred_at']);
        });

        Schema::create('email_events', function (Blueprint $table) {
            $table->id();
            $table->string('ses_message_id')->nullable()->index();
            $table->string('event_type');
            $table->string('recipient_email')->nullable()->index();
            $table->json('payload');
            $table->boolean('processed')->default(false);
            $table->timestamp('occurred_at')->useCurrent();
            $table->timestamps();

            $table->index(['processed', 'event_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_events');
        Schema::dropIfExists('campaign_events');
        Schema::dropIfExists('campaign_recipients');
        Schema::dropIfExists('campaigns');
        Schema::dropIfExists('email_templates');
    }
};
