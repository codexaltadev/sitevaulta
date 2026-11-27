<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Lets the platform find and check the real object in the customer's storage instead of trusting a local copy:
     * the provider's own id for it, the checksum the provider reports, and why a deletion was last refused.
     */
    public function up(): void
    {
        Schema::table('backup_artifacts', function (Blueprint $table) {
            if (! Schema::hasColumn('backup_artifacts', 'remote_file_id')) {
                $table->string('remote_file_id', 255)->nullable()->after('remote_path');
            }
            if (! Schema::hasColumn('backup_artifacts', 'remote_checksum')) {
                $table->string('remote_checksum', 128)->nullable()->after('sha256_checksum');
            }
            if (! Schema::hasColumn('backup_artifacts', 'deletion_error')) {
                $table->text('deletion_error')->nullable()->after('verified_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('backup_artifacts', function (Blueprint $table) {
            $table->dropColumn(['remote_file_id', 'remote_checksum', 'deletion_error']);
        });
    }
};
