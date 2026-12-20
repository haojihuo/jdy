<?php

namespace App\Tasks;

use App\Models\Task;
use Jdy2\TenantKit\Diff\DiffBuilder;
use Jdy2\TenantKit\Lint\Linter;
use Jdy2\TenantKit\Merge\MergeApplier;
use Jdy2\TenantKit\Package\LogicalPackage;
use Jdy2\TenantKit\Snapshot\Rollbacker;
use Jdy2\TenantKit\Support\Ids;

/**
 * delegation_publish（P5 §3.5 发布）：
 *   1 重新 lint（error 不发）→ 2 生产快照 pre_publish（只读）→ 3 MergeApplier 经各服务写接口合并
 *   → 4 关键步骤失败 / 冲突未处理：按已落库的补偿记录**立即自动回滚**，状态 COMPENSATED（或 COMPENSATE_INCOMPLETE）。
 * payload: {origin_company_id, operator_user_id, delegation_id, sandbox_company_id?, base_package, submission_package, reference_only_system_ids[],
 *           options: {hidden_fields_mode, field_overrides, conflict_resolutions, gray_release, reviewer_iam_user_ids}}
 *
 * W1：
 *  - 灰度发布但生产里找不到任何审核人成员时，新栏目只发布给超管（G 原来是按上游默认范围 = 全员），结果里 gray_audience=super_admins，
 *    发布报告标出来，企业确认后自己在发布范围里放开；
 *  - 提交包里指向沙箱企业自己 oss 文件的图片，先复制进生产再合并（OssCopier::toProduction）。
 */
final class DelegationPublishHandler extends BaseHandler implements WritesCompany
{
    public function writeCompanyId(array $payload): int
    {
        return (int) ($payload['origin_company_id'] ?? 0);
    }

    public function validate(array $p): array
    {
        $o = is_array($p['options'] ?? null) ? $p['options'] : [];

        return [
            'origin_company_id' => $this->requireInt($p, 'origin_company_id'),
            'operator_user_id' => $this->requireInt($p, 'operator_user_id'),
            'delegation_id' => (int) ($p['delegation_id'] ?? 0),
            'sandbox_company_id' => (int) ($p['sandbox_company_id'] ?? 0),
            'base_package' => $this->requirePackage($p, 'base_package'),
            'submission_package' => $this->requirePackage($p, 'submission_package'),
            'reference_only_system_ids' => $this->ids($p['reference_only_system_ids'] ?? []),
            'options' => [
                'hidden_fields_mode' => ($o['hidden_fields_mode'] ?? 'hide') === 'remove' ? 'remove' : 'hide',
                'field_overrides' => array_filter((array) ($o['field_overrides'] ?? []), static fn ($v) => in_array($v, ['hide', 'remove'], true)),
                'conflict_resolutions' => array_filter((array) ($o['conflict_resolutions'] ?? []), static fn ($v) => in_array($v, ['overwrite', 'skip'], true)),
                'gray_release' => (bool) ($o['gray_release'] ?? true),
                'reviewer_iam_user_ids' => $this->ids($o['reviewer_iam_user_ids'] ?? []),
                // partner-service 只知道审核人的平台账号；这里按生产租户库 iam_user.user_id 换成企业成员 id（只读）
                'reviewer_user_ids' => $this->ids($o['reviewer_user_ids'] ?? []),
            ],
        ];
    }

    public function handle(TaskContext $ctx): array
    {
        $p = $ctx->task->payload;
        $origin = (int) $p['origin_company_id'];
        $base = $this->load($p['base_package']);
        $target = $this->load($p['submission_package']);

        $ctx->progress(5, '发布前复查 lint');
        $diff = (new DiffBuilder())->build($base, $target);
        $errors = array_values(array_filter((new Linter())->lint($base, $target, $diff, $p['reference_only_system_ids']), static fn ($l) => $l['level'] === 'error'));
        if ($errors !== []) {
            $ctx->log('lint 有 '.count($errors).' 条 error，未发布：'.$errors[0]['msg'], 'error');

            return ['FAILED', ['error' => 'LINT_BLOCKED', 'lint' => $errors]];
        }

        $ctx->progress(15, '生产快照（发布前）');
        $apps = $this->apps($base);
        $pre = $this->reader($origin)->read($apps, ['company' => 'origin', 'snapshot' => 'pre_publish']);
        $preSaved = $this->packages->save((int) $ctx->task->id, 'pre_publish', $pre);
        $ctx->task->forceFill(['result' => ['pre_snapshot' => $preSaved, 'apps' => $apps]])->save();

        $ctx->progress(25, '合并进生产（经各服务写接口）');
        $writer = $this->writers->make($origin, (int) $p['operator_user_id']);
        $journal = [];
        $opts = $p['options'] + ['tag' => 'dlg'.((int) $p['delegation_id'] ?: (int) $ctx->task->id)];
        if (($opts['reviewer_user_ids'] ?? []) !== []) {
            $db = $this->tenants->db($origin);
            $rows = $db->select('SELECT id FROM iam_user WHERE deleted_at IS NULL AND user_id IN '.$db::in($opts['reviewer_user_ids']));
            $opts['reviewer_iam_user_ids'] = $this->ids(array_merge($opts['reviewer_iam_user_ids'], array_column($rows, 'id')));
        }
        $opts['gray_audience'] = 'reviewers';
        if ($opts['gray_release'] && array_filter($opts['reviewer_iam_user_ids'], static fn (int $v) => ! Ids::isPartnerMember($v)) === []) {
            // W1（G §5 ⑤）：找不到审核人成员时不再落到上游默认范围（全员），改为只发布给生产企业的超管
            $db = $this->tenants->db($origin);
            $admins = $this->ids(array_column($db->select("SELECT id FROM iam_user WHERE deleted_at IS NULL AND permission_level = 'super_admin'"), 'id'));
            $opts['reviewer_iam_user_ids'] = $admins;
            $opts['gray_audience'] = 'super_admins';
            $ctx->log('灰度发布但没有找到审核人的企业成员：新栏目只发布给超管（'.count($admins).' 人），请企业确认后在发布范围里放开', 'warning', 'gray');
        }

        if ($opts['gray_release'] && ($members = $this->accessMembers($origin, $apps)) !== null) {
            // W1 真实服务验证发现：上游要求自定义发布成员必须是该系统的访问成员，否则整次发布 422 → 按访问成员过滤（MergeApplier::grayPlan）
            $opts['access_members'] = $members;
        }

        // W1（G §5 ③）：沙箱里新传的图片复制进生产
        $sandbox = (int) ($p['sandbox_company_id'] ?? 0) ?: (int) ($target->meta['sandbox_company_id'] ?? 0);
        [$target, $ossFailed, $ossCopied] = $this->ossCopier->toProduction($target, $sandbox, $origin, (int) $p['operator_user_id'], fn (string $m, string $level = 'info') => $ctx->log($m, $level, 'oss'));

        $r = (new MergeApplier())->apply($base, $target, $pre, $writer, $opts, function (string $msg, string $op, array $entry) use ($ctx, &$journal) {
            $journal[] = $entry;
            $ctx->saveJournal($journal);
            $ctx->log($msg, 'info', $op);
        });
        $ctx->saveJournal($r['journal']);
        foreach ($r['skipped'] as $s) {
            $ctx->log($s, 'warning', 'skipped');
        }
        foreach ($r['errors'] as $e) {
            $ctx->log(($e['object_key'] ?? '').'：'.($e['message'] ?? ''), 'error', (string) ($e['step'] ?? ''));
        }
        $result = ['pre_snapshot' => $preSaved, 'apps' => $apps, 'changes' => $r['changes'], 'skipped' => array_values(array_merge($r['skipped'], $ossFailed)), 'errors' => $r['errors'], 'id_map' => $r['id_map'], 'merge_status' => $r['status'],
            'gray_audience' => $opts['gray_release'] ? $opts['gray_audience'] : 'off', 'oss_copied' => $ossCopied];

        if (in_array($r['status'], ['failed', 'rejected'], true)) {
            if ($r['journal'] === []) {
                return ['FAILED', $result + ['error' => $r['status'] === 'rejected' ? 'CONFLICT_UNRESOLVED' : 'PUBLISH_FAILED']];
            }
            $ctx->progress(80, '关键步骤失败，按补偿记录自动回滚');
            $rb = (new Rollbacker())->rollback($r['journal'], $this->scopeUndo($writer, $r['journal']), fn (string $m) => $ctx->log($m, 'info', 'rollback'));

            return [$rb['ok'] ? 'COMPENSATED' : 'COMPENSATE_INCOMPLETE', $result + ['error' => 'PUBLISH_FAILED', 'rollback' => $rb]];
        }
        $ctx->progress(100, '发布完成：'.count($r['changes']).' 项变更'.($r['errors'] !== [] ? '，'.count($r['errors']).' 项失败（非关键）' : ''));

        return ['SUCCEEDED', $result + ['partial' => $r['status'] === 'partial']];
    }

    /** worker 被杀：按已落库的补偿记录回滚，生产不停在半合并状态 */
    public function recover(TaskContext $ctx): array
    {
        $journal = $ctx->task->journal();
        if ($journal === []) {
            $ctx->log('worker 中途退出，生产未写入任何内容', 'error');

            return ['FAILED', ['error' => 'WORKER_INTERRUPTED']];
        }
        $ctx->log('worker 中途退出，按已落库的 '.count($journal).' 条补偿记录回滚', 'error');
        $writer = $this->scopeUndo($this->writers->make((int) $ctx->task->payload['origin_company_id'], (int) $ctx->task->payload['operator_user_id']), $journal);
        $rb = (new Rollbacker())->rollback($journal, $writer, fn (string $m) => $ctx->log($m, 'info', 'rollback'));

        return [$rb['ok'] ? 'COMPENSATED' : 'COMPENSATE_INCOMPLETE', ['error' => 'WORKER_INTERRUPTED', 'rollback' => $rb]];
    }

    /** @return list<int> */
    private function apps(LogicalPackage $pkg): array
    {
        $ids = array_map(static fn (string $k) => Ids::of($k), array_keys($pkg->ofType('system')));
        sort($ids);

        return $ids;
    }

    /**
     * @param  list<int>  $apps
     * @return array<int, list<int>>|null 系统 id → 访问成员 iam id（status=1）；租户库没有这张表（老库 / 测试库）→ null = 不过滤
     */
    private function accessMembers(int $origin, array $apps): ?array
    {
        $db = $this->tenants->db($origin);
        if (! $db->hasTable('sys_app_access_member')) {
            return null;
        }
        if ($apps === []) {
            return [];
        }
        $out = [];
        foreach ($db->select('SELECT system_app_id, iam_user_id FROM sys_app_access_member WHERE status = 1 AND system_app_id IN '.$db::in($apps)) as $r) {
            $out[(int) $r['system_app_id']][] = (int) $r['iam_user_id'];
        }

        return $out;
    }
}
