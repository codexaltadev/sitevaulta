<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per security scan, so a scan can be watched while it runs and looked back on afterwards.
     *
     * Until now a website kept only its latest result, overwritten each time, and a scan gave no sign of
     * life while it worked. The counters and incomplete_reasons exist so a scan can say what it did not
     * manage to look at, instead of reporting a clean result it did not earn.
     */
    public function up(): void
    {
        Schema::create('website_scans', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->foreignId('website_id')->constrained('websites')->cascadeOnDelete();
            $table->foreignId('triggered_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('trigger_type', 20)->default('manual');

            $table->string('status', 30)->default('queued')->index();
            $table->string('stage', 60)->nullable();
            $table->unsignedInteger('progress_done')->nullable();
            $table->unsignedInteger('progress_total')->nullable();
            $table->timestamp('progress_updated_at')->nullable();

            // What the scan actually managed to look at.
            $table->unsignedInteger('dirs_listed')->default(0);
            $table->unsignedInteger('files_seen')->default(0);
            $table->unsignedInteger('files_read')->default(0);
            $table->unsignedInteger('files_skipped')->default(0);

            $table->unsignedInteger('critical_count')->default(0);
            $table->unsignedInteger('warnings_count')->default(0);
            $table->json('findings')->nullable();

            // Why this scan cannot claim to have seen everything, in plain words.
            $table->json('incomplete_reasons')->nullable();

            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->text('error_message')->nullable();

            $table->timestamps();
            $table->index(['website_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_scans');
    }
};
