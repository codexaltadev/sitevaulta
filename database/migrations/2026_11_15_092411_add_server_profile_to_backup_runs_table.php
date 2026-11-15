<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the site's server looked like when the backup was taken (PHP, web server, database, cron, cPanel
     * domains…), so the site can be rebuilt on a new server after the original is lost. A copy is also inside the
     * archive as server-profile.json.
     */
    public function up(): void
    {
        Schema::table('backup_runs', function (Blueprint $table) {
            $table->json('server_profile')->nullable()->after('progress_updated_at');
        });
    }

    public function down(): void
    {
        Schema::table('backup_runs', function (Blueprint $table) {
            $table->dropColumn('server_profile');
        });
    }
};
