<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\ChatIdentity;
use App\Models\MobileUser;
use App\Models\User;
use App\Services\IdentityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IdentityServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_resolve_creates_identity_for_dashboard_user(): void
    {
        $user = User::factory()->create();
        $identity = app(IdentityService::class)->forDashboardUser((int) $user->id);

        $this->assertSame(ChatIdentity::TYPE_DASHBOARD, $identity->user_type);
        $this->assertSame((int) $user->id, (int) $identity->user_id);
    }

    public function test_resolve_is_idempotent(): void
    {
        $user = User::factory()->create();
        $service = app(IdentityService::class);

        $first = $service->forDashboardUser((int) $user->id);
        $second = $service->forDashboardUser((int) $user->id);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, ChatIdentity::query()->count());
    }

    public function test_dashboard_and_mobile_users_get_distinct_identities(): void
    {
        $dashboardUser = User::factory()->create();
        $mobileUser = MobileUser::factory()->create();
        $service = app(IdentityService::class);

        $dash = $service->forDashboardUser((int) $dashboardUser->id);
        $mob = $service->forMobileUser((int) $mobileUser->id);

        $this->assertNotSame($dash->id, $mob->id);
        $this->assertSame('mobile', $mob->user_type);
    }

    public function test_display_name_resolves_from_underlying_user(): void
    {
        $user = User::factory()->create(['name' => 'Zara Dashboard']);
        $identity = app(IdentityService::class)->forDashboardUser((int) $user->id);

        $this->assertSame('Zara Dashboard', $identity->displayName());
    }
}