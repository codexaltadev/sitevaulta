<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The malware scan is a website's own concern on its own schedule, not something every backup repeats.
     * Backups can run hourly; reading every file of a site that often is wasted work, so a site is scanned
     * once a day at an hour its owner picks.
     */
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            if (! Schema::hasColumn('websites', 'security_scan_enabled')) {
                $table->boolean('security_scan_enabled')->default(true)->after('security_scan_status');
            }
            if (! Schema::hasColumn('websites', 'security_scan_hour')) {
                $table->unsignedTinyInteger('security_scan_hour')->default(3)->after('security_scan_enabled');
            }
        });
    }

    public function down(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->dropColumn(['security_scan_enabled', 'security_scan_hour']);
        });
    }
};
