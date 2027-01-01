<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaign_attachments', function (Blueprint $table) {
            $table->foreignId('contact_id')
                ->nullable()
                ->after('campaign_email_draft_id')
                ->constrained('contacts')
                ->cascadeOnDelete();

            $table->index(['campaign_id', 'contact_id']);
        });
    }

    public function down(): void
    {
        Schema::table('campaign_attachments', function (Blueprint $table) {
            $table->dropIndex(['campaign_id', 'contact_id']);
            $table->dropConstrainedForeignId('contact_id');
        });
    }
};
