<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChatIdentity;
use App\Models\Conversation;
use App\Models\MobileUser;
use App\Models\User;
use App\Services\ChatService;
use App\Services\IdentityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * Phase 3/6 gate — the three core chat flows, each exercised end-to-end
 * over the HTTP layer, across BOTH auth guards:
 *
 *   1. mobile (JWT)  ↔ dashboard (session)
 *   2. dashboard     ↔ dashboard
 *   3. group chat    with multiple dashboard + mobile participants
 */
class CrossChatFlowsTest extends TestCase
{
    use RefreshDatabase;

    private function makeIdentities(): array
    {
        $identities = app(IdentityService::class);

        $dash1 = User::factory()->create(['name' => 'Dash One', 'email' => 'd1@example.com']);
        $dash2 = User::factory()->create(['name' => 'Dash Two', 'email' => 'd2@example.com']);
        $mob1 = MobileUser::factory()->create(['name' => 'Mob One', 'email' => 'm1@example.com']);
        $mob2 = MobileUser::factory()->create(['name' => 'Mob Two', 'email' => 'm2@example.com']);

        return [
            'dash1' => $identities->forDashboardUser((int) $dash1->id),
            'dash2' => $identities->forDashboardUser((int) $dash2->id),
            'mob1' => $identities->forMobileUser((int) $mob1->id),
            'mob2' => $identities->forMobileUser((int) $mob2->id),
            'dash1User' => $dash1,
            'dash2User' => $dash2,
            'mob1User' => $mob1,
            'mob2User' => $mob2,
        ];
    }

    private function jwtFor(MobileUser $user): string
    {
        return auth('api')->login($user);
    }

    // ------------------------------------------------------------------
    // 1. mobile ↔ dashboard
    // ------------------------------------------------------------------
    public function test_mobile_and_dashboard_exchange_messages(): void
    {
        $this->withoutMiddleware(PreventRequestForgery::class);

        $data = $this->makeIdentities();

        // Mobile creates the direct conversation with a dashboard peer.
        $conv = $this->postJson('/api/conversations', [
            'type' => 'direct',
            'participant_identity_id' => $data['dash1']->id,
        ], ['Authorization' => 'Bearer ' . $this->jwtFor($data['mob1User'])])
            ->assertStatus(201)
            ->json('data');

        $conversationId = (int) $conv['id'];

        // Mobile sends → dashboard should see it via session.
        $this->postJson('/api/conversations/' . $conversationId . '/messages', [
            'body' => 'hi from mobile',
        ], ['Authorization' => 'Bearer ' . $this->jwtFor($data['mob1User'])])
            ->assertStatus(201);

        // Dashboard (session) lists the conversation and sees the message.
        $this->actingAs($data['dash1User'])
            ->getJson('/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.id', $conversationId)
            ->assertJsonPath('data.0.last_message.body', 'hi from mobile');

        // Dashboard replies → mobile sees it over the API.
        $this->actingAs($data['dash1User'])
            ->postJson('/conversations/' . $conversationId . '/messages', ['body' => 'hi from dashboard'])
            ->assertStatus(201);

        $this->getJson('/api/conversations/' . $conversationId . '/messages', [
            'Authorization' => 'Bearer ' . $this->jwtFor($data['mob1User']),
        ])->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.1.body', 'hi from dashboard');

        // Read receipt: dashboard marks read → message status flips for mobile.
        $this->actingAs($data['dash1User'])
            ->postJson('/conversations/' . $conversationId . '/read')
            ->assertOk();

        $this->getJson('/api/conversations/' . $conversationId . '/messages', [
            'Authorization' => 'Bearer ' . $this->jwtFor($data['mob1User']),
        ])->assertOk()
            ->assertJsonPath('data.0.status', 'read');
    }

    // ------------------------------------------------------------------
    // 2. dashboard ↔ dashboard
    // ------------------------------------------------------------------
    public function test_dashboard_to_dashboard_chat(): void
    {
        $this->withoutMiddleware(PreventRequestForgery::class);

        $data = $this->makeIdentities();

        // Dash1 creates direct with Dash2 (session auth).
        $conv = $this->actingAs($data['dash1User'])
            ->postJson('/conversations', [
                'type' => 'direct',
                'participant_identity_id' => $data['dash2']->id,
            ])
            ->assertStatus(201)
            ->json('data');

        $conversationId = (int) $conv['id'];

        // Dash1 sends, Dash2 sees it + unread badge.
        $this->actingAs($data['dash1User'])
            ->postJson('/conversations/' . $conversationId . '/messages', ['body' => 'department news'])
            ->assertStatus(201);

        $this->actingAs($data['dash2User'])
            ->getJson('/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.id', $conversationId)
            ->assertJsonPath('data.0.unread_count', 1);

        // Dash2 reads → unread clears.
        $this->actingAs($data['dash2User'])
            ->postJson('/conversations/' . $conversationId . '/read')
            ->assertOk();

        $this->actingAs($data['dash2User'])
            ->getJson('/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.unread_count', 0);
    }

    // ------------------------------------------------------------------
    // 3. group chat (mixed dashboard + mobile)
    // ------------------------------------------------------------------
    public function test_group_chat_with_dashboard_and_mobile_participants(): void
    {
        $this->withoutMiddleware(PreventRequestForgery::class);

        $data = $this->makeIdentities();

        // A dashboard user creates a group with two mobiles + one dashboard.
        $group = $this->actingAs($data['dash1User'])
            ->postJson('/conversations', [
                'type' => 'group',
                'name' => 'All Hands',
                'participant_identity_ids' => [$data['mob1']->id, $data['mob2']->id, $data['dash2']->id],
            ])
            ->assertStatus(201)
            ->json('data');

        $groupId = (int) $group['id'];
        $this->assertCount(4, $group['participants']);

        // Everyone can send.
        $this->actingAs($data['dash1User'])
            ->postJson('/conversations/' . $groupId . '/messages', ['body' => 'kickoff from dash1'])
            ->assertStatus(201);

        $this->postJson('/api/conversations/' . $groupId . '/messages', ['body' => 'from mob1'],
            ['Authorization' => 'Bearer ' . $this->jwtFor($data['mob1User'])])
            ->assertStatus(201);

        $this->actingAs($data['dash2User'])
            ->postJson('/conversations/' . $groupId . '/messages', ['body' => 'from dash2'])
            ->assertStatus(201);

        // Each participant sees 3 messages with sender names.
        $this->getJson('/api/conversations/' . $groupId . '/messages', [
            'Authorization' => 'Bearer ' . $this->jwtFor($data['mob1User']),
        ])->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.sender.name', 'Dash One');

        // Group appears in each participant's list.
        $this->actingAs($data['dash2User'])
            ->getJson('/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.id', $groupId);

        // Unread for a mobile who hasn't opened it.
        $this->getJson('/api/conversations', [
            'Authorization' => 'Bearer ' . $this->jwtFor($data['mob2User']),
        ])->assertOk()
            ->assertJsonPath('data.0.unread_count', 3);
    }

    // ------------------------------------------------------------------
    // Validation gate (Phase 3)
    // ------------------------------------------------------------------
    public function test_self_chat_is_rejected_with_422(): void
    {
        $data = $this->makeIdentities();

        $this->postJson('/api/conversations', [
            'type' => 'direct',
            'participant_identity_id' => $data['mob1']->id,
        ], ['Authorization' => 'Bearer ' . $this->jwtFor($data['mob1User'])])
            ->assertStatus(422);
    }

    public function test_oversized_or_too_many_files_rejected_over_http(): void
    {
        $data = $this->makeIdentities();
        $conversation = app(ChatService::class)
            ->findOrCreateDirect($data['dash1'], $data['mob1']);

        $files = [];
        for ($i = 0; $i < 6; $i++) {
            $files[] = UploadedFile::fake()->create('f' . $i . '.txt', 10);
        }
        $this->postJson('/api/conversations/' . $conversation->id . '/messages', ['files' => $files], [
            'Authorization' => 'Bearer ' . $this->jwtFor($data['mob1User']),
        ])->assertStatus(422);

        $big = UploadedFile::fake()->create('big.bin', 26 * 1024);
        $this->postJson('/api/conversations/' . $conversation->id . '/messages', ['files' => [$big]], [
            'Authorization' => 'Bearer ' . $this->jwtFor($data['mob1User']),
        ])->assertStatus(422);
    }
}