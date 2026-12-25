<?php

namespace Tests\Unit;

use App\Llm\ModelRegistry;
use InvalidArgumentException;
use Tests\TestCase;

class ModelRegistryTest extends TestCase
{
    /** 路由夹具固定为 glm → kimi → qwen，不跟着 config/models.php 的调优走 */
    protected function setUp(): void
    {
        parent::setUp();
        config(['models.stages.plan' => ['primary' => 'glm-5.3', 'reviewer' => 'kimi-k3', 'arbiter' => 'qwen3.8-max', 'effort' => 'max', 'max_tokens' => 32768]]);
    }

    public function test_key_fallback_between_purposes(): void
    {
        $reg = new ModelRegistry;
        $this->assertSame('test-ds-a', $reg->apiKey('deepseek', 'research'));
        $this->assertSame('test-ds-b', $reg->apiKey('deepseek', 'pipeline'));
        // Kimi 只配了 A：pipeline 回落到 A
        $this->assertSame('test-km-a', $reg->apiKey('kimi', 'pipeline'));
    }

    public function test_candidates_follow_role_then_fallbacks_and_skip_disabled(): void
    {
        $reg = new ModelRegistry;
        $this->assertSame(['glm-5.3', 'kimi-k3', 'qwen3.8-max'], array_values(array_unique($reg->candidates('plan', 'primary'))));
        $this->assertSame(['kimi-k3'], $reg->candidates('plan', 'reviewer'));
        $this->assertSame(['qwen3.8-max'], $reg->candidates('plan', 'arbiter'));
        // repair：primary + escalate
        $this->assertSame(['deepseek-flash', 'glm-5.3'], $reg->candidates('repair'));
        // 禁用的模型不出现
        $this->assertNotContains('doubao-seed-2-1-lite-260915', $reg->models());
    }

    /** Kimi K2 系列 2026 年 12 月底下线：任何阶段都不能再用到（回修会直接点名模型，不看启用没启用） */
    public function test_retired_kimi_k2_is_not_used_by_any_stage(): void
    {
        $reg = new ModelRegistry;
        foreach ($reg->stages() as $stage) {
            $this->assertStringNotContainsString('kimi-k2', json_encode($reg->stage($stage)), "阶段 {$stage} 还在用 K2");
        }
        $this->assertSame([], array_values(array_filter($reg->models(), fn (string $m): bool => str_starts_with($m, 'kimi-k2'))));
        $this->assertTrue($reg->hasModel('kimi-k2.7-code'), '老记录里的名字还认得');
    }

    public function test_vision_requirement_filters_text_only_models(): void
    {
        $reg = new ModelRegistry;
        $withVision = $reg->candidates('plan', 'primary', true);
        $this->assertNotContains('glm-5.3', $withVision);
        $this->assertContains('kimi-k3', $withVision);
    }

    public function test_unconfigured_provider_drops_its_models(): void
    {
        $cfg = config('models');
        $cfg['providers']['zhipu']['keys'] = ['research' => null, 'pipeline' => ''];
        $reg = new ModelRegistry($cfg);
        $this->assertFalse($reg->providerConfigured('zhipu'));
        $this->assertSame(['kimi-k3', 'qwen3.8-max'], $reg->candidates('plan'));
    }

    public function test_unknown_model_and_stage_throw(): void
    {
        $reg = new ModelRegistry;
        $this->expectException(InvalidArgumentException::class);
        $reg->spec('gpt-9');
    }

    public function test_every_stage_references_declared_models(): void
    {
        $reg = new ModelRegistry;
        foreach ($reg->stages() as $stage) {
            $s = $reg->stage($stage);
            foreach (['primary', 'reviewer', 'arbiter'] as $k) {
                if (isset($s[$k])) {
                    $this->assertTrue($reg->hasModel($s[$k]), "{$stage}.{$k} 引用了未声明的模型 {$s[$k]}");
                }
            }
            foreach (['fallback', 'escalate'] as $k) {
                foreach ((array) ($s[$k] ?? []) as $m) {
                    $this->assertTrue($reg->hasModel($m), "{$stage}.{$k} 引用了未声明的模型 {$m}");
                }
            }
            $this->assertNotEmpty($reg->candidates($stage), "阶段 {$stage} 没有候选");
        }
    }

    public function test_reviewer_is_from_a_different_provider_than_primary(): void
    {
        $reg = new ModelRegistry;
        foreach ($reg->stages() as $stage) {
            $s = $reg->stage($stage);
            if (! isset($s['reviewer'])) {
                continue;
            }
            $this->assertNotSame($reg->spec($s['primary'])->provider, $reg->spec($s['reviewer'])->provider, "{$stage} 的 reviewer 必须换一家厂商");
        }
    }
}
