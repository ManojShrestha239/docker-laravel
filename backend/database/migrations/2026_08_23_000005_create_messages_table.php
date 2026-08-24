<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Messages — permanent history, like WhatsApp.
     *
     * - sender_identity_id: who sent this message (chat_identities.id).
     * - receiver_identity_id: set for DIRECT chats (the peer); NULL for groups
     *   (the sender's receiver is the conversation as a whole).
     * - status: sent → delivered → read (read receipts).
     * - type: 'text' | 'file'. For files, `body` is null and at least one
     *   row exists in message_attachments.
     *
     * Indexes:
     * - (conversation_id, created_at) — drives paginated history + unread counts.
     * - sender/receiver identity — for "messages I sent/received" lookups.
     */
    public function up(): void
    {
        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('conversation_id')->index();
            $table->unsignedBigInteger('sender_identity_id')->index();
            $table->unsignedBigInteger('receiver_identity_id')->nullable()->index();
            $table->text('body')->nullable();
            $table->enum('type', ['text', 'file'])->default('text');
            $table->enum('status', ['sent', 'delivered', 'read'])->default('sent');
            $table->timestamps();

            // Conversation-scoped message history query (ORDER BY created_at).
            $table->index(['conversation_id', 'created_at']);

            $table->foreign('conversation_id')
                ->references('id')->on('conversations')
                ->cascadeOnDelete();
            $table->foreign('sender_identity_id')
                ->references('id')->on('chat_identities')
                ->cascadeOnDelete();
            $table->foreign('receiver_identity_id')
                ->references('id')->on('chat_identities')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('messages');
    }
};