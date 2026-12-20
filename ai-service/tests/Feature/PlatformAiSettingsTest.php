<?php

namespace Tests\Feature;

use App\Billing\Points;
use App\Domain\PlatformSettings\AiPlatformSettings;
use App\Domain\PlatformSettings\AiSettingsRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 平台后台 Y4（契约 24；A4 C7）：AI 额度 / 限流 / SSE 入库（env 作默认、上下限、L2、审计、生效与回退）。
 */
class PlatformAiSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/ai/platform-content/settings';

    protected function setUp(): void
    {
        parent::setUp();
        config(['jdy_log.token' => '']);
        AiPlatformSettings::resetProcessState();
    }

    protected function tearDown(): void
    {
        AiPlatformSettings::resetProcessState();
        parent::tearDown();
    }

    private function admin(bool $platform = true, int $user = 900): array
    {
        return ['Accept' => 'application/json', 'X-Company-Id' => '1', 'X-User-Id' => (string) $user] + ($platform ? ['X-Platform-Company' => '1'] : []);
    }

    private function putSettings(array $values, array $extra = [], bool $platform = true)
    {
        return $this->putJson(self::BASE, $extra + ['values' => $values, 'reason' => '压测期间放宽', 'confirm' => true], $this->admin($platform));
    }

    public function test_only_platform_admin(): void
    {
        $this->getJson(self::BASE, $this->admin(false))->assertStatus(403)->assertJsonPath('code', 'AI_FORBIDDEN');
        $this->putSettings(['rate.per_user_per_minute' => 20], [], false)->assertStatus(403);
        $this->assertSame(0, DB::table('ai_platform_settings')->count());
    }

    public function test_listing_shows_env_defaults_bounds_and_readonly_switch(): void
    {
        config(['deepseek.quota.rate.per_user_per_minute' => 60, 'deepseek.quota.enforce' => true]);
        $data = $this->getJson(self::BASE, $this->admin())->assertOk()->json('data');

        $this->assertCount(count(AiSettingsRegistry::all()), $data['items']);
        $item = collect($data['items'])->firstWhere('key', 'rate.per_user_per_minute');
        $this->assertSame(60, $item['default']);
        $this->assertSame(60, $item['effective']);
        $this->assertNull($item['value']);
        $this->assertFalse($item['overridden']);
        $this->assertSame('AI_RATE_PER_USER_PER_MINUTE', $item['env']);
        $this->assertSame(10, $item['min']);
        $this->assertTrue($item['allow_zero']);
        $mult = collect($data['items'])->firstWhere('key', 'quota.mult.reasoner');
        $this->assertEquals(4.0, $mult['default']);
        $this->assertSame('quota.enforce', $data['readonly'][0]['key']);
        $this->assertTrue($data['readonly'][0]['value']);
        $this->assertSame(30, $data['cache_ttl']);
    }

    public function test_l2_requires_reason_and_confirm_and_bounds(): void
    {
        $this->putJson(self::BASE, ['values' => ['rate.per_user_per_minute' => 20], 'confirm' => true], $this->admin())
            ->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
        $this->putJson(self::BASE, ['values' => ['rate.per_user_per_minute' => 20], 'reason' => 'x'], $this->admin())
            ->assertStatus(422)->assertJsonPath('code', 'CONFIRM_REQUIRED');
        $this->putJson(self::BASE, ['values' => ['rate.per_user_per_minute' => 20], 'reason' => 'x', 'confirm' => 'yes'], $this->admin())
            ->assertStatus(422)->assertJsonPath('code', 'CONFIRM_REQUIRED');

        // 下限：非 0 时不低于 10（防止配错把全平台挡住）；0 = 不限是允许的
        $this->putSettings(['rate.per_user_per_minute' => 1])->assertStatus(422)->assertJsonPath('code', 'SETTINGS_INVALID')
            ->assertJsonStructure(['data' => ['errors' => ['rate.per_user_per_minute']]]);
        $this->putSettings(['quota.tokens_per_point' => 0])->assertStatus(422);
        $this->putSettings(['quota.cache_hit_weight' => 1.5])->assertStatus(422);
        $this->putSettings(['sse.turn_max_seconds' => '12.5'])->assertStatus(422);
        $this->putSettings(['sse.max_total' => 'abc'])->assertStatus(422);
        $this->putSettings(['deepseek.timeout' => 5])->assertStatus(422)->assertJsonPath('code', 'SETTINGS_INVALID');
        $this->putSettings([])->assertStatus(422)->assertJsonPath('code', 'NOTHING_TO_CHANGE');
        // 跨项：每企业不能小于每人
        config(['deepseek.quota.rate.per_company_per_minute' => 300]);
        $this->putSettings(['rate.per_user_per_minute' => 400])->assertStatus(422)
            ->assertJsonStructure(['data' => ['errors' => ['rate.per_company_per_minute']]]);
        $this->assertSame(0, DB::table('ai_platform_settings')->count());

        $this->putSettings(['rate.per_user_per_minute' => 0])->assertOk();
        $this->assertSame('0', DB::table('ai_platform_settings')->where('key', 'rate.per_user_per_minute')->value('value'));
    }

    public function test_dry_run_returns_diff_without_saving(): void
    {
        config(['deepseek.sse.max_per_user' => 3]);
        $res = $this->putJson(self::BASE, ['values' => ['sse.max_per_user' => 5], 'dry_run' => true], $this->admin())->assertOk();
        $this->assertTrue($res->json('data.dry_run'));
        $this->assertSame([['key' => 'sse.max_per_user', 'label' => '每人同时在线流', 'kind' => 'value', 'before' => 3, 'after' => 5, 'before_source' => 'env', 'after_source' => 'db']], $res->json('data.diff'));
        $this->assertSame(0, DB::table('ai_platform_settings')->count());
    }

    public function test_saved_values_take_effect_on_next_request_and_reset_restores_env(): void
    {
        config(['deepseek.quota.enforce' => false, 'deepseek.quota.rate.per_user_per_minute' => 60, 'deepseek.quota.rate.per_company_per_minute' => 0]);

        $this->putSettings(['rate.per_user_per_minute' => 10, 'sse.max_per_user' => 2], ['reason' => '临时收紧'])->assertOk()
            ->assertJsonPath('data.diff.0.after', 10);
        $this->assertSame(10, config('deepseek.quota.rate.per_user_per_minute'));
        $this->assertSame(2, config('deepseek.sse.max_per_user'));

        $h = ['X-Company-Id' => '7', 'X-User-Id' => '42'];
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/v1/ai/sessions/123456/modify', ['instruction' => 'x'], $h)->assertStatus(404);
        }
        $this->postJson('/api/v1/ai/sessions/123456/modify', ['instruction' => 'x'], $h)->assertStatus(429)->assertJsonPath('code', 'AI_RATE_LIMITED');

        $row = collect($this->getJson(self::BASE, $this->admin())->json('data.items'))->firstWhere('key', 'rate.per_user_per_minute');
        $this->assertSame(10, $row['value']);
        $this->assertSame(60, $row['default']);
        $this->assertTrue($row['overridden']);
        $this->assertSame('临时收紧', $row['reason']);
        $this->assertSame(900, $row['updated_by']);

        // 恢复默认（null）：删行，进程里覆盖过的值还原成 env 值
        $this->putSettings(['rate.per_user_per_minute' => null], ['reason' => '恢复'])->assertOk();
        $this->assertSame(0, DB::table('ai_platform_settings')->where('key', 'rate.per_user_per_minute')->count());
        $this->assertSame(60, config('deepseek.quota.rate.per_user_per_minute'));
        $this->assertSame(2, config('deepseek.sse.max_per_user'));
    }

    public function test_multiplier_override_rebuilds_points_and_keeps_pattern_order(): void
    {
        $before = array_keys((array) config('deepseek.quota.multipliers'));
        $this->assertEquals(4.0, app(Points::class)->multiplier('deepseek-reasoner'));

        $this->putSettings(['quota.mult.reasoner' => 8, 'quota.tokens_per_point' => 500])->assertOk();

        $this->assertSame($before, array_keys((array) config('deepseek.quota.multipliers')));
        $this->assertEquals(8.0, app(Points::class)->multiplier('deepseek-reasoner'));
        $this->assertEquals(1.5, app(Points::class)->multiplier('glm-4.6-plus'));
        $this->assertSame(500, config('deepseek.quota.tokens_per_point'));
    }

    public function test_bad_db_rows_are_ignored_and_db_errors_fall_back_to_env(): void
    {
        config(['deepseek.quota.rate.per_user_per_minute' => 60]);
        DB::table('ai_platform_settings')->insert([
            ['key' => 'rate.per_user_per_minute', 'value' => '1', 'created_at' => now(), 'updated_at' => now()],
            ['key' => 'not.a.setting', 'value' => '5', 'created_at' => now(), 'updated_at' => now()],
            ['key' => 'sse.slot_ttl', 'value' => '90', 'created_at' => now(), 'updated_at' => now()],
        ]);
        Cache::forget(AiPlatformSettings::CACHE_KEY);
        AiPlatformSettings::apply();
        $this->assertSame(60, config('deepseek.quota.rate.per_user_per_minute'));
        $this->assertSame(90, config('deepseek.sse.slot_ttl'));
        $row = collect($this->getJson(self::BASE, $this->admin())->json('data.items'))->firstWhere('key', 'rate.per_user_per_minute');
        $this->assertTrue($row['invalid_row']);

        // 表没了（或库不可达）：什么都不覆盖，不抛错
        AiPlatformSettings::resetProcessState();
        config(['deepseek.sse.slot_ttl' => 45]);
        \Illuminate\Support\Facades\Schema::drop('ai_platform_settings');
        Cache::forget(AiPlatformSettings::CACHE_KEY);
        AiPlatformSettings::apply();
        $this->assertSame(45, config('deepseek.sse.slot_ttl'));
        $this->getJson('/api/v1/ai/sessions', ['X-Company-Id' => '7', 'X-User-Id' => '42'])->assertOk();
    }

    public function test_queue_workers_pick_up_settings_before_each_job(): void
    {
        config(['deepseek.sse.turn_max_seconds' => 300]);
        DB::table('ai_platform_settings')->insert(['key' => 'sse.turn_max_seconds', 'value' => '600', 'created_at' => now(), 'updated_at' => now()]);
        Cache::forget(AiPlatformSettings::CACHE_KEY);
        $job = \Mockery::mock(\Illuminate\Contracts\Queue\Job::class)->shouldIgnoreMissing();
        $job->shouldReceive('payload')->andReturn([]);
        event(new \Illuminate\Queue\Events\JobProcessing('database', $job));
        $this->assertSame(600, config('deepseek.sse.turn_max_seconds'));
    }

    public function test_writes_are_audited(): void
    {
        $this->putSettings(['sse.padding_bytes' => 4096])->assertOk();
        $payload = DB::table('jdy_log_outbox')->pluck('payload')->map(fn ($p) => json_decode((string) $p, true))->firstWhere('action', 'ai.settings.update');
        $this->assertNotNull($payload);
        $this->assertSame('platform', $payload['side']);
        $this->assertSame(2, $payload['level']);
        $this->assertSame('压测期间放宽', $payload['reason']);
        $this->assertSame('sse.padding_bytes', $payload['diff']['items'][0]['key']);
    }
}
