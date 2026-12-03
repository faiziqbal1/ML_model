<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dataset_activity_logs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->uuid('dataset_id')->nullable();
            $table->string('dataset_name');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action');
            $table->string('outcome');
            $table->text('reason')->nullable();
            $table->timestamp('occurred_at')->useCurrent();
            $table->index(['organization_id', 'dataset_id', 'occurred_at'], 'dal_org_dataset_time_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dataset_activity_logs');
    }
};
