<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Unified identity mapping.
     *
     * Every chat participant (dashboard user OR mobile user) is represented
     * here by a single integer `id`. Messages/conversations/attachments/FCM
     * tokens/presence all reference `identity_id` + this table only — the
     * chat domain never poly-joins `users` and `mobileusers`.
     *
     * (user_type, user_id) is UNIQUE, so re-creating an identity for the
     * same underlying user is impossible at the DB level.
     */
    public function up(): void
    {
        Schema::create('chat_identities', function (Blueprint $table) {
            $table->id();
            $table->enum('user_type', ['dashboard', 'mobile'])->index();
            $table->unsignedBigInteger('user_id');
            $table->string('identity_hash', 64)->nullable()->unique();
            $table->timestamps();

            $table->unique(['user_type', 'user_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('chat_identities');
    }
};