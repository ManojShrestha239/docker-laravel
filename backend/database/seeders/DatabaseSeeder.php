<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\ChatIdentity;
use App\Models\MobileUser;
use App\Models\User;
use App\Services\ChatService;
use App\Services\IdentityService;
use App\Services\MessageService;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Dev/test data: a handful of dashboard + mobile users with chat
     * identities, a sample conversation and messages, so the UI and
     * the mobile API have something to show immediately.
     */
    public function run(): void
    {
        $identities = $this->resolveIdentities();

        $chat = app(ChatService::class);
        $messageService = app(MessageService::class);

        // A direct conversation dashboard ↔ mobile.
        $direct = $chat->findOrCreateDirect($identities['dash-admin'], $identities['mobile-1']);
        $messageService->send($identities['dash-admin'], $direct, 'Welcome! 👋 This is your direct chat.');

        // A mixed group: dashboard + mobile together.
        $group = $chat->createGroup(
            $identities['dash-admin'],
            'Project Squad',
            [$identities['dash-2']->id, $identities['mobile-1']->id, $identities['mobile-2']->id],
        );
        $messageService->send($identities['dash-admin'], $group, 'Group chat is live! 🎉');
        $messageService->send($identities['mobile-1'], $group, 'Nice, working from the mobile app 🚀');
        $messageService->send($identities['dash-2'], $group, 'Let’s ship it 🚀');
    }

    /**
     * @return array<string, ChatIdentity>
     */
    private function resolveIdentities(): array
    {
        $identityService = app(IdentityService::class);

        $dashAdmin = User::factory()->create(['name' => 'Alice Admin', 'email' => 'admin@example.com']);
        $dash2 = User::factory()->create(['name' => 'Bob Dashboard', 'email' => 'bob@example.com']);
        $dash3 = User::factory()->create(['name' => 'Carol Dashboard', 'email' => 'carol@example.com']);

        $mob1 = MobileUser::factory()->create(['name' => 'Dave Mobile', 'email' => 'dave@example.com']);
        $mob2 = MobileUser::factory()->create(['name' => 'Eve Mobile', 'email' => 'eve@example.com']);

        return [
            'dash-admin' => $identityService->forDashboardUser((int) $dashAdmin->id),
            'dash-2' => $identityService->forDashboardUser((int) $dash2->id),
            'dash-3' => $identityService->forDashboardUser((int) $dash3->id),
            'mobile-1' => $identityService->forMobileUser((int) $mob1->id),
            'mobile-2' => $identityService->forMobileUser((int) $mob2->id),
        ];
    }
}