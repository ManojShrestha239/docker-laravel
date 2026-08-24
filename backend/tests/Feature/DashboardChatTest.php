<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MobileUser;
use App\Models\User;
use App\Services\ChatService;
use App\Services\IdentityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithoutMiddleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Tests\TestCase;

class DashboardChatTest extends TestCase
{
    use RefreshDatabase;

    private function dashboardUser(): User
    {
        return User::factory()->create(['password' => bcrypt('secret123')]);
    }

    public function test_login_page_renders(): void
    {
        $this->get('/login')->assertOk()->assertSee('Sign in to Chat');
    }

    public function test_dashboard_login_and_chat_page(): void
    {
        // CSRF middleware is not relevant to the business logic under test.
        $this->withoutMiddleware(PreventRequestForgery::class);

        $user = $this->dashboardUser();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'secret123',
        ])->assertRedirect('/');

        $this->get('/')->assertOk()
            ->assertSee('data-user-name')
            ->assertSee($user->name);
    }

    public function test_chat_requires_session_auth(): void
    {
        $this->get('/')->assertRedirect('/login');
        $this->getJson('/conversations')->assertStatus(401);
    }

    public function test_dashboard_and_mobile_share_the_same_conversation(): void
    {
        $this->withoutMiddleware(PreventRequestForgery::class);

        $user = $this->dashboardUser();
        $mobileUser = MobileUser::factory()->create();
        $identityService = app(IdentityService::class);

        $dashIdentity = $identityService->forDashboardUser((int) $user->id);
        $mobileIdentity = $identityService->forMobileUser((int) $mobileUser->id);

        $conversation = app(ChatService::class)
            ->findOrCreateDirect($dashIdentity, $mobileIdentity);

        $this->assertTrue(
            $conversation->activeParticipants()->where('identity_id', $dashIdentity->id)->exists(),
        );
        $this->assertTrue(
            $conversation->activeParticipants()->where('identity_id', $mobileIdentity->id)->exists(),
        );

        // Dashboard (session) can send to the same conversation the mobile user sees.
        $this->actingAs($user)
            ->postJson('/conversations/' . $conversation->id . '/messages', ['body' => 'from the dashboard'])
            ->assertStatus(201);

        $mobileToken = auth('api')->login($mobileUser);
        $this->getJson('/api/conversations', ['Authorization' => 'Bearer ' . $mobileToken])
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_fcm_token_registration_for_dashboard(): void
    {
        // CSRF middleware is not relevant to the logic under test.
        $this->withoutMiddleware(PreventRequestForgery::class);

        $user = $this->dashboardUser();
        $identityService = app(IdentityService::class);
        $identityService->forDashboardUser((int) $user->id);

        $this->actingAs($user)
            ->postJson('/fcm-token', ['token' => 'web-token-123', 'device_type' => 'web'])
            ->assertOk();

        $this->assertDatabaseHas('fcm_tokens', [
            'token' => 'web-token-123',
            'device_type' => 'web',
        ]);
    }
}