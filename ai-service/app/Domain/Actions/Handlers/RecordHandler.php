<?php

namespace App\Domain\Actions\Handlers;

use App\Domain\Actions\ActionHandler;
use App\Domain\Actions\ActionOutcome;
use App\Domain\Actions\ActionRefused;
use App\Domain\Actions\Data\PublishedForms;
use App\Domain\Actions\Data\RecordPlanner;
use App\Domain\Actions\PendingAction;
use App\Models\AiGenSession;

/**
 * 执行业务数据的新增 / 修改 / 删除。
 *
 * 整体核对（不过就一条都不动）：系统和表单还在、字段没变过、操作人现在还有权限。
 * 逐条核对（不过就跳过这一条并说明）：记录还在他的可见范围里、没进审批、和预览时一模一样。
 */
class RecordHandler implements ActionHandler
{
    private const CHANGED = '预览之后被改动过，没有动它。请重新说一遍，我按最新内容列给你确认';

    public function __construct(private readonly PublishedForms $forms, private readonly RecordPlanner $planner) {}

    public function kinds(): array
    {
        return [PendingAction::RECORD_CREATE, PendingAction::RECORD_UPDATE, PendingAction::RECORD_DELETE];
    }

    public function execute(PendingAction $action, AiGenSession $session, callable $progress): ActionOutcome
    {
        $p = $action->payload_json;
        $records = is_array($p['records'] ?? null) ? array_values($p['records']) : [];
        if ($records === [] || count($records) > RecordPlanner::MAX_RECORDS) {
            throw new ActionRefused('这次操作的内容不完整，没有执行。请把要求再说一遍。');
        }
        $this->planner->assertNotDelegated();

        $form = $this->forms->byKey($session, (string) ($p['form_key'] ?? ''));
        if ($form === null || (int) $session->target_system_app_id !== (int) ($p['system_id'] ?? 0) || $form['column_id'] !== (int) ($p['column_id'] ?? 0)) {
            throw new ActionRefused('这张表单已经不在正式系统里了，没有执行。');
        }
        $ctx = $this->planner->open($session, (int) $action->user_id, $form);
        if ($ctx['definition_id'] !== (int) ($p['definition_id'] ?? 0) || $ctx['schema']->fingerprint() !== (string) ($p['schema'] ?? '') || $form['flow'] !== (bool) ($p['flow'] ?? false)) {
            throw new ActionRefused('这张表单的字段在预览之后改过，没有执行。请把要求再说一遍，我按新的表单重新列给你确认。');
        }
        $create = $action->kind === PendingAction::RECORD_CREATE;
        if ($create ? ! $ctx['access']->canCreate : ! ($ctx['access']->canRead && $ctx['access']->canMutate)) {
            throw new ActionRefused("你现在没有操作「{$form['name']}」数据的权限，没有执行。请联系系统管理员开通后再试。");
        }

        $outcome = ActionOutcome::batch();
        foreach ($records as $i => $record) {
            $title = (string) ($record['title'] ?? '第 '.($i + 1).' 条');
            try {
                $create
                    ? $ctx['client']->create($ctx['definition_id'], is_array($record['values'] ?? null) ? $record['values'] : [], (bool) ($p['draft'] ?? true), 'ai-action-'.$action->id.'-'.$i)
                    : $this->change($ctx, $action->kind, $record, is_array($p['changes'] ?? null) ? $p['changes'] : []);
                $outcome->add($title, true, $create && ($p['draft'] ?? true) ? '已存成草稿' : '');
            } catch (ActionRefused $e) {
                $outcome->add($title, false, $e->getMessage());
            }
            $progress($outcome->toArray());
        }

        return $outcome;
    }

    /**
     * @param  array<string, mixed>  $ctx
     * @param  array{id?: string, title?: string, print?: string}  $record
     * @param  array<string, mixed>  $changes
     */
    private function change(array $ctx, string $kind, array $record, array $changes): void
    {
        $id = (string) ($record['id'] ?? '');
        $now = $ctx['client']->detail($ctx['definition_id'], $id);
        if ($now === null) {
            throw new ActionRefused('这条记录已经不在了，或者你现在看不到它');
        }
        if (RecordPlanner::locked($ctx['form']['flow'], $now)) {
            throw new ActionRefused('预览之后提交了审批或已归档，没有动它');
        }
        if (! hash_equals((string) ($record['print'] ?? ''), RecordPlanner::fingerprint($now))) {
            throw new ActionRefused(self::CHANGED);
        }

        $kind === PendingAction::RECORD_DELETE
            ? $ctx['client']->delete($ctx['definition_id'], $id)
            : $ctx['client']->update($ctx['definition_id'], $id, $changes, (string) ($now['updated_at'] ?? ''));
    }
}
