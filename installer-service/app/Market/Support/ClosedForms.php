<?php

namespace App\Market\Support;

use App\Market\Ports\PortContext;
use App\Market\Ports\PortFactory;
use App\Tenant\HttpProductionWriter;
use App\Tenant\TenantConnections;
use App\Tenant\WriterFactory;
use Illuminate\Support\Facades\DB;
use Jdy2\TenantKit\Merge\ProductionWriter;
use Jdy2\TenantKit\Merge\WriteFailure;
use Jdy2\TenantKit\Reader\TenantReader;
use Jdy2\TenantKit\Store\Db as TenantDb;

/**
 * 系统自动卸载前先收回填写权限：装出来的表单，发布范围改成只剩一位超级管理员，别的员工填不进来。
 *
 * 原来的范围先落库（ins_residuals，label = publish_closed）再动手，中途被杀也找得回来：
 *   HOLD 正在收 / 已收回   OPEN 放回去时出错，等着再试（平台「残留清理」和待办看得到）   RESOLVED 没有要放的了
 * 放回去的时机：没删成的当场放；任务被杀，恢复任务时放；还没成的，installer:market-events 每分钟接着试；下一次卸载开头也先放。
 * 只放「现在还是我们收成的那个样子」的表单，客户自己改过的不动。
 *
 * 名单里有人被冻结：企业服务会整份退回。先照整份放，不收、又查明是有人冻结，才去掉这些人再放（cut 记下是谁，was 里的原名单不改）；
 * 去掉以后一个人都不剩的，绝不放宽，保持收回、状态 OPEN（empty = true），等客户重新指定，或者解冻后自动放回；查不到状态的不猜，等着再试。
 */
final class ClosedForms
{
    public const LABEL = 'publish_closed';

    /** 放不回去的说明里带这句的，是原来能填的人全被冻结了 */
    public const NOBODY = '原来能填的人都被冻结了';

    private const PENDING = ['HOLD', 'OPEN'];

    public function __construct(private readonly TenantConnections $tenants, private readonly WriterFactory $writers, private readonly PortFactory $ports) {}

    /** 收回，返回收了几张。有一张没收成，就把收过的放回去再抛异常 */
    public function close(ProductionWriter $w, array $journal, int $company, int $installation, int $task, int $op): int
    {
        $db = $this->tenants->db($company);
        $new = $forms = $keep = $plan = [];
        foreach ($journal as $e) {
            $k = (int) ($e['app'] ?? 0).':'.(int) ($e['col'] ?? 0);
            ($e['op'] ?? '') === 'column_created' && $new[$k] = true;
            ($e['op'] ?? '') === 'definition_saved' && $forms[$k] = true;
        }
        $before = $this->pending($company, $installation);
        foreach (array_keys(array_intersect_key($new, $forms)) as $k) {
            [$app, $col] = array_map('intval', explode(':', $k));
            $now = self::published($db, $app, $col);
            $who = $keep[$app] ??= $this->keeper($db, $company, $app, $op);
            if ($now === null || $who <= 0) {
                continue; // 没发布过，或者系统里一个能进的人都没有：本来就填不进来
            }
            $closed = [['data_scope' => 'manage_all', 'member_scope' => 'custom', 'sort_order' => 0, 'iam_user_ids' => [$who]]];
            if (! self::same($now['scopes'], $closed)) {
                $old = $before[$k] ?? null; // 上次收回后一直没放回去的，真正原来的名单在上次的记录里
                $plan[] = ['app' => $app, 'col' => $col, 'def' => $now['def'], 'was' => $old !== null && self::same($now['scopes'], $old['closed']) ? $old['was'] : $now['scopes'], 'closed' => $closed];
            }
        }
        if ($plan === []) {
            return 0;
        }
        DB::table('ins_residuals')->insert(['installation_id' => $installation, 'task_id' => $task, 'company_id' => $company, 'label' => self::LABEL,
            'message' => count($plan).' 张表单的填写权限已临时收回，没删成要原样放回去', 'entry_json' => json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'status' => 'HOLD', 'created_at' => now(), 'updated_at' => now()]);
        try {
            foreach ($plan as $f) {
                self::publish($w, $f['app'], $f['col'], $f['closed'], $f['def']);
            }
        } catch (\Throwable $e) {
            $this->reopen($company, $installation);
            throw $e;
        }

        return count($plan);
    }

    /** 把这个安装收回过、还没放回去的都放回去。返回没放成的（空 = 都好了，或本来就没有） @return list<string> */
    public function reopen(int $company, int $installation): array
    {
        $bad = [];
        foreach (DB::table('ins_residuals')->where('installation_id', $installation)->where('company_id', $company)->where('label', self::LABEL)
            ->whereIn('status', self::PENDING)->orderByDesc('id')->get() as $row) {
            array_push($bad, ...$this->put($row));
        }

        return $bad;
    }

    /** 每分钟：没放成的接着试，间隔 1、2、4……最长一小时；这家企业有安装任务在跑就先不动 */
    public function retryDue(int $limit = 20): int
    {
        $n = 0;
        foreach (DB::table('ins_residuals')->where('label', self::LABEL)->whereIn('status', self::PENDING)->orderBy('updated_at')->limit(200)->get() as $row) {
            if ($n >= $limit) {
                break;
            }
            if (strtotime((string) $row->updated_at) > now()->getTimestamp() - 60 * min(60, 2 ** min(6, (int) $row->attempts))
                || DB::table('installer_company_locks')->where('company_id', $row->company_id)->exists()) {
                continue;
            }
            $this->put($row);
            $n++;
        }

        return $n;
    }

    /** @return list<string> */
    public function put(object $row): array
    {
        $bad = [];
        $nobody = 0;
        $plan = (array) json_decode((string) $row->entry_json, true);
        $company = (int) $row->company_id;
        $w = null;
        $undoing = GoneSystems::undoing($company, $plan); // jdy2-close: undo scope
        $pc = null;
        foreach ($plan as $i => $f) {
            if (! empty($f['done'])) {
                continue;
            }
            [$app, $col] = [(int) $f['app'], (int) $f['col']];
            try {
                $db = $this->tenants->db($company);
                $c = $db->first('SELECT name FROM system_columns WHERE id = ? AND system_app_id = ? AND deleted_at IS NULL', [$col, $app]);
                $now = $c !== null ? self::published($db, $app, $col) : null;
                $scopes = $now !== null && self::same($now['scopes'], $f['closed']) ? self::alive($db, $company, $app, $f['was']) : [];
                if ($scopes === []) { // 表单已经删了；还没收到这一张；客户后来自己改过 / 下线了，以现在的为准；原来指定的人都已经不在这个系统里
                    $gone = array_column($f['cut'] ?? [], 'id'); // 上次去掉人以后放好了，还没来得及记「办完」就断了：去掉了谁要留着
                    $mine = $now !== null && $gone !== [] && self::same($now['scopes'], self::only(self::alive($db, $company, $app, $f['was']), static fn ($id) => ! in_array($id, $gone, true)));
                    $plan[$i] = ['done' => true] + array_diff_key($f, $mine ? ['empty' => 1] : ['cut' => 1, 'empty' => 1]);

                    continue;
                }
                if ($w === null) {
                    $by = (int) (DB::table('ins_installations')->where('id', $row->installation_id)->value('created_by') ?? 0);
                    $op = AutoUninstall::operator($db, $company, $by);
                    $w = $op > 0 ? $this->writers->make($company, $op) : throw new \RuntimeException(AutoUninstall::NO_OPERATOR);
                    $pc = new PortContext($company, $op, 0);
                }
                $f = array_diff_key($f, ['cut' => 1, 'empty' => 1]);
                $none = $this->restore($w, $pc, $db, $app, $col, $scopes, $f['def'], function (array $cut) use (&$plan, &$f, $i, $row, $db, $app, $c): void {
                    $f = ['form' => ($db->first('SELECT name FROM system_apps WHERE id = ?', [$app])['name'] ?? '').' / '.$c['name'], 'cut' => $cut] + $f;
                    $plan[$i] = $f; // 先记下要去掉谁，再动手
                    DB::table('ins_residuals')->where('id', $row->id)->update(['entry_json' => json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
                });
                $plan[$i] = $f + ($none ? ['empty' => true] : ['done' => true]);
                if ($none) {
                    $nobody++;
                    $bad[] = '表单 #'.$col.' '.self::NOBODY.'，填写权限先不放回去，要客户重新指定谁能填';
                }
            } catch (\Throwable $e) {
                $bad[] = '表单 #'.$col.' 的填写权限没有放回去：'.mb_substr($e->getMessage(), 0, 200);
            }
        }
        $n = count($bad) - $nobody;
        $cut = count(array_filter($plan, static fn ($f) => ! empty($f['cut']) && empty($f['empty'])));
        $say = array_filter([$n > 0 ? $n.' 张表单的填写权限还没有放回去，员工打不开，系统会自动再试' : '', $nobody > 0 ? $nobody.' 张表单'.self::NOBODY.'，员工打不开，要客户在表单的发布设置里重新指定谁能填；先解冻的话系统会自动放回去' : '',
            $cut > 0 ? $cut.' 张表单放回去时去掉了被冻结的人，解冻后要客户在表单的发布设置里加回来' : '']);
        DB::table('ins_residuals')->where('id', $row->id)->update(['status' => $bad === [] ? 'RESOLVED' : 'OPEN', 'attempts' => (int) $row->attempts + 1, 'entry_json' => json_encode($plan, JSON_UNESCAPED_UNICODE),
            'last_error' => $bad === [] ? null : mb_substr(implode('；', $bad), 0, 2000), 'updated_at' => now()] + ($say === [] ? [] : ['message' => implode('；', $say)]));

        return $bad;
    }

    /** 现在的发布配置；没发布过、已下线是 null @return array{def: ?int, scopes: list<array<string, mixed>>}|null */
    public static function published(TenantDb $db, int $app, int $col): ?array
    {
        if (! $db->hasTable('form_publish')) {
            return null;
        }
        $p = $db->first('SELECT * FROM form_publish WHERE system_app_id = ? AND column_id = ? ORDER BY id DESC LIMIT 1', [$app, $col]);
        if ($p === null || (int) ($p['status'] ?? 1) !== 1) {
            return null;
        }
        $ids = $out = [];
        foreach ($db->select('SELECT scope_id, iam_user_id FROM form_publish_scope_member WHERE publish_id = ? ORDER BY id', [(int) $p['id']]) as $m) {
            $ids[(int) $m['scope_id']][] = (int) $m['iam_user_id'];
        }
        foreach ($db->select('SELECT * FROM form_publish_scope WHERE publish_id = ? ORDER BY sort_order, id', [(int) $p['id']]) as $s) {
            $custom = (string) $s['member_scope'] === 'custom';
            $out[] = (isset($s['name']) ? ['name' => (string) $s['name']] : []) + ['data_scope' => (string) $s['data_scope'], 'member_scope' => (string) $s['member_scope'],
                'sort_order' => (int) $s['sort_order']] + ($custom ? ['iam_user_ids' => $ids[(int) $s['id']] ?? []] : []);
        }

        return $out === [] ? null : ['def' => (int) ($p['definition_id'] ?? 0) ?: null, 'scopes' => $out];
    }

    private static function publish(ProductionWriter $w, int $app, int $col, array $scopes, ?int $def): void
    {
        $w instanceof HttpProductionWriter ? $w->publishVersion($app, $col, $scopes, $def) : $w->publishForm($app, $col, $scopes);
    }

    private static function same(array $a, array $b): bool
    {
        return TenantReader::normalizeScopes($a) === TenantReader::normalizeScopes($b);
    }

    /** 收回以后留谁：借用的那位；TA 不在这个系统的成员里（企业服务不收），就换成员里的一位，超级管理员优先，被冻结的跳过。0 = 这个系统没有能进的人 */
    private function keeper(TenantDb $db, int $company, int $app, int $op): int
    {
        if (! $db->hasTable('sys_app_access_member')) {
            return (int) ($db->first('SELECT id FROM iam_user WHERE company_id = ? AND user_id = ? AND deleted_at IS NULL', [$company, $op])['id'] ?? 0);
        }

        $ids = array_map('intval', array_column($db->select('SELECT u.id FROM sys_app_access_member m JOIN iam_user u ON u.id = m.iam_user_id WHERE m.system_app_id = ? AND m.status = 1 AND u.company_id = ?'
            .' AND u.employment_status = 1 AND u.deleted_at IS NULL ORDER BY CASE WHEN u.user_id = ? THEN 0 WHEN u.permission_level = \'super_admin\' THEN 1 ELSE 2 END, u.id', [$app, $company, $op]), 'id'));

        return $ids === [] ? 0 : AutoUninstall::firstUsable($ids, array_map(static fn ($m) => $m['status'], $this->ports->members(new PortContext($company, $op, 0), $app)));
    }

    /** 还没放回去的，按「系统:栏目」；同一张有几条的，取最近一条 @return array<string, array<string, mixed>> */
    private function pending(int $company, int $installation): array
    {
        $out = [];
        foreach (DB::table('ins_residuals')->where('installation_id', $installation)->where('company_id', $company)->where('label', self::LABEL)->whereIn('status', self::PENDING)->orderBy('id')->pluck('entry_json') as $j) {
            foreach ((array) json_decode((string) $j, true) as $f) {
                empty($f['done']) && $out[$f['app'].':'.$f['col']] = $f;
            }
        }

        return $out;
    }

    /**
     * 放回去。先整份放；企业服务不收、又查明名单里有人被冻结，才去掉这些人再放；放的这一刻又有人被冻结，就再查一遍。
     * 要去掉人，先交给 $note 记下来（每人 id、name）再动手。返回 true = 去掉以后一个人都不剩，什么都没改
     */
    private function restore(ProductionWriter $w, PortContext $pc, TenantDb $db, int $app, int $col, array $scopes, ?int $def, callable $note): bool
    {
        $cut = [];
        for ($i = 0; ; $i++) {
            try {
                self::publish($w, $app, $col, $scopes, $def);
                break;
            } catch (WriteFailure $e) {
                if ($e->httpStatus !== 422 || $i >= 3) {
                    throw $e;
                }
                $all = $this->ports->members($pc, $app);
                $ids = array_unique(array_merge(...array_map(static fn ($s) => $s['member_scope'] === 'custom' ? $s['iam_user_ids'] : [], $scopes)));
                $bad = array_values(array_filter($ids, static fn ($id) => ($all[$id]['status'] ?? null) === 'frozen'));
                if (count(array_filter($ids, static fn ($id) => ($all[$id]['status'] ?? null) === null)) > 0) {
                    throw new \RuntimeException(AutoUninstall::STATUS_UNKNOWN);
                }
                if ($bad === []) {
                    throw $e; // 不是因为冻结
                }
                array_push($cut, ...array_map(static fn ($id) => ['id' => $id, 'name' => $all[$id]['name']], $bad));
                $note($cut);
                $scopes = self::only($scopes, static fn ($id) => ! in_array($id, $bad, true));
                if ($scopes === []) {
                    return true;
                }
            }
        }
        if (! self::same((array) (self::published($db, $app, $col)['scopes'] ?? []), $scopes)) {
            throw new \RuntimeException('放回去以后核对不一样');
        }

        return false;
    }

    /** 哪张表单、因为冻结少了谁（name 可能是空的）。只给客户自己和平台处理人看 @return list<array{form: string, who: list<string>, empty: bool}> */
    public static function people(string $entryJson): array
    {
        $out = [];
        foreach ((array) json_decode($entryJson, true) as $f) {
            if (! empty($f['cut']) && (! empty($f['done']) || ! empty($f['empty']))) {
                $out[] = ['form' => (string) ($f['form'] ?? '表单 #'.$f['col']), 'who' => array_map(static fn ($m) => $m['name'] !== '' ? $m['name'] : '员工 #'.$m['id'], $f['cut']), 'empty' => ! empty($f['empty'])];
            }
        }

        return $out;
    }

    /** 指定的人里，后来被客户移出这个系统的去掉（企业服务不收），其余原样 */
    private static function alive(TenantDb $db, int $company, int $app, array $scopes): array
    {
        if (! $db->hasTable('sys_app_access_member')) {
            return $scopes;
        }
        $in = array_flip(array_map('intval', array_column($db->select('SELECT iam_user_id FROM sys_app_access_member WHERE company_id = ? AND system_app_id = ? AND status = 1', [$company, $app]), 'iam_user_id')));

        return self::only($scopes, static fn ($id) => isset($in[$id]));
    }

    /** 指定的人里只留 $ok 的；一个都不剩的那一档整档去掉，不会变成「全部成员」 */
    private static function only(array $scopes, callable $ok): array
    {
        $out = [];
        foreach ($scopes as $s) {
            if (($s['member_scope'] ?? '') === 'custom') {
                $s['iam_user_ids'] = array_values(array_filter($s['iam_user_ids'], $ok));
                if ($s['iam_user_ids'] === []) {
                    continue;
                }
            }
            $out[] = $s;
        }

        return $out;
    }
}
