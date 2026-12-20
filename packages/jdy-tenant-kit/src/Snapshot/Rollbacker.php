<?php

namespace Jdy2\TenantKit\Snapshot;

use Jdy2\TenantKit\Merge\ProductionStateReader;
use Jdy2\TenantKit\Merge\ProductionWriter;
use Jdy2\TenantKit\Reader\TenantReader;
use Jdy2\TenantKit\Merge\UndoCapableWriter;
use Jdy2\TenantKit\Merge\WriteFailure;

/**
 * 逆序补偿（P5 §3.5「回滚」、product/04 §3.7）：按 MergeApplier 的 journal 倒着执行每条的反操作。
 * 只回配置不回数据；补偿不了的照实记进 incomplete（状态落 rollback_incomplete，进平台残留清理队列），不谎报。
 *
 * 第二批（W1）：
 *  - 写口实现了 UndoCapableWriter 时，「表单另存的那一版」直接删掉（没被数据引用、且仍是最新一版时），
 *    「被删的打印模板」按原 id 恢复，回滚后与发布前快照逐对象一致；写口不支持或接口不在（404/405）时退回原做法。
 *  - 结果多给 incomplete_entries：每条撤不掉的补偿记录原样带回（含 journal 条目），
 *    partner-service 据此建「残留清理队列」，平台双人确认后用 undoEntry() 单条重试。
 *
 * XB2（RB2 P1-3）：撤之前先核对生产现状——企业在发布之后自己改过的对象不覆盖、不删除，抛 IncompleteUndo 进残留队列由人工确认：
 *  - form_published：现在的发布范围 ≠ 发布时写进去的（new_scopes）→ 跳过（不论严格与否）；
 *  - flow_enabled / page_published：现在启用的审批流版本 / 钉住的页面定义已不是发布写的那个 → 跳过；
 *  - $strict（残留重试、平台放弃的发布整次回滚——都可能在几天到几周以后才执行）另加：
 *      column_created 栏目里已有数据 → 跳过（不软删）；form_published 补偿记录没有 new_scopes 或写口读不了现状 → 跳过（无法核对就不动）。
 *    企业自己发起的回滚（验收期内、企业明确要撤）不加严格项：新栏目照旧软删（可恢复）。
 */
final class Rollbacker
{
    /**
     * @param  list<array<string, mixed>>  $journal
     * @return array{ok: bool, done: list<string>, incomplete: list<string>, incomplete_entries: list<array{label: string, message: string, entry: array<string, mixed>}>}
     */
    public function rollback(array $journal, ProductionWriter $w, ?callable $log = null, bool $strict = false): array
    {
        $done = [];
        $incomplete = [];
        $entries = [];
        foreach (array_reverse($journal) as $e) {
            try {
                $msg = $this->undoEntry($e, $w, $strict);
                if ($msg !== null) {
                    $done[] = $msg;
                    if ($log) {
                        $log($msg, (string) $e['op']);
                    }
                }
            } catch (\Throwable $x) {
                // WriteFailure（接口失败）、IncompleteUndo（语义上撤不了）、其他异常：一律照实记下，继续撤下一条
                $incomplete[] = $this->label($e).'：'.$x->getMessage();
                $entries[] = ['label' => $this->label($e), 'message' => mb_substr($x->getMessage(), 0, 500), 'entry' => $e];
            }
        }

        return ['ok' => $incomplete === [], 'done' => $done, 'incomplete' => $incomplete, 'incomplete_entries' => $entries];
    }

    /**
     * 撤一条补偿记录：返回做了什么（null = 不需要做），撤不掉抛异常（WriteFailure / IncompleteUndo）。
     * 残留清理队列的「重试」逐条调用它。
     */
    public function undoEntry(array $e, ProductionWriter $w, bool $strict = false): ?string
    {
        $app = (int) ($e['app'] ?? 0);
        switch ($e['op']) {
            case 'app_created':
                if ($w->countAppData($app) > 0) {
                    throw new IncompleteUndo('新建的系统已有业务数据，未删除，请企业确认后手工处理');
                }
                $w->deleteApp($app);

                return '删除新建的系统 #'.$app;
            case 'app_renamed':
                $w->renameApp($app, (string) $e['old']);

                return '系统名改回「'.$e['old'].'」';
            case 'column_created':
                if ($strict && ($n = $w->countColumnData($app, (int) $e['col'])) > 0) {
                    throw new IncompleteUndo('新建的栏目 #'.$e['col'].' 现在已有 '.$n.' 条数据，未删除，请企业确认后手工处理');
                }
                // 软删：即便验收期里录了数据也只是不可见，可恢复
                $w->deleteColumn($app, (int) $e['col']);

                return '软删新建的栏目 #'.$e['col'];
            case 'column_renamed':
                $w->renameColumn($app, (int) $e['col'], (string) $e['old']);

                return '栏目名改回「'.$e['old'].'」';
            case 'column_moved':
                $w->moveColumn($app, (int) $e['col'], $e['old_parent'] !== null ? (int) $e['old_parent'] : null);

                return '栏目 #'.$e['col'].' 移回原位置';
            case 'column_deleted':
                $w->restoreColumn($app, (int) $e['col']);

                return '恢复被删除的栏目 #'.$e['col'];
            case 'definition_saved':
                return $this->undoDefinition($e, $w, $app);
            case 'form_published':
                return $this->undoPublish($e, $w, $app, $strict);
            case 'flow_enabled':
                if ($e['old'] !== null) {
                    $this->assertFlowUnchanged($e, $w, $app);
                    $w->enableApprovalFlow($app, (int) $e['old']);

                    return '重新启用发布前的审批流版本 #'.$e['old'];
                }
                if (! empty($e['col_is_new'])) {
                    return null;
                }
                throw new IncompleteUndo('发布前没有启用中的审批流，平台不允许停用 / 删除启用版本，请企业手工处理');
            case 'print_created':
                $w->deletePrintTemplate($app, (int) $e['tpl']);

                return '删除新建的打印模板 #'.$e['tpl'];
            case 'print_updated':
                $w->updatePrintTemplate($app, (int) $e['tpl'], (string) $e['old_name'], (array) $e['old_body']);

                return '打印模板 #'.$e['tpl'].' 恢复发布前内容';
            case 'print_deleted':
                if ($w instanceof UndoCapableWriter && (int) ($e['tpl'] ?? 0) > 0) {
                    try {
                        $w->restorePrintTemplate($app, (int) $e['tpl']);

                        return '恢复被删除的打印模板「'.$e['name'].'」（原 id #'.$e['tpl'].'）';
                    } catch (WriteFailure $x) {
                        if (! in_array($x->httpStatus, [404, 405], true)) {
                            throw $x;
                        }
                        // 恢复接口还没部署（补丁 57 没打）：退回重建
                    }
                }
                $id = $w->createPrintTemplate($app, (int) $e['col'], (string) $e['name'], (array) $e['body']);

                return '重建被删除的打印模板「'.$e['name'].'」（新 id #'.$id.'）';
            case 'page_published':
                if ($e['old'] !== null) {
                    if (isset($e['new']) && ($cur = $w->publishedPageDefinitionId($app, (int) $e['col'])) !== (int) $e['new']) {
                        throw new IncompleteUndo('页面 #'.$e['col'].' 发布后又换过定义（现在是 #'.($cur ?? '无').'，发布写的是 #'.$e['new'].'），未改回，请企业确认');
                    }
                    $w->publishPage($app, (int) $e['col'], (int) $e['old'], null);

                    return '页面 #'.$e['col'].' 钉回发布前的定义';
                }

                return null;
        }

        throw new IncompleteUndo('未知的补偿类型 '.$e['op']);
    }

    /**
     * 发布范围的反操作（W1，真实服务验证时发现）：
     *  - 新栏目 / G 第一批的老记录（没有 col_is_new 键）：随栏目一起下线，不用处理；
     *  - 已有栏目、发布前有发布配置：用发布前的范围重写；
     *  - 已有栏目、发布前没有发布配置（比如只建了栏目没设计）：删掉发布时新写的那份（补丁 57 的内部口），没有该能力 → 撤不掉。
     */
    private function undoPublish(array $e, ProductionWriter $w, int $app, bool $strict): ?string
    {
        if (! array_key_exists('col_is_new', $e) || ! empty($e['col_is_new'])) {
            return null;
        }
        $col = (int) $e['col'];
        if ($w instanceof ProductionStateReader) {
            // 已经是发布前的样子（上次重试撤到一半、或别人已手工改回）：幂等，不再动
            $cur = $w->currentPublishScopes($app, $col);
            $old = is_array($e['old_scopes'] ?? null) && $e['old_scopes'] !== [] ? TenantReader::normalizeScopes($e['old_scopes']) : null;
            if ($old === null && $cur === null) {
                return '栏目 #'.$col.' 已没有发布配置（无需处理）';
            }
            if ($old !== null && $cur !== null && TenantReader::normalizeScopes($cur) === $old) {
                return '栏目 #'.$col.' 的发布范围已是发布前的样子（无需处理）';
            }
        }
        $this->assertPublishUnchanged($e, $w, $app, $col, $strict);
        if (is_array($e['old_scopes'] ?? null) && $e['old_scopes'] !== []) {
            $w->publishForm($app, $col, $e['old_scopes']);

            return '栏目 #'.$col.' 的发布范围改回发布前';
        }
        if ($w instanceof UndoCapableWriter) {
            try {
                $w->unpublishForm($app, $col);

                return '删除发布时为栏目 #'.$col.' 新写的发布配置';
            } catch (WriteFailure $x) {
                if (! in_array($x->httpStatus, [404, 405], true)) {
                    throw $x;
                }
            }
        }

        throw new IncompleteUndo('发布前这个栏目没有发布配置，发布时新写的那份撤不掉（删除发布配置的接口没部署，补丁 57）');
    }

    /**
     * 表单定义的反操作：
     *  - 新栏目：随栏目一起软删，不用单独处理；
     *  - 能删就删掉发布时另存的那一版（仍是最新一版、没被数据引用）→ 最新定义 id 回到发布前，快照逐对象一致；
     *  - 删不了（验收期里已经用新定义录过数据、之后又被别人另存过、写口不支持）→ 有旧定义就另存一版旧定义（内容回到发布前）；
     *    发布前根本没有定义的已有栏目 → 撤不掉，照实报告进残留清理队列（G 原来这里返回 null，等于漏报）。
     */
    private function undoDefinition(array $e, ProductionWriter $w, int $app): ?string
    {
        $col = (int) $e['col'];
        if (! empty($e['col_is_new'])) {
            return null;
        }
        $def = (int) ($e['def'] ?? 0);
        $why = '';
        if ($w instanceof UndoCapableWriter && $def > 0) {
            if ($w->latestDefinitionId($app, $col) !== $def) {
                $why = '（发布后又有人另存过定义）';
            } else {
                try {
                    if ($w->deleteDefinition($app, $col, $def)) {
                        return '删除发布时另存的表单定义 #'.$def.'（表单 #'.$col.' 回到发布前那一版）';
                    }
                    $why = '（发布后的定义已被数据引用）';
                } catch (WriteFailure $x) {
                    if (! in_array($x->httpStatus, [404, 405], true)) {
                        throw $x;
                    }
                    $why = '（删除定义的接口不可用）';
                }
            }
        }
        if ($e['old_schema'] === null) {
            if (! array_key_exists('col_is_new', $e)) {
                return null; // G 第一批的补偿记录没有 col_is_new：保持原行为（新表单随栏目软删）
            }
            throw new IncompleteUndo('发布前这个栏目没有表单定义，发布时新存的定义 #'.$def.' 撤不掉'.$why);
        }
        $w->createDefinition($app, $col, (array) $e['old_schema']);

        return '表单 #'.$col.' 另存一版发布前的定义'.$why;
    }

    /** 发布后企业改过这一栏目的发布范围 → 不覆盖、不删除（XB2，RB2 P1-3） */
    private function assertPublishUnchanged(array $e, ProductionWriter $w, int $app, int $col, bool $strict): void
    {
        $expected = is_array($e['new_scopes'] ?? null) ? TenantReader::normalizeScopes($e['new_scopes']) : null;
        if (! $w instanceof ProductionStateReader || $expected === null) {
            if ($strict) {
                throw new IncompleteUndo('栏目 #'.$col.' 的补偿记录没有记下发布时写入的范围（或写口读不了生产现状），无法核对企业之后有没有改过，未处理，请人工确认');
            }

            return; // 第二批之前的补偿记录：保持原行为
        }
        $cur = $w->currentPublishScopes($app, $col);
        if ($cur === null || TenantReader::normalizeScopes($cur) !== $expected) {
            throw new IncompleteUndo('栏目 #'.$col.' 发布后企业改过发布范围'.($cur === null ? '（现在没有发布配置）' : '').'，未改回 / 未删除，请人工确认');
        }
    }

    /** 发布后企业又启用了别的审批流版本 → 不把旧版本启用回去 */
    private function assertFlowUnchanged(array $e, ProductionWriter $w, int $app): void
    {
        if (! isset($e['new']) || ! isset($e['col'])) {
            return;
        }
        $cur = $w->activeApprovalFlowId($app, (int) $e['col']);
        if ($cur !== (int) $e['new']) {
            throw new IncompleteUndo('栏目 #'.$e['col'].' 发布后又启用过别的审批流版本（现在是 #'.($cur ?? '无').'，发布启用的是 #'.$e['new'].'），未改回，请企业确认');
        }
    }

    private function label(array $e): string
    {
        return (string) $e['op'].'#'.($e['col'] ?? $e['tpl'] ?? $e['app'] ?? '');
    }
}
