<?php

namespace Tests\Feature\Plan;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\Llm\ModelHealth;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\Fixtures\plan\InspectionFixture;

/**
 * 计划模式 Feature 测试的公共场景：一个就绪的「门店巡检」会话 + 一份待确认的方案。
 */
trait PlanWorld
{
    protected FakeDeepSeekClient $llm;

    protected function bootPlanWorld(): void
    {
        ModelHealth::forgetMemo();
        Storage::fake('local');
        config(['ai_models.providers.kimi.api_key' => '', 'ai_models.providers.zhipu.api_key' => '']);
        $this->llm = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->llm);
    }

    protected function headers(int $company = 7, int $user = 42): array
    {
        return ['X-Company-Id' => (string) $company, 'X-User-Id' => (string) $user];
    }

    protected function readySession(int $company = 7, int $user = 42, bool $published = false): AiGenSession
    {
        $sessions = app(SessionService::class);
        $s = $sessions->create($company, $user, '门店巡检', SessionMode::Studio);
        $outline = Blueprint::fromArray(['app' => ['name' => '门店巡检'], 'modules' => [['key' => 'insp', 'name' => '巡检']], 'columns' => InspectionFixture::columns()]);
        foreach ([Stage::Clarify, Stage::Outline] as $stage) {
            $sessions->beginGeneration($s, $stage);
            $sessions->completeGeneration($s, $stage, $outline, $user);
            $sessions->confirmStage($s, $user);
        }
        $sessions->beginGeneration($s, Stage::Fields);
        $sessions->completeGeneration($s, Stage::Fields, InspectionFixture::base(), $user);
        $s->refresh()->update(['phase' => ($published ? SessionPhase::Published : SessionPhase::Ready)->value] + ($published ? ['target_system_app_id' => 900] : []));
        if ($published) {
            $s->refresh()->update(['published_blueprint_id' => (int) app(\App\Domain\Generation\Blueprint\BlueprintRepository::class)->latestRecord($s)->id]);
        }

        return $s->refresh();
    }

    /** 原型例子的方案：删巡检单的「备注」（整改单的「巡检备注」从它带 → 会失效） */
    protected function proposalDroppingRemark(AiGenSession $s, int $version = 1): AiGenProposal
    {
        return $this->proposal($s, [['op' => 'remove_field', 'formKey' => 'col_inspect', 'fieldId' => 'fld_ins_remark']], '巡检单不要备注了', $version);
    }

    /** 没有会失效项的方案：给复查用的整改单加一项 */
    protected function proposalAddingField(AiGenSession $s): AiGenProposal
    {
        return $this->proposal($s, [['op' => 'add_field', 'formKey' => 'col_fix', 'afterFieldId' => 'fld_fix_cost',
            'field' => ['key' => 'fix_photo', 'label' => '整改后照片', 'type' => 'image_upload', 'required' => false]]], '整改单加一张整改后照片');
    }

    protected function proposal(AiGenSession $s, array $ops, string $summary, int $version = 1): AiGenProposal
    {
        $this->travel(1)->seconds();

        return AiGenProposal::query()->create([
            'session_id' => $s->id,
            'version' => $version,
            'status' => AiGenProposal::STATUS_PENDING,
            'instruction' => $summary,
            'analysis_json' => ['analysis' => '我理解您的意思是：'.$summary.'。', 'assumptions' => []],
            'plan_json' => ['summary' => $summary, 'items' => [['title' => $summary, 'detail' => '']]],
            'ops_json' => $ops,
            'questions_json' => [],
            'created_by' => 42,
        ]);
    }

    protected function proposalJson(string $summary, array $ops): array
    {
        return ['analysis' => '我理解您的意思是：'.$summary.'。', 'assumptions' => [], 'questions' => [],
            'plan' => ['summary' => $summary, 'items' => [['title' => $summary, 'detail' => '']]], 'ops' => $ops];
    }

    protected function base(int $session, int $proposal): string
    {
        return "/api/v1/ai/sessions/{$session}/proposals/{$proposal}";
    }
}
