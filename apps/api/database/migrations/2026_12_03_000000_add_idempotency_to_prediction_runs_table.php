<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prediction_runs', function (Blueprint $table) {
            $table->string('idempotency_key')->nullable()->after('input_filename');
            $table->string('payload_fingerprint', 64)->nullable()->after('idempotency_key');
            // SQL NULLs remain distinct; no-key submissions are intentionally not deduplicated.
            $table->unique(['organization_id', 'user_id', 'idempotency_key'], 'prediction_runs_idempotency_unique');
        });
    }

    public function down(): void
    {
        Schema::table('prediction_runs', function (Blueprint $table) {
            $table->dropUnique('prediction_runs_idempotency_unique');
            $table->dropColumn(['idempotency_key', 'payload_fingerprint']);
        });
    }
};
