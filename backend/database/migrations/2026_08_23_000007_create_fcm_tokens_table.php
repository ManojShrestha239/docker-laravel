<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * FCM device tokens — one row per device per identity.
     *
     * Both dashboard (web push, device_type='web') and mobile
     * (device_type='android'|'ios') register their tokens here;
     * FcmService sends a push to EVERY token belonging to the receiver
     * identity for every new message, regardless of online/offline.
     */
    public function up(): void
    {
        Schema::create('fcm_tokens', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('identity_id')->index();
            $table->string('token', 512);
            $table->enum('device_type', ['web', 'android', 'ios'])->default('web');
            $table->timestamps();

            $table->unique(['identity_id', 'token', 'device_type']);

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
        Schema::dropIfExists('fcm_tokens');
    }
};