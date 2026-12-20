<?php

namespace Tests\Feature;

use App\Domain\Auth\AuthConstants;
use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AuthTokenLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY_ID = 16;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.company.url' => 'http://company.test',
        ]);

        Http::fake([
            'http://company.test/api/v1/internal/companies/'.self::COMPANY_ID.'/summary' => Http::response([
                'id' => self::COMPANY_ID,
                'name' => 'Lifecycle Co',
                'status' => 'active',
            ]),
            'http://company.test/api/v1/org/*' => Http::response(['message' => 'missing'], 404),
        ]);
    }

    public function test_login_sets_expires_at_from_sanctum_ttl(): void
    {
        $this->seedMember('13800138601');
        $plain = $this->passwordLogin('13800138601');

        $row = User::query()->where('mobile', '13800138601')->first()?->tokens()->latest('id')->first();
        $this->assertNotNull($row);
        $this->assertNotNull($row->expires_at);
        $this->assertTrue($row->expires_at->greaterThan(now()->addDays(29)));
        $this->assertTrue($row->expires_at->lessThanOrEqualTo(now()->addDays(31)));

        $this->getJson('/api/v1/auth/me', [
            'Authorization' => 'Bearer '.$plain,
        ])->assertOk();
    }

    public function test_past_expires_at_is_unauthorized(): void
    {
        $user = $this->seedMember('13800138602');
        $plain = $this->passwordLogin('13800138602');

        $user->tokens()->update(['expires_at' => now()->subMinute()]);

        $this->getJson('/api/v1/auth/me', [
            'Authorization' => 'Bearer '.$plain,
        ])->assertUnauthorized();
    }

    public function test_token_limit_deletes_oldest_and_keeps_newest(): void
    {
        config(['sanctum.token_limit_per_user' => 3]);

        $user = $this->seedMember('13800138603');
        $first = $this->passwordLogin('13800138603');
        $second = $this->passwordLogin('13800138603');
        $third = $this->passwordLogin('13800138603');
        $fourth = $this->passwordLogin('13800138603');

        $this->assertSame(3, $user->fresh()->tokens()->count());

        $this->getJson('/api/v1/auth/me', [
            'Authorization' => 'Bearer '.$first,
        ])->assertUnauthorized();

        $this->getJson('/api/v1/auth/me', [
            'Authorization' => 'Bearer '.$second,
        ])->assertOk();
        $this->getJson('/api/v1/auth/me', [
            'Authorization' => 'Bearer '.$third,
        ])->assertOk();
        $this->getJson('/api/v1/auth/me', [
            'Authorization' => 'Bearer '.$fourth,
        ])->assertOk();
    }

    public function test_new_login_prunes_already_expired_rows(): void
    {
        $user = $this->seedMember('13800138604');
        $this->passwordLogin('13800138604');
        $user->tokens()->update(['expires_at' => now()->subMinute()]);

        $this->passwordLogin('13800138604');

        $this->assertSame(1, $user->fresh()->tokens()->count());
        $this->assertTrue($user->fresh()->tokens()->first()?->expires_at?->isFuture());
    }

    private function seedMember(string $mobile): User
    {
        $user = User::factory()->create([
            'mobile' => $mobile,
            'password' => 'secret123',
            'status' => AuthConstants::USER_ACCOUNT_NORMAL,
        ]);
        UserCompany::query()->create([
            'user_id' => $user->id,
            'company_id' => self::COMPANY_ID,
            'member_status' => AuthConstants::MEMBERSHIP_ACTIVE,
            'is_owner' => true,
        ]);

        return $user;
    }

    private function passwordLogin(string $mobile): string
    {
        $login = $this->postJson('/api/v1/auth/login', [
            'username' => $mobile,
            'password' => 'secret123',
            'company_id' => self::COMPANY_ID,
            'client' => 'pc',
        ]);
        $login->assertOk()->assertJsonStructure(['token']);

        return (string) $login->json('token');
    }
}
