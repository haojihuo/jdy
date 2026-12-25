<?php

namespace App\Market\Support;

use App\Support\InstallerException;
use App\Tenant\TenantConnections;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 早先的升级会把客户原有的栏目错当成「这次新建」（新栏目编号每次从同一个数起，撞上了老栏目）：升成了，老栏目被写上别的内容；没升成，撤回时老栏目被删。
 * 只认升级前快照能证明的：升级前就登记在册、那次升级的记录里却写着「新建」。证明不了、或之后又有人动过、填过数据的，一律停下报给平台，不猜。
 * 每恢复一处在任务步骤里留一条（原来什么样、改成什么样、依据哪份快照），照着它能退回。
 */
final class MixedUpColumns
{
    public const LABEL = 'mixed_up_column';

    /** @return list<int> 那次升级错当成新建的老栏目 */
    public static function of(object $snapshot): array
    {
        $had = [];
        foreach ((array) ((json_decode((string) $snapshot->state_json, true) ?: [])['objects'] ?? []) as $o) {
            $had[(string) (((array) $o)['platform_id'] ?? '')] = true;
        }
        $out = [];
        foreach (json_decode((string) $snapshot->journal_json, true) ?: [] as $e) {
            if (($e['op'] ?? '') === 'column_created' && isset($had['col:'.(int) ($e['col'] ?? 0)])) {
                $out[(int) $e['col']] = (int) $e['col'];
            }
        }

        return array_values($out);
    }

    /**
     * 登记里有两个栏目指着同一个：以前升成功过、但把新内容写到了老栏目上，还没撤回。
     *
     * @param  array<string, string>  $installed
     */
    public static function doubled(array $installed): bool
    {
        $cols = array_filter($installed, static fn ($k) => str_starts_with((string) $k, 'col:'), ARRAY_FILTER_USE_KEY);

        return count($cols) !== count(array_unique($cols));
    }

    /** 写错了还没撤的，把那次升级的撤回重新打开：过了期限的也给撤，撤的时候查得更严（见 blockers） */
    public static function reopen(object $inst): bool
    {
        $s = DB::table('ins_snapshots as s')->join('installer_tasks as t', 't.id', '=', 's.task_id')->where('s.installation_id', $inst->id)->where('s.purpose', 'pre_upgrade')
            ->where('t.status', 'SUCCEEDED')->orderByDesc('s.id')->first(['s.id', 's.to_version', 's.used_at', 's.expires_at']);
        if ($s === null || (string) $s->to_version !== (string) $inst->version) {
            return false;
        }
        if ($s->used_at !== null || now()->gte($s->expires_at)) {
            DB::table('ins_snapshots')->where('id', $s->id)->update(['used_at' => null, 'expires_at' => now()->addDays((int) config('installer_market.upgrade_rollback_days'))]);
        }

        return true;
    }

    /**
     * 以前没升成的那几次误删、现在还删着的老栏目。proven：删除时间正好在那次任务里，说明是它删的，不是客户后来自己删的。
     *
     * @return list<array{col: int, name: string, deleted_at: string, snapshot_id: int, task_id: int, proven: bool}>
     */
    public static function removed(TenantConnections $tenants, object $inst): array
    {
        $app = (int) $inst->system_id;
        $by = [];
        foreach ($app <= 0 ? [] : DB::table('ins_snapshots as s')->join('installer_tasks as t', 't.id', '=', 's.task_id')->where('s.installation_id', $inst->id)->where('s.purpose', 'pre_upgrade')
            ->whereNotIn('t.status', ['SUCCEEDED', 'PENDING', 'RUNNING'])->orderBy('s.id')->get(['s.id', 's.task_id', 's.state_json', 's.journal_json', 't.started_at', 't.finished_at']) as $s) {
            foreach (self::of($s) as $c) {
                $by[$c][] = $s;
            }
        }
        if ($by === []) {
            return [];
        }
        $db = $tenants->db((int) $inst->company_id);
        $out = [];
        foreach ($db->select('SELECT id, name, deleted_at FROM '.$db->q($tenants->names()->columns($app)).' WHERE system_app_id = ? AND deleted_at IS NOT NULL AND id IN ('.implode(',', array_keys($by)).') ORDER BY id', [$app]) as $r) {
            $at = Carbon::parse((string) $r['deleted_at'], 'UTC'); // 企业服务存的是 UTC
            $hit = null;
            foreach ($by[(int) $r['id']] as $s) {
                if ($s->started_at !== null && $at->gte(Carbon::parse((string) $s->started_at)->subSeconds(2)) && $at->lte(Carbon::parse((string) ($s->finished_at ?? $s->started_at))->addSeconds(60))) {
                    $hit = $s;
                }
            }
            $s = $hit ?? end($by[(int) $r['id']]);
            $out[] = ['col' => (int) $r['id'], 'name' => (string) $r['name'], 'deleted_at' => (string) $r['deleted_at'], 'snapshot_id' => (int) $s->id, 'task_id' => (int) $s->task_id, 'proven' => $hit !== null];
        }

        return $out;
    }

    /**
     * 撤这次升级之前先看能不能放心撤。返回要人来看的原因；空的才动。
     *  - 写错的老栏目：写错以后没人再改过设计、没有按写错的样子填过数据、原来那一版还在；
     *  - 过了期限的（只有写错的才会走到）：整次升级改过的都要没人动过——期限本来就是怕时间久了客户已经在新版上改了、填了，撤回会盖掉。
     *
     * ask = 平台看过、点了「忽略」就可以继续的：写错的表单里有人填过数据（撤回只另存一版设计，数据一条不动）。其余的 stop 不能放过。
     *
     * @param  list<int>  $mixed
     * @return array{stop: list<string>, ask: list<string>}
     */
    public static function blockers(object $snap, array $mixed, bool $late, TenantConnections $tenants, int $company, int $app): array
    {
        $db = $tenants->db($company);
        $n = $tenants->names();
        $name = static fn (int $c): string => '「'.($db->first('SELECT name FROM '.$db->q($n->columns($app)).' WHERE id = ?', [$c])['name'] ?? '#'.$c).'」';
        $rows = static fn (string $where, array $b): int => $db->hasTable($n->instancesIndex($app)) ? (int) ($db->first('SELECT COUNT(*) AS n FROM '.$db->q($n->instancesIndex($app)).' WHERE '.$where, $b)['n'] ?? 0) : 0;
        $why = $ask = [];
        foreach (json_decode((string) $snap->journal_json, true) ?: [] as $e) {
            $col = (int) ($e['col'] ?? 0);
            $bad = in_array($col, $mixed, true);
            if (! $bad && ! $late) {
                continue;
            }
            switch ((string) ($e['op'] ?? '')) {
                case 'definition_saved':
                    $def = (int) ($e['def'] ?? 0);
                    $last = (int) ($db->first('SELECT MAX(id) AS id FROM '.$db->q($n->definitions($app)).' WHERE system_id = ? AND column_id = ?', [$app, $col])['id'] ?? 0);
                    if ($last !== $def) {
                        $why[] = $name($col).'那次升级以后又改过设计';
                    }
                    if (($c = $rows('column_id = ? AND definition_id >= ?', [$col, $def])) > 0) {
                        $x = $name($col).'里有 '.$c.' 条数据是按升级后的样子填的';
                        $bad ? $ask[] = $x : $why[] = $x;
                    }
                    if ($bad && self::before($tenants, $company, $app, $col, $def) === null) {
                        $why[] = $name($col).'找不到原来的设计';
                    }
                    break;
                case 'column_created':
                    if (! $bad && $rows('column_id = ?', [$col]) > 0) {
                        $why[] = '升级新加的'.$name($col).'里已经有数据';
                    }
                    break;
                case 'page_published':
                case 'flow_enabled':
                    if ($bad && ($e['old'] ?? null) === null) {
                        $why[] = $name($col).'的'.($e['op'] === 'flow_enabled' ? '审批流程' : '看板内容').'没有记下原来的是哪一版';
                    }
                    break;
            }
        }
        if ($late && DB::table('ins_migration_log')->where('installation_id', $snap->installation_id)->where('task_id', $snap->task_id)->exists()) {
            $why[] = '那次升级还搬过数据';
        }

        return ['stop' => array_values(array_unique($why)), 'ask' => array_values(array_unique($ask))];
    }

    /** @return array{0: int, 1: array<string, mixed>}|null 这张表单在第 $def 版之前的最后一版：[编号, 设计] */
    public static function before(TenantConnections $tenants, int $company, int $app, int $col, int $def): ?array
    {
        $n = $tenants->names();
        $db = $tenants->db($company);
        $r = $db->first('SELECT id, mongo_object_id FROM '.$db->q($n->definitions($app)).' WHERE system_id = ? AND column_id = ? AND id < ? ORDER BY id DESC LIMIT 1', [$app, $col, $def]);
        $doc = (string) ($r['mongo_object_id'] ?? '');
        $s = $doc === '' ? null : ($tenants->docs($company)->findByIds($n->schemaCollection($app), [$doc])[$doc]['schema'] ?? null);

        return is_array($s) ? [(int) $r['id'], $s] : null;
    }

    /** 停下，进平台的待处理清单（同一处只记一条）。$hint 只给平台看：看过以后怎么办 */
    public static function stop(object $inst, int $task, string $code, string $message, array $entry, string $hint = ''): never
    {
        if (! self::noted($inst, $entry, ['OPEN'])) {
            DB::table('ins_residuals')->insert(['installation_id' => $inst->id, 'task_id' => $task, 'company_id' => (int) $inst->company_id, 'label' => self::LABEL, 'message' => mb_substr($message.$hint, 0, 2000),
                'entry_json' => json_encode(['op' => self::LABEL] + $entry, JSON_UNESCAPED_UNICODE), 'status' => 'OPEN', 'created_at' => now(), 'updated_at' => now()]);
        }
        throw new InstallerException($code, $message, 409);
    }

    /** @param  list<string>  $status */
    public static function noted(object $inst, array $entry, array $status): bool
    {
        foreach (DB::table('ins_residuals')->where('installation_id', $inst->id)->where('label', self::LABEL)->whereIn('status', $status)->pluck('entry_json') as $j) {
            $x = json_decode((string) $j, true) ?: [];
            if (($x['snapshot_id'] ?? null) === $entry['snapshot_id'] && ($x['col'] ?? null) === ($entry['col'] ?? null) && ($x['why'] ?? null) === ($entry['why'] ?? null)) { // 原因变了（又多填了几条）就重新问
                return true;
            }
        }

        return false;
    }
}
