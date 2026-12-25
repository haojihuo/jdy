<?php

namespace Tests\Unit;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\DocRules\RuleCondition;
use App\Domain\Generation\Publishing\PublishGap;
use App\Domain\Generation\Publishing\SkipBroken;
use App\Models\AiGenImportRun;
use Tests\TestCase;

/** 去两头的中文标点时不能把汉字切坏（trim / rtrim 按字节削的老问题） */
class TrimPunctuationTest extends TestCase
{
    private const TAILS = ['一', '最', '需', '退', '检', '位', '完', '上', '下', '型', '项'];

    /** GB2312 一级常用汉字，3755 个 */
    private static function hanzi(): array
    {
        $out = [];
        for ($r = 0xB0; $r <= 0xD7; $r++) {
            for ($c = 0xA1; $c <= 0xFE; $c++) {
                $ch = @iconv('GB2312', 'UTF-8', chr($r).chr($c));
                $ch === false || $ch === '' || $out[] = $ch;
            }
        }

        return $out;
    }

    public function test_hanzi_list_is_complete(): void
    {
        $this->assertCount(3755, array_unique(self::hanzi()));
    }

    private static function gap(string ...$messages): string
    {
        $run = new AiGenImportRun;
        $run->error_json = array_map(static fn (string $m): array => ['message' => $m, 'remote_code' => AiGenImportRun::PLAN_LIMIT, 'kind' => 'soft'], $messages);

        return (new \ReflectionMethod(PublishGap::class, 'planGap'))->invoke(null, $run, 'sync')['message'];
    }

    private static function skip(string $message): string
    {
        $issue = ['level' => 'error', 'message' => $message, 'locator' => ['column_key' => 'f1', 'artifact_kind' => 'print_template', 'artifact_index' => 0]];

        return SkipBroken::plan(Blueprint::fromArray(['print_templates' => [['name' => '单据', '__columnKey' => 'f1']], 'precheck' => ['issues' => [$issue, $issue]]]))[0]['reason'];
    }

    public function test_plan_gap_message(): void
    {
        foreach ([...self::TAILS, ...self::hanzi()] as $c) {
            $this->assertStringContainsString('没有建：'.$c.'报表'.$c.'；第二项'.$c.'。升级之后', self::gap($c.'报表'.$c, '第二项'.$c.'。'));
        }
        $this->assertStringContainsString('没有建：。升级之后', self::gap(''));
        $this->assertNotFalse(json_encode(self::gap("坏\xE4。")));
    }

    public function test_skip_broken_reason(): void
    {
        foreach ([...self::TAILS, ...self::hanzi()] as $c) {
            foreach (['', '。'] as $end) {
                $this->assertSame($c.'模板'.$c.'，等 2 处。', self::skip($c.'模板'.$c.$end));
            }
        }
        $this->assertSame('，等 2 处。', self::skip(''));
        $this->assertNotFalse(json_encode(self::skip("坏\xE4。")));
    }

    public function test_condition_core(): void
    {
        $same = 0;
        foreach ([...self::TAILS, ...self::hanzi()] as $c) {
            $bare = RuleCondition::core($c.'货物'.$c);
            $this->assertTrue(mb_check_encoding($bare, 'UTF-8'), $c);
            // 除了程序本来就要去掉的引导词和语气词（说 / 是 / 有 / 时 / 了 / 的…），一个字都不能少
            $plain = preg_match('/[说映得嫌诉选是为现有时了的啦呢吗]/u', $c) !== 1;
            if ($plain) {
                $this->assertSame($c.'货物'.$c, $bare);
                $same++;
            }
            foreach (['「'.$c.'货物'.$c.'」', ' "'.$c.'货物'.$c."' "] as $quoted) {
                $got = RuleCondition::core($quoted);
                $this->assertTrue(mb_check_encoding($got, 'UTF-8'), $c);
                $plain && $this->assertSame($bare, $got);
            }
        }
        $this->assertGreaterThan(3700, $same);
        $this->assertSame('', RuleCondition::core(''));
        $this->assertSame('花蔫', RuleCondition::core('配送签收时客户说花蔫了'));
        $this->assertTrue(mb_check_encoding(RuleCondition::core("坏\xE4货物"), 'UTF-8'));
    }
}
