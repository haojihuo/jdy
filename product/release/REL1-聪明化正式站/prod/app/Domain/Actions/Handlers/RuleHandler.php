<?php

namespace App\Domain\Actions\Handlers;

use App\Domain\Actions\ActionAccess;
use App\Domain\Actions\ActionHandler;
use App\Domain\Actions\ActionOutcome;
use App\Domain\Actions\ActionRefused;
use App\Domain\Actions\PendingAction;
use App\Domain\Rules\GenerationRule;
use App\Domain\Rules\RuleService;
use App\Models\AiGenSession;
use InvalidArgumentException;

/** 执行生成规则的新增 / 修改 / 启停 / 删除。只动本企业的规则，执行时重新核对管理员身份和规则现状。 */
class RuleHandler implements ActionHandler
{
    public function __construct(private readonly RuleService $rules, private readonly ActionAccess $access) {}

    public function kinds(): array
    {
        return [PendingAction::RULE_CREATE, PendingAction::RULE_UPDATE, PendingAction::RULE_TOGGLE, PendingAction::RULE_DELETE];
    }

    public function execute(PendingAction $action, AiGenSession $session, callable $progress): ActionOutcome
    {
        $companyId = (int) $session->company_id;
        $userId = (int) $action->user_id;
        if (! $this->access->isAdmin($companyId, $userId)) {
            throw new ActionRefused('设置生成规则需要 AI 管理员，你现在没有这个权限，没有执行。');
        }
        $p = $action->payload_json;

        try {
            if ($action->kind === PendingAction::RULE_CREATE) {
                $rule = is_array($p['rule'] ?? null) ? $p['rule'] : [];
                if (GenerationRule::query()->where('company_id', $companyId)->where('title', (string) ($rule['title'] ?? ''))->exists()) {
                    throw new ActionRefused('已经有同名的规则了，没有重复添加。');
                }
                $created = $this->rules->create($companyId, $rule, $userId);

                return ActionOutcome::done("已添加规则「{$created->title}」，以后生成和修改系统时会按它来。", ['rule_id' => (int) $created->id]);
            }

            $rule = GenerationRule::query()->where('company_id', $companyId)->whereKey((int) ($p['rule_id'] ?? 0))->first();
            if ($rule === null) {
                throw new ActionRefused('这条规则已经被删掉了，没有执行。');
            }
            if (! hash_equals((string) ($p['print'] ?? ''), self::fingerprint($rule))) {
                throw new ActionRefused("规则「{$rule->title}」在预览之后被改过，没有执行。请把要求再说一遍，我按最新内容列给你确认。");
            }
            if ($action->kind === PendingAction::RULE_DELETE) {
                $this->rules->delete($rule);

                return ActionOutcome::done("已删除规则「{$rule->title}」。");
            }
            $changes = array_intersect_key(is_array($p['changes'] ?? null) ? $p['changes'] : [], ['type' => 1, 'title' => 1, 'content' => 1, 'params' => 1, 'enabled' => 1]);
            $this->rules->update($rule, $changes, $userId);

            return ActionOutcome::done(match (true) {
                $action->kind !== PendingAction::RULE_TOGGLE => "已修改规则「{$rule->title}」。",
                (bool) $rule->enabled => "已启用规则「{$rule->title}」。",
                default => "已停用规则「{$rule->title}」。",
            }, ['rule_id' => (int) $rule->id]);
        } catch (InvalidArgumentException $e) {
            throw new ActionRefused($e->getMessage());
        }
    }

    public static function fingerprint(GenerationRule $rule): string
    {
        return sha1((string) json_encode($rule->toRule(), JSON_UNESCAPED_UNICODE));
    }
}
