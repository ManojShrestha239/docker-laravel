<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Membership + read-receipt anchor per conversation.
     *
     * `last_read_at` is the participant's "I've read everything up to here"
     * timestamp — unread counts = messages newer than last_read_at.
     * `role` only matters for groups (admin can manage members).
     * `left_at` keeps history intact when someone leaves a group.
     */
    public function up(): void
    {
        Schema::create('conversation_participants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('conversation_id')->index();
            $table->unsignedBigInteger('identity_id')->index();
            $table->enum('role', ['member', 'admin'])->default('member');
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('left_at')->nullable();
            $table->timestamp('last_read_at')->nullable();
            $table->timestamps();

            $table->unique(['conversation_id', 'identity_id']);

            $table->foreign('conversation_id')
                ->references('id')->on('conversations')
                ->cascadeOnDelete();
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
        Schema::dropIfExists('conversation_participants');
    }
};