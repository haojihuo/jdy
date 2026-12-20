<?php

namespace Tests\Feature\Plan;

use App\Domain\Expert\PlainReply;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Turn\TurnNarrator;
use App\Domain\Requirements\FieldsStageRequirements;
use App\Models\AiGenMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 计划模式修复复测 20261217 的几句话：N8 收尾、N9 回合里记着的提示词不算客户原话、N10 打印样式写明哪张单。
 */
class Session40RetestTextTest extends TestCase
{
    use RefreshDatabase;

    public function test_n9_prompt_logged_in_the_turn_is_not_what_the_customer_said(): void
    {
        $s = app(SessionService::class)->create(7, 42, '门店巡检整改管理', SessionMode::Studio);
        $base = ['session_id' => $s->id, 'stage' => 'precheck', 'kind' => 'say', 'turn_id' => 'turn-n9'];
        // 会话 40 #2882：发给模型的提示词，role=user 但不是对话
        AiGenMessage::query()->create($base + ['role' => 'user', 'is_conversation' => false, 'content' => "当前系统：门店巡检整改管理\n\n栏目树：表单、字段、栏目"]);
        $reply = AiGenMessage::query()->create($base + ['role' => 'system', 'is_conversation' => true,
            'content' => '整改完了自动生成复查单，平台能做，但要在发布后到表单的「生成规则」里设成流程结束后自动生成。']);

        $out = PlainReply::present($reply, (string) $reply->content);
        $this->assertStringNotContainsString('表单', $out['content']);
        $this->assertStringContainsString('到单据的「生成规则」里', $out['content']);
    }

    public function test_n8_published_system_is_told_to_sync_not_publish(): void
    {
        $this->assertStringNotContainsString('可以发布了', TurnNarrator::pipelineDone(4, 0, 3, true, true));
        $this->assertStringContainsString('同步到系统', TurnNarrator::pipelineDone(4, 0, 3, true, true));
        $this->assertStringContainsString('可以发布了', TurnNarrator::pipelineDone(4, 0, 3, true));
    }

    public function test_n8_no_missing_line_for_a_synonym_or_an_auto_create_clause(): void
    {
        $said = '巡检单里的整改期限挪到整改单里，再加个复查单，整改完了自动生成复查单，店名都改成从门店档案里选，巡检单的备注删了';
        $item = static fn (string $field, ?string $source, ?string $control): array => ['field' => $field, 'quote' => $said, 'form' => null,
            'control' => $control, 'source' => $source, 'options' => []];
        $bp = Blueprint::fromArray(json_decode((string) file_get_contents(base_path('tests/Fixtures/plan/session40b/blueprint-546.json')), true));
        $req = new FieldsStageRequirements(['items' => [$item('店名', '门店档案', 'select_data'), $item('整改完了', null, 'select'), $item('复查费用', null, 'number')]], $bp);

        $text = $req->summary(['frm_recheck']);
        $this->assertStringNotContainsString('「店名」', $text);
        $this->assertStringNotContainsString('「整改完了」', $text);
        $this->assertStringContainsString('「复查费用」', $text, '真没有的照样说');
    }
}
