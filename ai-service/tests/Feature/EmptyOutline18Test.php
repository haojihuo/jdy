<?php

namespace Tests\Feature;

use App\Domain\Expert\AnswerLimits;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\GenerationFailedException;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Stages\OutlineService;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\Llm\ModelGateway;
use App\Models\AiExpert;
use App\Models\AiGenMessage;
use App\Models\AiGenSession;
use App\Support\Text;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * F2（2026-12-18）会话 63「确认目录 0 张表单」+ 复测 B1：
 * AnswerLimits::term() 用 PHP trim 按字节剥「、」，把「镗刀」「拉刀」「齿轮滚刀」的「刀」切掉半个，
 * 规划目录的提示词成了坏 UTF-8，json_encode 失败，目录一张没出，前端却照样摆「确认目录」卡。
 * 夹具 tests/Fixtures/f2s63：会话 63 的追问蓝图（bp 646）和 19 条消息，只读导出；模型一律 fake。
 */
class EmptyOutline18Test extends TestCase
{
    use RefreshDatabase;

    public function test_term_keeps_whole_characters(): void
    {
        foreach (['镗刀', '拉刀', '齿轮滚刀', '暂无认证', '锯刀'] as $word) {
            $this->assertSame($word, AnswerLimits::term($word), $word);
        }
        $this->assertSame('镗刀', AnswerLimits::term('镗刀、'));
        $this->assertSame('拉刀', AnswerLimits::term('，拉刀。'));
    }

    public function test_text_trims_by_character(): void
    {
        $this->assertSame('镗刀', Text::trim('、镗刀。', '，,、。/'));
        $this->assertSame('「刀」', Text::rtrim('「刀」。', '。'));
        $this->assertSame('刀具', Text::trim('「刀具」', ' 「」"\''));
        $this->assertSame('刀。', Text::ltrim('、刀。', '、'));
        $this->assertSame('', Text::trim('、、', '、'));
        // 原生 trim 的坑：这里会切坏
        $this->assertFalse(mb_check_encoding(trim('镗刀', '、'), 'UTF-8'));
    }

    public function test_gateway_scrubs_broken_bytes_before_sending(): void
    {
        $broken = "客户没选：镗\xE5\x88、拉\xE5\x88";
        $out = ModelGateway::scrub([['role' => 'user', 'content' => $broken], ['role' => 'system', 'content' => '好的']]);

        $this->assertNotFalse(json_encode($out));
        $this->assertTrue(mb_check_encoding($out[0]['content'], 'UTF-8'));
        $this->assertSame('好的', $out[1]['content']);
    }

    /** 会话 63 原样：采纳 11 题答案后规划目录 —— 每条提示词都是合法 UTF-8，目录有表单 */
    public function test_session_63_answers_plan_a_real_outline(): void
    {
        $bad = [];
        $fake = (new FakeDeepSeekClient)->respondWith(function (array $messages) use (&$bad): array {
            $user = '';
            foreach ($messages as $m) {
                $content = (string) ($m['content'] ?? '');
                if (! mb_check_encoding($content, 'UTF-8') || json_encode($m) === false) {
                    $bad[] = mb_scrub(mb_substr(mb_scrub($content), 0, 80));
                }
                if (($m['role'] ?? '') === 'user') {
                    $user = $content;
                }
            }
            preg_match('/本轮要铺的模块：(.+?)（key=([a-z0-9_]+)）/u', $user, $hit);
            $key = $hit[2] ?? 'misc';
            $name = $hit[1] ?? '其他';

            return ['columns' => [
                ['key' => 'grp_'.$key, 'name' => $name, 'node_type' => 'group', 'parent_key' => null],
                ['key' => 'frm_'.$key.'_1', 'name' => $name.'台账', 'node_type' => 'form', 'parent_key' => 'grp_'.$key, 'module' => $key],
                ['key' => 'frm_'.$key.'_2', 'name' => $name.'审批单', 'node_type' => 'flow_form', 'parent_key' => 'grp_'.$key, 'module' => $key],
            ]];
        });
        $this->app->instance(DeepSeekClient::class, $fake);
        $session = $this->session63();

        $this->app->make(OutlineService::class)->generate($session);

        $this->assertSame([], $bad, '提示词里有坏 UTF-8：'.implode(' | ', $bad));
        $blueprint = $this->app->make(BlueprintRepository::class)->latest($session->refresh());
        $this->assertGreaterThan(5, count($blueprint->formColumns()));
        $this->assertNotSame('failed', $session->status->value);
    }

    /** 不管哪条裁剪规则把目录裁空：退回裁前的推荐清单，并说明 */
    public function test_trimmed_to_nothing_falls_back_to_the_untrimmed_outline(): void
    {
        $session = $this->session63();
        $repo = $this->app->make(BlueprintRepository::class);
        $untrimmed = [['key' => 'grp_a', 'name' => '检验', 'node_type' => 'group', 'parent_key' => null]];
        foreach (range(1, 6) as $i) {
            $untrimmed[] = ['key' => 'frm_'.$i, 'name' => '检验记录'.$i, 'node_type' => 'form', 'parent_key' => 'grp_a'];
        }
        $blueprint = $repo->latest($session)->with('columns', [$untrimmed[0]])->with('outline_scale', ['size' => 'standard']);
        $dropped = [['name' => '检验记录1', 'why' => 'x']];

        $out = $this->keepSome($session, $blueprint, $untrimmed, $dropped);

        $this->assertCount(6, $out->formColumns());
        $this->assertSame([], $dropped);
        $this->assertStringContainsString('先按推荐的 6 张给您', (string) $out->get('outline_scale')['note']);
        $this->assertContains('outline.trim_reverted', array_column((array) $out->get('outline_notes'), 'code'));
    }

    /** 裁前也是空的：不交空目录，记失败 */
    public function test_empty_outline_fails_instead_of_asking_to_confirm(): void
    {
        $session = $this->session63();
        $session->forceFill(['status' => 'generating'])->save();
        $blueprint = $this->app->make(BlueprintRepository::class)->latest($session)->with('columns', []);
        $dropped = [];

        try {
            $this->keepSome($session, $blueprint, [], $dropped);
            $this->fail('空目录应该报错');
        } catch (GenerationFailedException $e) {
            $this->assertStringContainsString('重新规划目录', $e->getMessage().json_encode($e->validation?->toArray() ?? [], JSON_UNESCAPED_UNICODE));
        }
        $this->assertSame('failed', $session->refresh()->status->value);
    }

    private function keepSome(AiGenSession $session, $blueprint, array $untrimmed, array &$dropped)
    {
        $service = $this->app->make(OutlineService::class);
        $method = new \ReflectionMethod($service, 'keepSome');

        return $method->invokeArgs($service, [$session, $blueprint, $untrimmed, null, &$dropped]);
    }

    private function session63(): AiGenSession
    {
        $expert = AiExpert::query()->create(['company_id' => null, 'code' => 'mfg_quality', 'name' => '制造业质量管理专家（QMS）', 'persona' => 'x', 'status' => 'active']);
        $expert->packs()->create(['version' => 1, 'is_current' => true, 'pack_json' => json_decode((string) file_get_contents(resource_path('experts/mfg_quality.json')), true)]);
        $session = $this->app->make(SessionService::class)->create(7, 42, '帮我生成一个QMS管理系统', SessionMode::Studio);
        $session->update(['expert_id' => $expert->id, 'expert_pack_version' => 1, 'routing_json' => ['team' => [
            'lead' => ['expert_id' => $expert->id, 'name' => $expert->name, 'version' => 1], 'members' => [],
        ]]]);
        foreach (json_decode((string) file_get_contents(base_path('tests/Fixtures/f2s63/messages.json')), true) as $m) {
            AiGenMessage::query()->create([
                'session_id' => $session->id, 'stage' => $m['stage'], 'role' => $m['role'], 'kind' => $m['kind'],
                'is_conversation' => (bool) $m['is_conversation'], 'content' => $m['content'], 'payload_json' => $m['payload_json'],
            ]);
        }
        $repo = $this->app->make(BlueprintRepository::class);
        $current = $repo->latest($session->refresh());
        foreach (json_decode((string) file_get_contents(base_path('tests/Fixtures/f2s63/blueprint-646.json')), true) as $key => $value) {
            $current = $current->with($key, $value);
        }
        $repo->confirm($repo->save($session, Stage::Clarify, $current, 'human', 42));
        $session->forceFill(['stage' => Stage::Outline->value])->save();

        return $session->refresh();
    }
}
