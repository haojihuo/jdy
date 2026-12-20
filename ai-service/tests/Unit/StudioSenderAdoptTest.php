<?php

namespace Tests\Unit;

use App\Domain\Generation\Turn\StudioSender;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;

/** 追问卡片下的「都行 / 你看着办」都算按推荐来 */
class StudioSenderAdoptTest extends TestCase
{
    private function adopt(string $text): bool
    {
        $re = (new ReflectionClassConstant(StudioSender::class, 'ADOPT'))->getValue();
        $short = trim(preg_replace('/[\s\p{P}]+/u', '', $text) ?? $text);

        return preg_match($re, $short) === 1;
    }

    public function test_casual_agreement_counts_as_adopt(): void
    {
        foreach (['都行', '都行吧。', '你看着办', '你看着办吧', '随便', '听你的', '都好', '你看着来', '就按你推荐的来', '都按推荐来吧'] as $text) {
            $this->assertTrue($this->adopt($text), $text);
        }
    }

    public function test_real_requirements_are_not_adopt(): void
    {
        foreach (['都行，再加一个复查人', '我要加个整改期限', '不行'] as $text) {
            $this->assertFalse($this->adopt($text), $text);
        }
    }
}
