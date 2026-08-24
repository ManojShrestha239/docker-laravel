<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ChatIdentity;
use App\Models\Presence;
use Illuminate\Support\Carbon;

/**
 * Online/offline + last seen.
 *
 * DB row is the source of truth (survives page reloads); the Ably
 * `presence-user-{id}` event keeps peers reactive without polling.
 */
final class PresenceService
{
    public function __construct(
        private readonly AblyService $ably,
    ) {
    }

    public function heartbeat(ChatIdentity $identity, bool $isOnline = true): Presence
    {
        $now = Carbon::now();

        $presence = Presence::query()->updateOrCreate(
            ['identity_id' => $identity->id],
            [
                'is_online' => $isOnline,
                'last_seen_at' => $now,
            ],
        );

        if ($isOnline) {
            $this->ably->publishPresence(
                $identity,
                true,
                $now->toIso8601String(),
            );
        }

        return $presence;
    }

    /**
     * Mark a user offline (tab closed / app backgrounded).
     */
    public function goOffline(ChatIdentity $identity): Presence
    {
        $now = Carbon::now();

        $presence = Presence::query()->updateOrCreate(
            ['identity_id' => $identity->id],
            [
                'is_online' => false,
                'last_seen_at' => $now,
            ],
        );

        $this->ably->publishPresence(
            $identity,
            false,
            $now->toIso8601String(),
        );

        return $presence;
    }

    /**
     * Human-friendly "last seen" text, WhatsApp style.
     */
    public function lastSeenText(Presence $presence): string
    {
        if ($presence->is_online) {
            return 'Online';
        }

        $lastSeen = $presence->last_seen_at;
        if ($lastSeen === null) {
            return 'Offline';
        }

        $minutes = $lastSeen->diffInMinutes(Carbon::now());

        if ($minutes < 1) {
            return 'Last seen just now';
        }
        if ($minutes < 60) {
            return 'Last seen ' . $minutes . ' min ago';
        }
        if ($lastSeen->isToday()) {
            return 'Last seen today at ' . $lastSeen->format('H:i');
        }

        return 'Last seen ' . $lastSeen->diffForHumans();
    }
}