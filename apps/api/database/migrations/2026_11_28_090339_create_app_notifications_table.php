<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type')->default('system'); // e.g. system | security | announcement_link
            $table->string('title');
            $table->text('message')->nullable();
            $table->json('data')->nullable(); // resource links etc; no secrets
            $table->string('event_key')->nullable(); // dedupe key
            $table->boolean('essential')->default(false); // essential system/security always delivered
            $table->timestamp('read_at')->nullable(); // per-user
            $table->timestamps();

            $table->index(['user_id', 'organization_id', 'read_at']);
            $table->index(['user_id', 'organization_id', 'event_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_notifications');
    }
};
