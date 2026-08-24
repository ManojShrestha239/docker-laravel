<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Mobile users — authenticated via JWT (tymon/jwt-auth, `api` guard).
     * Dashboard users live in the existing `users` table.
     *
     * Both user types are mapped to a unified chat identity via
     * `chat_identities` (user_type + user_id), so chat code never needs
     * to branch on which table a participant lives in.
     */
    public function up(): void
    {
        Schema::create('mobileusers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('phone')->nullable()->unique();
            $table->string('password');
            $table->timestamp('email_verified_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('mobileusers');
    }
};