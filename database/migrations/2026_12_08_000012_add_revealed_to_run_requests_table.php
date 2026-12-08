<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // The unmasked url/headers/bodies, only where they differ from the masked
        // columns; encrypted (APP_KEY), shown in the UI only, purged with the
        // payloads (decisions.md D-045).
        Schema::table('run_requests', function (Blueprint $table) {
            $table->longText('revealed')->nullable()->after('error_message');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('run_requests', function (Blueprint $table) {
            $table->dropColumn('revealed');
        });
    }
};
