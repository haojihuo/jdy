<?php

namespace Tests\Hs;

use App\Hs\Identity;
use App\Hs\IdentityVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IdentityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useFixtureManifest();
    }

    public function test_health_endpoints_need_no_identity(): void
    {
        $this->getJson('/healthz')->assertOk()->assertJsonPath('ok', true)->assertJsonPath('slug', 'demo');
        $this->getJson('/readyz')->assertOk()->assertJsonPath('db', true);
    }

    public function test_api_without_identity_is_401_and_does_not_leak_reason_in_body(): void
    {
        $r = $this->getJson('/api/me');
        $r->assertStatus(401)->assertJsonPath('code', 'HS_UNAUTHENTICATED');
        $this->assertSame('missing_x-hs-user', $r->headers->get('X-HS-Deny'));
    }

    public function test_signed_identity_is_accepted_and_me_returns_profile(): void
    {
        $this->actingAsHs(3, Identity::LEVEL_EMPLOYEE, [30], '安全员')->grant(3, ['demo.view' => 'self']);
        $r = $this->getJson('/api/me');
        $r->assertOk()
            ->assertJsonPath('user.user_id', 3)
            ->assertJsonPath('user.name', '安全员')
            ->assertJsonPath('user.dept_ids.0', 30)
            ->assertJsonPath('system.slug', 'demo')
            ->assertJsonPath('menus.0.key', 'home');
        $this->assertSame(['demo.view' => 'self'], $r->json('permissions'));
        $this->assertSame('nosniff', $r->headers->get('X-Content-Type-Options'));
        $this->assertSame("frame-ancestors 'self'", $r->headers->get('Content-Security-Policy'));
    }

    public function test_tampered_or_replayed_signature_is_rejected(): void
    {
        $id = new Identity(3, 7, 'x', Identity::LEVEL_EMPLOYEE, [30], 30);
        $v = app(IdentityVerifier::class);

        $h = $v->headersFor($id, 'GET', '/api/me');
        $h['X-HS-Level'] = Identity::LEVEL_SUPER;   // 提权
        $this->withHeaders($h)->getJson('/api/me')->assertStatus(401);

        $h = $v->headersFor($id, 'GET', '/api/platform/depts');   // 换路径重放
        $this->withHeaders($h)->getJson('/api/me')->assertStatus(401);

        $h = $v->headersFor($id, 'GET', '/api/me', time() - 1000);   // 过期
        $r = $this->withHeaders($h)->getJson('/api/me');
        $r->assertStatus(401);
        $this->assertSame('expired', $r->headers->get('X-HS-Deny'));

        $h = (new IdentityVerifier('wrong-secret', 300))->headersFor($id, 'GET', '/api/me');   // 别的密钥
        $this->withHeaders($h)->getJson('/api/me')->assertStatus(401);

        $other = new Identity(3, 8, 'x', Identity::LEVEL_EMPLOYEE, [], null);   // 别的企业
        $this->withHeaders($v->headersFor($other, 'GET', '/api/me'))->getJson('/api/me')->assertStatus(401);
    }

    public function test_query_string_is_part_of_signature(): void
    {
        $this->actingAsHs(1, Identity::LEVEL_SUPER);
        $this->getJson('/api/platform/users?keyword=安全')->assertOk()->assertJsonCount(2, 'items');

        $id = new Identity(1, 7, 'x', Identity::LEVEL_SUPER, [], null);
        $h = app(IdentityVerifier::class)->headersFor($id, 'GET', '/api/platform/users?keyword=a');
        $this->withHeaders($h)->getJson('/api/platform/users?keyword=b')->assertStatus(401);
    }

    public function test_unknown_api_route_is_json_404_and_errors_do_not_leak(): void
    {
        $this->actingAsHs(1, Identity::LEVEL_SUPER);
        $this->getJson('/api/nope')->assertStatus(404)->assertJsonPath('code', 'HS_HTTP_404');
    }
}
