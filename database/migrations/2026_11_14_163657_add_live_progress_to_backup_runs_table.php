<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Live progress of a running backup: how many items of the current stage are done, how many are
     * expected (estimated from the previous run, so it can be null) and when the stage started.
     */
    public function up(): void
    {
        Schema::table('backup_runs', function (Blueprint $table) {
            $table->timestamp('stage_started_at')->nullable()->after('started_at');
            $table->unsignedBigInteger('progress_done')->nullable()->after('stage_started_at');
            $table->unsignedBigInteger('progress_total')->nullable()->after('progress_done');
            $table->timestamp('progress_updated_at')->nullable()->after('progress_total');
        });
    }

    public function down(): void
    {
        Schema::table('backup_runs', function (Blueprint $table) {
            $table->dropColumn(['stage_started_at', 'progress_done', 'progress_total', 'progress_updated_at']);
        });
    }
};
