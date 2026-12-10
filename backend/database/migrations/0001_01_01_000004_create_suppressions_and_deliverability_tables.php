<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppressions', function (Blueprint $table) {
            $table->id();
            $table->string('email')->unique();
            $table->enum('reason', ['hard_bounce', 'complaint', 'unsubscribe', 'manual'])->default('manual');
            $table->string('bounce_type')->nullable();
            $table->foreignId('source_campaign_id')->nullable()->constrained('campaigns')->nullOnDelete();
            $table->text('event_details')->nullable();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('status', ['active', 'removed'])->default('active');
            $table->timestamp('suppressed_at')->useCurrent();
            $table->timestamps();

            $table->index(['email', 'status']);
        });

        Schema::create('unsubscribe_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained()->nullOnDelete();
            $table->string('email')->index();
            $table->string('method')->default('link'); // link, one_click_rfc8058, manual
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent')->nullable();
            $table->text('reason')->nullable();
            $table->timestamps();
        });

        Schema::create('domain_health_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sending_domain_id')->constrained()->cascadeOnDelete();
            $table->json('spf_result')->nullable();
            $table->json('dkim_result')->nullable();
            $table->json('dmarc_result')->nullable();
            $table->json('mx_result')->nullable();
            $table->json('blacklist_result')->nullable();
            $table->integer('score')->default(0);
            $table->timestamp('checked_at')->useCurrent();
            $table->timestamps();
        });

        Schema::create('deliverability_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sender_identity_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sending_domain_id')->nullable()->constrained()->nullOnDelete();
            $table->enum('severity', ['info', 'warning', 'critical'])->default('warning');
            $table->string('type'); // high_bounce_rate, high_complaint_rate, spf_failure, quota_warning, etc.
            $table->string('title');
            $table->text('message');
            $table->boolean('is_resolved')->default(false);
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['is_resolved', 'severity']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deliverability_alerts');
        Schema::dropIfExists('domain_health_checks');
        Schema::dropIfExists('unsubscribe_requests');
        Schema::dropIfExists('suppressions');
    }
};
