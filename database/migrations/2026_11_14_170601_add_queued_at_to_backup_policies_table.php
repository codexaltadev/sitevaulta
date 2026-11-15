<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When the policy's backup job was pushed to the queue; cleared as soon as a worker picks it up.
     * Non-null means the backup is waiting for a free worker.
     */
    public function up(): void
    {
        Schema::table('backup_policies', function (Blueprint $table) {
            $table->timestamp('queued_at')->nullable()->index()->after('next_run_at');
        });
    }

    public function down(): void
    {
        Schema::table('backup_policies', function (Blueprint $table) {
            $table->dropIndex(['queued_at']);
            $table->dropColumn('queued_at');
        });
    }
};
