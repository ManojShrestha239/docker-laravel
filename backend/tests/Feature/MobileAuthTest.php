<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChatIdentity;
use App\Models\MobileUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MobileAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_creates_user_identity_and_returns_jwt(): void
    {
        $response = $this->postJson('/api/register', [
            'name' => 'Mobile Dev',
            'email' => 'dev@example.com',
            'password' => 'secret123',
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure(['token', 'token_type', 'expires_in', 'user' => ['id', 'name', 'email']]);

        $this->assertSame('bearer', $response->json('token_type'));

        $mobileUser = MobileUser::query()->where('email', 'dev@example.com')->firstOrFail();
        $this->assertNotSame('secret123', $mobileUser->password, 'Password must be hashed');

        // The unified chat identity must exist right after registration.
        $identity = ChatIdentity::query()
            ->where('user_type', 'mobile')
            ->where('user_id', $mobileUser->id)
            ->firstOrFail();
        $this->assertSame('mobile', $identity->user_type);
    }

    public function test_login_returns_jwt_for_valid_credentials(): void
    {
        $mobileUser = MobileUser::factory()->create(['password' => bcrypt('secret123')]);

        $response = $this->postJson('/api/login', [
            'email' => $mobileUser->email,
            'password' => 'secret123',
        ]);

        $response->assertOk()->assertJsonStructure(['token', 'user' => ['id']]);
    }

    public function test_login_rejects_wrong_password(): void
    {
        $mobileUser = MobileUser::factory()->create(['password' => bcrypt('secret123')]);

        $this->postJson('/api/login', [
            'email' => $mobileUser->email,
            'password' => 'wrong-password',
        ])->assertStatus(401);
    }

    public function test_protected_route_requires_jwt(): void
    {
        $this->getJson('/api/conversations')->assertStatus(401);
    }
}