<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Conversations: direct (1-to-1) or group.
     *
     * - For a direct chat, `name` stays NULL and exactly 2 participants exist.
     * - For a group chat, `name` is required and multiple participants of
     *   either user type can join (created_by tracks the creator).
     */
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->enum('type', ['direct', 'group'])->default('direct')->index();
            $table->string('name')->nullable();
            $table->unsignedBigInteger('created_by_identity_id')->nullable()->index();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('conversations');
    }
};