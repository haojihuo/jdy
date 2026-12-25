<?php

namespace App\Extensions\Build;

use App\Extensions\ToolTrial;
use App\Extensions\TrialGate;
use App\Models\AiTool;
use App\Models\AiToolRun;
use App\Models\AiToolVersion;
use App\Tools\Definition\ToolDefinition;
use App\Tools\Definition\ToolDefinitionException;
use App\Tools\Runtime\ToolResult;
use Illuminate\Support\Collection;

/** 把会话变成页面要的样子（契约 product/76 第 4.1、4.2 节） */
class BuildPresenter
{
    public function __construct(private readonly ToolCard $cards, private readonly TrialGate $gate) {}

    /** 列表里的一条 @return array<string, mixed> */
    public static function brief(BuildSession $s): array
    {
        return [
            'id' => (int) $s->id, 'rev' => (int) $s->rev, 'status' => $s->status, 'stage' => $s->stage, 'busy' => $s->busy(),
            'origin' => $s->origin, 'title' => $s->title, 'tool_id' => $s->tool_id, 'updated_at' => $s->updated_at?->toDateTimeString(),
        ];
    }

    /** @return array<string, mixed> */
    public function full(BuildSession $s, bool $canGrant): array
    {
        $turns = BuildTurn::query()->where('session_id', $s->id)->orderBy('seq')->get();
        $tool = $s->tool_id === null ? null : AiTool::query()->where('company_id', $s->company_id)->whereKey($s->tool_id)->first();
        $def = $tool === null ? null : $this->definition($s, $tool);
        $meta = $s->metaArray();
        $card = $tool === null || $def === null ? null
            : $this->cards->of($tool, $def, $s->target, (array) ($meta['card']['changes'] ?? []), (array) ($meta['card']['added'] ?? []), $canGrant);
        $active = $s->status === BuildSession::ACTIVE;
        $free = $active && ! $s->busy();
        $simple = $def !== null && in_array($def->logic->mode, ['prompt', 'ocr'], true);
        $trialPoints = round((float) $turns->where('kind', 'trial')->sum('points'), 4);

        return array_merge(self::brief($s), [
            'tool_version' => (int) ($tool?->version ?? 0),
            'points' => ['build' => round((float) $s->points - $trialPoints, 4), 'trial' => $trialPoints, 'total' => round((float) $s->points, 4)],
            'next_cost' => [
                // 说什么都可能要调模型（证照类说得不清楚、或者改口用平台 AI），不能先许诺不扣点
                'message' => null,
                'trial' => $active ? ($card['price']['points'] ?? null) : null,
            ],
            'target' => $s->target,
            'turns' => $turns->map(static fn (BuildTurn $t): array => [
                'id' => (int) $t->id, 'role' => $t->role, 'kind' => $t->kind, 'text' => $t->text, 'payload' => $t->payload,
                'points' => (float) $t->points, 'at' => $t->created_at?->toDateTimeString(),
            ])->all(),
            'asks' => $active ? array_values((array) $s->pending_asks) : [],
            'card' => $card,
            'trial' => $tool === null || $def === null ? null : $this->trial($s, $tool, $def, $turns, $meta),
            'can' => [
                'message' => $free,
                'trial' => $free && $simple && ($card['consent']['ok'] ?? false),
                'publish' => $free && $tool !== null && $def !== null && $this->gate->state($tool)['ok'],
            ],
            'blocked' => $active ? ($meta['last_error'] ?? $this->consentBlock($card)) : null,
        ]);
    }

    /** @return array{code: string, message: string}|null */
    private function consentBlock(?array $card): ?array
    {
        return $card === null || $card['consent']['ok'] ? null
            : ['code' => 'EXT_CONSENT_REQUIRED', 'message' => '要先由企业超级管理员同意把'.(str_contains($card['provider']['text'], '照片') ? '照片' : '内容').'发给识别服务'];
    }

    /** 用现成的、已经发布的：看在用的那一版；还在做的看草稿 */
    private function definition(BuildSession $s, AiTool $tool): ?ToolDefinition
    {
        $raw = $s->status === BuildSession::PUBLISHED ? AiToolVersion::definitionOf((int) $tool->id, (int) $tool->version) : null;
        try {
            $def = ToolDefinition::fromArray((array) ($raw ?? $tool->draft));

            return $def->outputs === [] ? null : $def;
        } catch (ToolDefinitionException) {
            return null;
        }
    }

    /**
     * 最近一次试跑。
     *
     * @param  Collection<int, BuildTurn>  $turns
     * @return array<string, mixed>|null
     */
    private function trial(BuildSession $s, AiTool $tool, ToolDefinition $def, Collection $turns, array $meta): ?array
    {
        if (is_array($meta['failed_trial'] ?? null)) {
            return ['run_id' => null, 'status' => 'failed', 'confirmed' => false, 'stale' => false] + $meta['failed_trial'];
        }
        $run = $s->last_run_id === null ? null : AiToolRun::query()->where('company_id', $s->company_id)->where('tool_id', $tool->id)->whereKey($s->last_run_id)->first();
        if ($run === null) {
            return null;
        }
        $turn = $turns->last(static fn (BuildTurn $t): bool => $t->kind === 'trial' && (int) ($t->payload['run_id'] ?? 0) === (int) $run->id);
        $wasJudged = array_flip(array_filter((array) ($run->outputs['judgement'] ?? []), 'is_string'));
        $result = ToolResult::fromRun($run)->toArray();
        $judgement = array_map(static fn (string $k): bool => isset($wasJudged[$k]), array_combine(array_keys($result['outputs']), array_map('strval', array_keys($result['outputs']))));

        return $result + [
            'tool_id' => (int) $tool->id, 'tool_version' => (int) $run->tool_version,
            'judgement' => (object) $judgement, 'must_confirm' => $wasJudged !== [],
            'status' => 'succeeded', 'inputs' => (object) ($turn?->payload['inputs'] ?? []),
            'confirmed' => ToolTrial::query()->whereNull('revoked_at')->where('run_id', $run->id)->exists(),
            'stale' => ! TrialGate::fits((array) $run->context, $tool),
            'at' => $run->created_at?->toDateTimeString(),
        ];
    }
}
