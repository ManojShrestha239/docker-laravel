<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Presence — online/offline + last_seen for dashboard and mobile alike.
     *
     * One row per identity (PK = identity_id). `is_online` flips on
     * connect/disconnect (dashboard: page load/heartbeat; mobile: app
     * foreground/background), and presence changes are broadcast over Ably
     * (`presence-user-{identityId}`) so peers update instantly.
     */
    public function up(): void
    {
        Schema::create('presence', function (Blueprint $table) {
            $table->unsignedBigInteger('identity_id')->primary();
            $table->boolean('is_online')->default(false);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->foreign('identity_id')
                ->references('id')->on('chat_identities')
                ->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('presence');
    }
};