<?php

namespace Tests\Unit;

use App\Evals\CaseScorer;
use App\Llm\ChatResponse;
use Tests\Feature\Pm\FakeWorld;
use Tests\TestCase;

class CaseScorerTest extends TestCase
{
    private function resp(string $content): ChatResponse
    {
        return new ChatResponse('p', 'm', $content, null, [], 'stop', ['prompt_tokens' => 1, 'completion_tokens' => 1, 'reasoning_tokens' => 0, 'cached_tokens' => 0], 1, 1);
    }

    public function test_contains_and_max_chars(): void
    {
        $s = (new CaseScorer)->score(['contains' => ['2'], 'max_chars' => 8], $this->resp('2'));
        $this->assertSame(1.0, $s['score']);
        $s = (new CaseScorer)->score(['contains' => ['安全员', '班组长'], 'max_chars' => 3], $this->resp('安全员在场'));
        $this->assertSame(0.25, $s['score']); // contains 0.5, max_chars 0
    }

    public function test_json_keys_and_path_with_fences(): void
    {
        $s = (new CaseScorer)->score(['json_keys' => ['roles'], 'json_path' => ['roles.0.name' => '安全员']], $this->resp("```json\n{\"roles\":[{\"name\":\"安全员\"}]}\n```"));
        $this->assertSame(1.0, $s['score']);
        $this->assertTrue($s['metrics']['json_valid']);
        $s = (new CaseScorer)->score(['json_keys' => ['roles']], $this->resp('not json'));
        $this->assertSame(0.0, $s['score']);
    }

    public function test_proto_lint_scores_clean_whitelisted_files(): void
    {
        $good = FakeWorld::goodPage('src/pages/Hazards.vue');
        $json = fn (array $files): string => json_encode(['files' => $files], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $s = (new CaseScorer)->score(['proto_lint' => ['path' => 'files']], $this->resp($json([['path' => 'src/pages/Hazards.vue', 'content' => $good]])));
        $this->assertSame(1.0, $s['score']);
        $this->assertSame('1/1', $s['metrics']['proto_lint']);
        // 一个干净页 + 一个带 axios 的组件 + 一个白名单外路径 → 1/3
        $s = (new CaseScorer)->score(['proto_lint' => ['path' => 'files']], $this->resp($json([
            ['path' => 'src/pages/Hazards.vue', 'content' => $good],
            ['path' => 'src/components/Bad.vue', 'content' => "<script setup lang=\"ts\">\nimport axios from 'axios';\n</script>\n<template><div/></template>"],
            ['path' => 'src/hs/api.ts', 'content' => 'x'],
        ])));
        $this->assertEqualsWithDelta(0.333, $s['score'], 0.001);
        $this->assertContains('src/components/Bad.vue:no-axios', $s['metrics']['proto_problems']);
        $this->assertContains('path:src/hs/api.ts', $s['metrics']['proto_problems']);
        // 没有页面文件 → 0
        $s = (new CaseScorer)->score(['proto_lint' => ['path' => 'files']], $this->resp($json([['path' => 'src/components/A.vue', 'content' => "<script setup lang=\"ts\"></script>\n<template><div/></template>"]])));
        $this->assertSame(0.0, $s['score']);
    }

    public function test_regex_and_not_contains(): void
    {
        $s = (new CaseScorer)->score(['regex' => ['/^\d+$/'], 'not_contains' => ['抱歉']], $this->resp('42'));
        $this->assertSame(1.0, $s['score']);
        $s = (new CaseScorer)->score(['not_contains' => ['抱歉']], $this->resp('抱歉，我不能'));
        $this->assertSame(0.0, $s['score']);
    }

    public function test_coverage_forbidden_and_items(): void
    {
        $json = '{"questions":[{"checklist_key":"org.scope","question":"整改人看谁的？","why":"数据范围"},{"checklist_key":"flow.deadline","question":"整改期限？","why":""}]}';
        $s = (new CaseScorer)->score([
            'coverage_groups' => [['数据范围', '本部门'], ['期限', '时限'], ['移动端', '手机']],
            'forbidden_groups' => [['GB/T 33000 是什么'], ['竞品']],
            'min_items' => ['path' => 'questions', 'n' => 2],
            'items_have' => ['path' => 'questions', 'keys' => ['checklist_key', 'question', 'why']],
        ], $this->resp($json));
        $this->assertSame('2/3', $s['metrics']['coverage']);
        $this->assertSame(['移动端'], $s['metrics']['missed']);
        $this->assertSame(0, $s['metrics']['forbidden_violations']);
        $this->assertSame('2/2', $s['metrics']['items']);
        $this->assertSame('1/2', $s['metrics']['items_have']);   // 第二问 why 为空
        $this->assertEqualsWithDelta((2 / 3 + 1 + 1 + 0.5) / 4, $s['score'], 0.001);
    }

    public function test_quotes_in_source_and_refs_allowed(): void
    {
        $case = ['source' => "5.5.2 企业应对隐患进行分级，分为一般事故隐患和重大事故隐患。\n5.5.3 重大事故隐患应制定治理方案。"];
        $json = '{"claims":[{"claim":"a","quote":"企业应对隐患进行分级，分为一般事故隐患和重大事故隐患"},{"claim":"b","quote":"重大事故隐患应制定治理方案"},{"claim":"c","quote":"这句原文里没有，是编的"}]}';
        $s = (new CaseScorer)->score(['quotes_in_source' => ['path' => 'claims.*.quote']], $this->resp($json), $case);
        $this->assertSame('2/3', $s['metrics']['quotes_in_source']);
        $this->assertEqualsWithDelta(2 / 3, $s['score'], 0.001);

        $md = "## 1. 目标与范围\n- 隐患闭环 [FL-01]\n- 角色 [RL-01] [RL-02]\n- 编造 [PG-09]";
        $s = (new CaseScorer)->score([
            'text_path' => 'markdown',
            'regex' => ['/## 1\. 目标与范围/u'],
            'refs_allowed' => ['pattern' => '/\[((?:RL|EN|FL|PG)-\d{2})\]/u', 'allowed' => ['FL-01', 'RL-01', 'RL-02']],
        ], $this->resp(json_encode(['markdown' => $md, 'data' => []], JSON_UNESCAPED_UNICODE)));
        $this->assertSame('3/4', $s['metrics']['refs_valid']);
        $this->assertSame('1/1', $s['metrics']['regex']);
        // text_path 缺失 → 记 0 分一项
        $s = (new CaseScorer)->score(['text_path' => 'markdown', 'regex' => ['/x/']], $this->resp('{"data":{}}'));
        $this->assertTrue($s['metrics']['text_path_missing']);
        $this->assertSame(0.0, $s['score']);
    }
}
