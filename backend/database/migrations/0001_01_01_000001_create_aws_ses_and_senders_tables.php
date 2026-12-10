<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('aws_ses_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('region')->default('us-east-1');
            $table->text('access_key_id')->nullable(); // encrypted
            $table->text('secret_access_key')->nullable(); // encrypted
            $table->string('configuration_set')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->boolean('production_access')->default(false);
            $table->boolean('sending_enabled')->default(true);
            $table->integer('daily_quota')->default(200);
            $table->integer('max_send_rate')->default(1);
            $table->integer('sent_last_24_hours')->default(0);
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
        });

        Schema::create('sending_domains', function (Blueprint $table) {
            $table->id();
            $table->foreignId('aws_ses_account_id')->constrained()->cascadeOnDelete();
            $table->string('domain')->unique();
            $table->enum('verification_status', ['pending', 'verified', 'failed'])->default('pending');
            $table->enum('dkim_status', ['pending', 'verified', 'failed'])->default('pending');
            $table->json('dkim_tokens')->nullable();
            $table->string('mail_from_domain')->nullable();
            $table->enum('spf_status', ['valid', 'warning', 'invalid', 'unknown'])->default('unknown');
            $table->enum('dmarc_status', ['valid', 'warning', 'missing', 'unknown'])->default('unknown');
            $table->integer('health_score')->default(0);
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('sender_identities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('aws_ses_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sending_domain_id')->nullable()->constrained()->nullOnDelete();
            $table->string('display_name');
            $table->string('email')->unique();
            $table->string('reply_to_email')->nullable();
            $table->string('ses_identity_arn')->nullable();
            $table->enum('verification_status', ['pending', 'verified', 'failed'])->default('pending');
            $table->enum('dkim_status', ['pending', 'verified', 'failed'])->default('pending');
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->boolean('is_default')->default(false);
            $table->integer('daily_limit')->default(1000);
            $table->integer('daily_sent')->default(0);
            $table->date('daily_sent_reset_date')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'verification_status']);
        });

        Schema::create('user_sender_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sender_identity_id')->constrained()->cascadeOnDelete();
            $table->boolean('is_default')->default(false);
            $table->timestamps();

            $table->unique(['user_id', 'sender_identity_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_sender_assignments');
        Schema::dropIfExists('sender_identities');
        Schema::dropIfExists('sending_domains');
        Schema::dropIfExists('aws_ses_accounts');
    }
};
