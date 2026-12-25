<?php

namespace App\Market\Tasks;

use App\Market\Support\MixedUpColumns;
use App\Market\Support\UndoScope;
use App\Market\Ports\PortContext;
use App\Market\Services\Lifecycle;
use App\Support\InstallerException;
use App\Tasks\TaskContext;
use Illuminate\Support\Facades\DB;
use Jdy2\TenantKit\Merge\ProductionStateReader;
use Jdy2\TenantKit\Merge3\MigrationExecutor;
use Jdy2\TenantKit\Portable\PackageInstaller;

/**
 * upgrade_rollback（M3 §6.4，7 天内）：取最近一次没用过、没过期的升级前快照 →
 *   ① 数据迁移按 ins_migration_log 逆序还原（同一实例同一字段取最早的 before）；
 *   ② 按快照里的本次升级补偿日志逆序撤回（kit PackageInstaller::rollback）；
 *   ③ 实例的版本、包、对象登记还原成快照里的样子。
 * 事件：installation.upgraded（data.rolled_back=true，version_id = 回到的旧版本），market 据此把实例版本改回去。
 */
final class UpgradeRollbackHandler extends MarketHandler
{
    public function validate(array $payload): array
    {
        $this->requireInt($payload, 'company_id');
        $this->requireInt($payload, 'installation_id');

        return $payload;
    }

    public function handle(TaskContext $ctx): array
    {
        $this->guardOrigin($ctx);
        $p = (array) $ctx->task->payload;
        $company = (int) $p['company_id'];
        $op = (int) ($p['operator_id'] ?? 0);
        $inst = $this->installations->forCompany((int) $p['installation_id'], $company);
        $fields = ['license_id' => $inst->license_id !== null ? (int) $inst->license_id : null, 'installation_id' => (string) $inst->id];
        $snap = $this->installations->undoable((int) $inst->id);
        if ($snap === null) {
            throw new InstallerException('STATE_CONFLICT', '没有可撤回的升级（超过 '.config('installer_market.upgrade_rollback_days').' 天或已撤回）', 409, ['state' => $inst->status, 'allowed' => []]);
        }
        $sys = (int) $inst->system_id;
        // 早先的升级会把客户原有的栏目错当成新建的，写上别的内容。这种栏目不删，改回原来的设计；动手前先看有没有人动过、填过
        $mixed = MixedUpColumns::of($snap);
        $late = now()->gt(\Illuminate\Support\Carbon::parse((string) $snap->created_at)->addDays((int) config('installer_market.upgrade_rollback_days')));
        $why = $mixed !== [] || $late ? MixedUpColumns::blockers($snap, $mixed, $late, $this->tenants, $company, $sys) : ['stop' => [], 'ask' => []];
        $all = [...$why['stop'], ...$why['ask']];
        $entry = ['app' => $sys, 'snapshot_id' => (int) $snap->id, 'why' => $all];
        if ($why['stop'] !== [] || ($why['ask'] !== [] && ! MixedUpColumns::noted($inst, $entry, ['DISMISSED']))) {
            MixedUpColumns::stop($inst, (int) $ctx->task->id, 'UNDO_NEEDS_PEOPLE', '先不撤回：'.implode('；', array_slice($all, 0, 5)).'。直接撤回可能弄乱这些内容，已经转给平台处理，数据都还在', $entry,
                $why['stop'] === [] ? '。【平台】和客户核对过以后点「忽略」，客户再点撤回就会改回原来的设计；已经填的数据一条不删，留在原表单里' : '');
        }
        $pc = new PortContext($company, $op, (int) $ctx->task->id, (int) $inst->id, (bool) $inst->sandbox);
        $life = app(Lifecycle::class);
        $state = json_decode((string) $snap->state_json, true) ?: [];
        $prev = (array) ($state['installation'] ?? []);

        // ① 数据迁移还原（在结构撤回前做：字段还在）
        $restored = 0;
        $rows = DB::table('ins_migration_log')->where('installation_id', $inst->id)->where('task_id', $snap->task_id)->orderBy('id')->get();
        if ($rows->isNotEmpty()) {
            $restored = $this->step($ctx, 'migration_restore', function () use ($rows, $inst, $life, $company, $pc, $ctx) {
                $sys = (int) $inst->system_id;
                $n = 0;
                $byCol = [];
                foreach ($rows as $r) {
                    $byCol[(int) $r->column_id][] = ['instance_id' => (string) $r->instance_id, 'field' => (string) $r->field, 'before' => json_decode((string) $r->before_json, true)];
                }
                $port = $this->ports->migration($pc, 'rb'.$ctx->task->id);
                $cols = $life->formColumns($inst);
                foreach ($byCol as $col => $items) {
                    // 日志里 column_id=0：按实例的每张表都试一次（字段 code 在表内唯一，对不上的实例 id 服务端会跳过）
                    foreach ($col > 0 ? [$col] : array_values($cols) as $c) {
                        $n += (new MigrationExecutor())->rollbackRows($items, $sys, (int) $c, $life->fieldIdsFn($company), $port);
                    }
                }

                return $n;
            });
        }

        // ② 撤回本次升级
        $recorded = json_decode((string) $snap->journal_json, true) ?: [];
        // 错当成新建的老栏目：不删；设计在下面另存一版改回去；发布范围那次没记下原来的，留着现在的，提醒核对
        $journal = array_values(array_filter($recorded, static fn ($e) => ! (in_array((int) ($e['col'] ?? 0), $mixed, true) && in_array($e['op'] ?? '', ['column_created', 'definition_saved', 'form_published'], true))));
        $ctx->progress(40, '撤回升级的 '.count($journal).' 处改动');
        $rb = $this->step($ctx, 'rollback', fn () => (new PackageInstaller($this->ports->registry($pc), $this->ports->assets($pc)))->rollback($journal, UndoScope::limit($this->writers->make($company, $op), $journal),
            fn (string $msg, string $o) => $ctx->log($msg, 'info', mb_substr($o, 0, 40))));
        foreach ($recorded as $e) {
            if (($e['op'] ?? '') === 'definition_saved' && in_array((int) ($e['col'] ?? 0), $mixed, true)) {
                $this->putRight($ctx, $company, $op, $sys, $snap, (int) $e['col'], (int) $e['def']);
            }
        }
        $this->installations->residuals((int) $inst->id, (int) $ctx->task->id, $company, $rb['incomplete_entries']);

        // ③ 实例登记还原
        $objects = array_map(static fn ($o) => array_diff_key((array) $o, ['installation_id' => 1]), (array) ($state['objects'] ?? []));
        $this->installations->replaceObjects((int) $inst->id, $objects);
        $allJournal = $this->installations->journal($inst);
        $allJournal = array_slice($allJournal, 0, max(0, count($allJournal) - count($recorded)));
        $this->installations->update((int) $inst->id, ['version' => $prev['version'] ?? $snap->from_version, 'version_id' => $prev['version_id'] ?? null,
            'package_sha256' => $prev['package_sha256'] ?? $inst->package_sha256, 'status' => $rb['ok'] ? ($prev['status'] ?? 'ACTIVE') : 'PARTIAL',
            'journal_json' => json_encode($allJournal, JSON_UNESCAPED_UNICODE)]);
        DB::table('ins_snapshots')->where('id', $snap->id)->update(['used_at' => now()]);
        $data = ['rolled_back' => true, 'version_id' => isset($prev['version_id']) ? (int) $prev['version_id'] : null, 'version' => $prev['version'] ?? $snap->from_version,
            'from_version' => $snap->to_version, 'system_ids' => (int) $inst->system_id > 0 ? [(int) $inst->system_id] : [], 'target_kind' => $inst->target_kind,
            'restored_rows' => $restored, 'incomplete' => $rb['incomplete']];
        $ctx->log('已撤回到 '.$data['version'].($rb['ok'] ? '' : '（'.count($rb['incomplete']).' 项撤不掉，进残留队列）'), $rb['ok'] ? 'info' : 'error', 'done');

        return $this->done($ctx, $rb['ok'] ? 'SUCCEEDED' : 'FAILED', ['outcome' => $rb['ok'] ? 'succeeded' : 'failed', 'installation_id' => (string) $inst->id] + $data + ($rb['ok'] ? [] : ['error' => 'ROLLBACK_INCOMPLETE']),
            $rb['ok'] ? 'installation.upgraded' : 'installation.rollback_incomplete', $fields, $data);
    }

    /** 写错的那张表单另存一版原来的设计，再发布到这一版。写错的那版不删，照步骤里的记录能退回 */
    private function putRight(TaskContext $ctx, int $company, int $op, int $app, object $snap, int $col, int $wrong): void
    {
        [$from, $schema] = MixedUpColumns::before($this->tenants, $company, $app, $col, $wrong) ?? throw new InstallerException('UNDO_NEEDS_PEOPLE', '找不到原来的设计，请联系平台处理', 409);
        $db = $this->tenants->db($company);
        $name = (string) ($db->first('SELECT name FROM '.$db->q($this->tenants->names()->columns($app)).' WHERE id = ?', [$col])['name'] ?? '');
        $pinned = $db->first('SELECT definition_id FROM form_publish WHERE column_id = ? ORDER BY id DESC LIMIT 1', [$col])['definition_id'] ?? null;
        $this->step($ctx, 'put_right:'.$col, function () use ($company, $op, $app, $snap, $col, $wrong, $from, $schema, $name, $pinned): array {
            $w = $this->writers->make($company, $op);
            $new = $w->createDefinition($app, $col, $schema);
            $scopes = $w instanceof ProductionStateReader ? $w->currentPublishScopes($app, $col) : null;
            if ($scopes !== null && $scopes !== []) {
                $w->publishForm($app, $col, $scopes); // 发布那边还指着写错的那一版：范围不变，指到刚存的这一版
            }

            return ['healed' => 'form', 'app' => $app, 'col' => $col, 'name' => $name, 'snapshot_id' => (int) $snap->id, 'broken_by_task' => (int) $snap->task_id,
                'before' => ['definition_id' => $wrong, 'published_definition_id' => $pinned !== null ? (int) $pinned : null], 'after' => ['definition_id' => $new, 'copied_from' => $from]];
        });
        $ctx->log('「'.$name.'」被上次升级写错过，已经改回原来的设计。谁能填、谁能看也被那次升级改过，请到它的发布设置里核对一下', 'warn', 'put_right');
    }
}
