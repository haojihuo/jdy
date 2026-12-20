<?php

namespace Tests\Unit;

use App\Billing\Points;
use App\Infrastructure\DeepSeek\TokenUsage;
use PHPUnit\Framework\TestCase;

/** token → 点数：1 点 = 1,000 token，按模型正则加权 */
class PointsTest extends TestCase
{
    public function test_default_multiplier_is_one_and_points_scale_by_tokens_per_point(): void
    {
        $points = new Points(1000, ['/reasoner/i' => 4.0, '/^deepseek-v4-pro/i' => 2.0]);

        $this->assertSame(1.0, $points->multiplier('deepseek-v4-flash'));
        $this->assertSame(4.0, $points->multiplier('deepseek-reasoner'));
        $this->assertSame(2.0, $points->multiplier('deepseek-v4-pro'));

        $usage = new TokenUsage(promptTokens: 1200, completionTokens: 300, totalTokens: 1500);
        $this->assertSame(1.5, $points->calculate($usage, 'deepseek-v4-flash'));
        $this->assertSame(6.0, $points->calculate($usage, 'deepseek-reasoner'));
    }

    public function test_small_calls_keep_fractions_instead_of_rounding_up(): void
    {
        $points = new Points(1000, []);
        $usage = new TokenUsage(promptTokens: 80, completionTokens: 40, totalTokens: 120);

        // 问数一轮有十几次几百 token 的小调用，按次向上取整会把账算贵十倍
        $this->assertSame(0.12, $points->calculate($usage, 'x'));
    }

    public function test_cache_hit_prompt_tokens_are_discounted(): void
    {
        $points = new Points(1000, [], 0.25);
        // 6,000 prompt 里 4,000 命中缓存 + 200 completion：2,000 + 4,000×0.25 + 200 = 3,200 token → 3.2 点
        $usage = new TokenUsage(promptTokens: 6000, completionTokens: 200, totalTokens: 6200, cacheHitTokens: 4000);

        $this->assertSame(3.2, $points->calculate($usage, 'deepseek-v4-flash'));
        $this->assertSame(3200, $points->billableTokens($usage));

        // 权重 1 = 不打折；cache_hit 不会超过 prompt
        $this->assertSame(6.2, (new Points(1000, [], 1.0))->calculate($usage, 'x'));
        $odd = new TokenUsage(promptTokens: 100, completionTokens: 0, totalTokens: 100, cacheHitTokens: 999);
        $this->assertSame(0.025, (new Points(1000, [], 0.25))->calculate($odd, 'x'));
    }

    public function test_bad_regex_is_ignored(): void
    {
        $points = new Points(1000, ['not-a-regex' => 9.0, '/flash/' => 0.5]);

        $this->assertSame(0.5, $points->multiplier('deepseek-v4-flash'));
        $this->assertSame(1.0, $points->multiplier('glm-4.6'));
    }
}
