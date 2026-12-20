<?php

namespace Tests\Unit;

use App\Insight\Agent\Intent;
use PHPUnit\Framework\TestCase;

class IntentTest extends TestCase
{
    /** @return list<array{0: string, 1: string}> */
    public static function questions(): array
    {
        return [
            ['你好', Intent::CHAT],
            ['你能做什么？', Intent::CHAT],
            ['今天点检了多少台设备', Intent::LOOKUP],
            ['本月各产线产量排名', Intent::LOOKUP],
            ['设备原值最高的是哪台', Intent::LOOKUP],
            ['列出本周所有异常处理单', Intent::DETAIL],
            ['这周和上周比怎么样', Intent::COMPARE],
            ['本月产量环比', Intent::COMPARE],
            ['为什么冲压线异常这么多', Intent::ANALYSIS],
            ['最近 7 天有什么异常需要我关注的？', Intent::ANALYSIS],
            ['给我一份本周的设备点检周报', Intent::REPORT],
            ['帮我看看二线最近的情况并给点建议', Intent::ANALYSIS],
            // 长句即使带「多少」也不算快速查数
            ['我想了解一下过去三个月每条产线每个月的点检单数量各是多少以及异常情况的分布', Intent::ANALYSIS],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('questions')]
    public function test_classifies_questions(string $question, string $kind): void
    {
        $this->assertSame($kind, Intent::classify($question)->kind, $question);
    }

    public function test_fast_kinds_skip_thinking_unless_configured(): void
    {
        $this->assertFalse(Intent::classify('今天产量多少')->thinking);
        $this->assertTrue(Intent::classify('今天产量多少', fastThinking: true)->thinking);
        $this->assertSame('low', Intent::classify('今天产量多少', fastThinking: true)->effort);
        $this->assertFalse(Intent::classify('你好')->thinking);
        $this->assertFalse(Intent::classify('你好', fastThinking: true)->thinking, '闲聊永远不开思考');
        $this->assertTrue(Intent::classify('为什么')->thinking);
        $this->assertSame('high', Intent::classify('出一份周报')->effort, '报告不用 max：会把输出额度全花在思考上');
    }

    public function test_hint_and_label(): void
    {
        $i = Intent::classify('今天产量多少');
        $this->assertSame('快速查数', $i->label());
        $this->assertStringContainsString('不做环比', $i->hint());
        $this->assertSame(['kind' => 'lookup', 'label' => '快速查数', 'thinking' => false, 'effort' => 'low'], $i->toArray());
    }
}
