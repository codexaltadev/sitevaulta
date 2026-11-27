<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Scanning moved off the backup policy and onto the website, which now has its own daily schedule.
     * A run reports the website's latest scan rather than repeating it, so these two settings no longer
     * decide anything.
     */
    public function up(): void
    {
        Schema::table('backup_policies', function (Blueprint $table) {
            foreach (['scan_for_malware', 'fail_on_malware_found'] as $column) {
                if (Schema::hasColumn('backup_policies', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('backup_policies', function (Blueprint $table) {
            if (! Schema::hasColumn('backup_policies', 'scan_for_malware')) {
                $table->boolean('scan_for_malware')->default(true)->after('enable_encryption');
            }
            if (! Schema::hasColumn('backup_policies', 'fail_on_malware_found')) {
                $table->boolean('fail_on_malware_found')->default(false)->after('scan_for_malware');
            }
        });
    }
};
