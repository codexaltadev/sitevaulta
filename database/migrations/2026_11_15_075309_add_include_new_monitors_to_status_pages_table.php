<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When on, every main monitor created later in the workspace is added to this status page.
     */
    public function up(): void
    {
        Schema::table('status_pages', function (Blueprint $table) {
            $table->boolean('include_new_monitors')->default(false)->after('allow_subscriptions');
        });
    }

    public function down(): void
    {
        Schema::table('status_pages', function (Blueprint $table) {
            $table->dropColumn('include_new_monitors');
        });
    }
};
