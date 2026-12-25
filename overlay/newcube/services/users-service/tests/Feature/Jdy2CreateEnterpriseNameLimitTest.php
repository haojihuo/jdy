<?php

namespace Tests\Feature;

use App\Http\Middleware\Jdy2IdentityGuard;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** 注册建企业：128 个字可以，129 个字拦下；提示和页面同一句。有没有前面那道检查，结果都一样 */
class Jdy2CreateEnterpriseNameLimitTest extends TestCase
{
    use RefreshDatabase;

    private const TIP = '企业名称最多 128 个字，请改短一点';

    /** @return array<string, array{0: string, 1: bool}> */
    public static function names(): array
    {
        $out = [];
        foreach (['汉字' => '企', '字母' => 'a', '生僻字' => '𠮷', '表情' => '😀'] as $k => $ch) {
            $out[$k.'，经过前置检查'] = [$ch, true];
            $out[$k.'，不经过前置检查'] = [$ch, false];
        }

        return $out;
    }

    #[DataProvider('names')]
    public function test_limit_counts_characters(string $ch, bool $guard): void
    {
        config(['services.company.base_url' => 'http://company.test']);
        if (! $guard) {
            $this->withoutMiddleware(Jdy2IdentityGuard::class);
        }
        Http::fake(['*/api/v1/companies' => Http::response(['message' => 'x', 'errors' => ['code' => ['到这里说明名字已经放行']]], 422), '*' => Http::response([], 200)]);
        Sanctum::actingAs(User::factory()->create(['username' => 'founder', 'mobile' => '13800138000']));
        $post = fn (int $n) => $this->postJson('/api/v1/auth/create-enterprise', ['name' => str_repeat($ch, $n), 'code' => 'corp_x']);

        $post(129)->assertStatus(422)->assertJsonPath('errors.name.0', self::TIP);
        Http::assertNothingSent();
        $post(128)->assertJsonMissingPath('errors.name');
        Http::assertSentCount(1);
    }
}
