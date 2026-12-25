<?php

namespace App\Market\Support;

use App\Market\Ports\PortContext;
use App\Market\Ports\PortFactory;
use App\Support\InstallerException;
use Jdy2\TenantKit\Store\Db;
use Jdy2\TenantKit\Store\TableNames;

/**
 * 系统自己发起的卸载（订单退款、平台撤销授权），没有「点按钮的人」：
 *  1. 里面有客户填的数据（草稿也算）、或者客户自己搭的栏目表单，就一样都不动。逐条撤的话，栏目会先被删掉、系统再因为有数据留下，客户就看不见自己的数据了；
 *  2. 企业服务只让在职超级管理员（或有搭建权限的管理员）删栏目，也没有给系统自动操作用的身份。这里借用企业在职的超级管理员：
 *     安装的人还是超级管理员就用他，否则用最早的一位，账号被冻结的跳过；一位都没有就停下，不绕过企业服务的检查。
 *     任务日志和结果里写明是系统卸载的，不是这个人点的。
 */
final class AutoUninstall
{
    public const COUNT_FAILED = '数不清里面有没有客户的东西，按有处理';

    public const STATUS_UNKNOWN = '查不到人员账号有没有被冻结，先不动，稍后自动再试';

    public const NO_OPERATOR = '企业里没有能用的超级管理员（没有在职的，或者都被冻结了），系统没法代为卸载。请企业先设一位超级管理员';

    /**
     * 能不能动手。null = 里面没有客户的东西；否则 [代码, 说明, 附加]。查不出来就抛异常，调用的地方一律当成「有」停下。
     * $links(系统编号) = 挂在这个系统上的数据流、消息提醒这些（PortFactory::links）。
     * $after = 流程、消息那些已经撤过了：撤的过程会给客户原有的栏目另存一版旧表单，这时只看装出来的栏目和系统
     *
     * @return array{0: string, 1: string, 2: array<string, mixed>}|null
     */
    public static function held(Db $db, TableNames $names, array $journal, callable $links, bool $after = false): ?array
    {
        if (($n = self::customerRows($db, $names, $journal)) > 0) {
            return ['HAS_DATA', '里面现在已有 '.$n.' 条数据', ['rows' => $n]];
        }
        $b = self::customerBuilt($db, $names, $journal, $links, $after);
        if ($b === []) {
            return null;
        }
        $text = implode('、', array_map(static fn ($k, $v) => $k.' '.$v.' 个', array_keys($b), $b));

        return ['HAS_BUILT', '里面有客户自己搭的内容（'.$text.'）', ['built' => $text]];
    }

    /**
     * 客户自己填的数据有几条：草稿也算；装的时候写进去的示例数据不算，客户改过的示例数据算。系统是装出来的，整个系统都算；装进客户已有系统的，只算装出来的栏目。
     * 数不出来就抛异常，调用的地方一律当成「有数据」停下，不能当 0
     */
    public static function customerRows(Db $db, TableNames $names, array $journal): int
    {
        $apps = $cols = $demo = $forms = [];
        foreach ($journal as $e) {
            $app = (int) ($e['app'] ?? 0);
            match ($e['op'] ?? '') {
                'app_created' => $apps[$app] = true,
                'column_created' => $cols[$app][(int) ($e['col'] ?? 0)] = true,
                'definition_saved' => $forms[$app] = true,
                'demo_created' => $demo[(string) ($e['mongo'] ?? '')] = true,
                default => null,
            };
        }
        unset($demo['']);
        $n = 0;
        foreach (array_keys($apps + $cols) as $app) {
            if ($app <= 0 || $db->first('SELECT id FROM system_apps WHERE id = ?', [$app]) === null) {
                continue; // 客户已经把系统删了
            }
            $t = $names->instancesIndex($app);
            if (! $db->hasTable($t)) {
                if (isset($forms[$app])) {
                    throw new \RuntimeException('系统 '.$app.' 装过表单，却找不到存数据的表');
                }

                continue; // 还没装到表单这一步
            }
            $sql = 'SELECT COUNT(*) AS n FROM '.$db->q($t)." WHERE system_id = ? AND status <> 'deleted'".(isset($apps[$app]) ? '' : ' AND column_id IN '.Db::in(array_keys($cols[$app])));
            $n += (int) ($db->first($sql, [$app])['n'] ?? 0);
            foreach (array_chunk(array_map('strval', array_keys($demo)), 200) as $c) {
                foreach ($db->select(str_replace('COUNT(*) AS n', '*', $sql).' AND mongo_instance_id IN ('.implode(',', array_fill(0, count($c), '?')).')', [$app, ...$c]) as $r) {
                    // 客户每保存一次，版本号加一、修改时间更新（老库可能没有版本号这一列）
                    $touched = (int) ($r['version'] ?? 0) > 0 || strtotime((string) ($r['updated_at'] ?? '')) - strtotime((string) ($r['created_at'] ?? '')) > 60;
                    $n -= $touched ? 0 : 1;
                }
            }
        }

        return max(0, $n);
    }

    /**
     * 不是我们装的、会跟着一起删掉的东西：客户自己建的栏目，在我们的栏目上另存过的表单、流程、看板，自己加的打印模板和校验、加减规则，挂在这个系统上的数据流、消息提醒、单据转换、二维码。
     * 装进客户原有系统的，只看装出来的栏目，和装的时候改过的那几个原有栏目（后来又存过新版的也算）。
     *
     * @return array<string, int>
     */
    public static function customerBuilt(Db $db, TableNames $names, array $journal, callable $links, bool $after = false): array
    {
        $apps = $new = $ids = $prints = $linked = [];
        foreach ($journal as $e) {
            [$app, $col] = [(int) ($e['app'] ?? 0), (int) ($e['col'] ?? 0)];
            match ($e['op'] ?? '') {
                'app_created' => $apps[$app] = true,
                'column_created' => $new[$app][$col] = true,
                'definition_saved' => $ids['form'][$app][$col][(int) ($e['def'] ?? 0)] = true,
                'flow_enabled' => $ids['flow'][$app][$col][(int) ($e['new'] ?? 0)] = true,
                'flow_draft_created' => $ids['flow'][$app][$col][(int) ($e['flow'] ?? 0)] = true,
                'page_published' => $ids['page'][$app][$col][(int) ($e['new'] ?? 0)] = true,
                'print_created' => $prints[$app][(int) ($e['tpl'] ?? 0)] = true,
                'flow_created' => $linked['数据流'][(int) ($e['flow'] ?? 0)] = true,
                'message_added' => $linked['消息提醒'][(int) ($e['id'] ?? 0)] = true,
                'rule_created' => $linked['单据转换'][(int) ($e['id'] ?? 0)] = true,
                'qr_created' => $linked['二维码'][(int) ($e['id'] ?? 0)] = true,
                default => null,
            };
        }
        $out = [];
        $add = static function (string $what, int $n) use (&$out): void {
            $n > 0 && $out[$what] = ($out[$what] ?? 0) + $n;
        };
        foreach (array_keys($apps + $new + ($ids['form'] ?? []) + ($ids['flow'] ?? []) + ($ids['page'] ?? [])) as $app) {
            if ($app <= 0 || $db->first('SELECT id FROM system_apps WHERE id = ?', [$app]) === null) {
                continue;
            }
            foreach (isset($apps[$app]) ? $links($app) : [] as $what => $have) {
                $add('自己加的'.$what, count(array_diff($have, array_keys($linked[$what] ?? []))));
            }
            $mine = $new[$app] ?? [];
            $live = []; // 还在的、我们装的栏目
            $own = 0;
            foreach ($db->select('SELECT id, parent_id FROM '.$db->q($names->columns($app)).' WHERE system_app_id = ? AND deleted_at IS NULL', [$app]) as $c) {
                $id = (int) $c['id'];
                if (isset($mine[$id])) {
                    $live[$id] = true;
                } elseif (isset($apps[$app]) || isset($mine[(int) ($c['parent_id'] ?? 0)])) {
                    $own++;
                }
            }
            $add('自己建的栏目', $own);
            foreach ([['改过的表单', 'form', $names->definitions($app), 'system_id'], ['改过的审批流程', 'flow', $names->approvalFlows($app), 'system_id'],
                ['改过的看板', 'page', 'dashboard_definitions', 'system_app_id'], ['改过的看板', 'page', 'aggregate_definitions', 'system_app_id']] as [$what, $k, $t, $key]) {
                $set = $ids[$k][$app] ?? [];
                if (! $db->hasTable($t)) {
                    if ($set !== [] && $k !== 'page') {
                        throw new \RuntimeException('系统 '.$app.' 装过'.mb_substr($what, 3).'，却找不到表 '.$t);
                    }

                    continue;
                }
                $hit = [];
                foreach ($db->select('SELECT id, column_id FROM '.$db->q($t).' WHERE '.$key.' = ?', [$app]) as $r) {
                    [$id, $col] = [(int) $r['id'], (int) $r['column_id']];
                    $was = $set[$col] ?? [];
                    if (isset($was[$id])) {
                        continue;
                    }
                    if (isset($live[$col]) || (! $after && $was !== [] && ! isset($mine[$col]) && $id > min(array_keys($was)))) {
                        $hit[$col] = true;
                    }
                }
                $add($what, count($hit));
            }
            if ($live === []) {
                continue;
            }
            $in = ' AND column_id IN '.Db::in(array_keys($live));
            if ($db->hasTable($t = $names->printTemplates($app))) {
                $rows = array_column($db->select('SELECT id FROM '.$db->q($t).' WHERE system_id = ? AND deleted_at IS NULL'.$in, [$app]), 'id');
                $add('自己加的打印模板', count(array_diff(array_map('intval', $rows), array_keys($prints[$app] ?? []))));
            } elseif (isset($prints[$app])) {
                throw new \RuntimeException('系统 '.$app.' 装过打印模板，却找不到表');
            }
            foreach (['自己加的校验规则' => 'jdy2_form_rules', '自己加的加减规则' => 'jdy2_counter_rules'] as $what => $t) { // 安装包不带这两样，有就是客户加的
                $db->hasTable($t) && $add($what, (int) ($db->first('SELECT COUNT(*) AS n FROM '.$db->q($t).' WHERE system_id = ?'.$in, [$app])['n'] ?? 0));
            }
        }

        return $out;
    }

    /** 借谁的权限删；0 = 企业里没有能用的超级管理员（没有在职的，或者都被冻结了）。查不到有没有被冻结就抛异常，不猜 */
    public static function operator(Db $db, int $company, int $installer): int
    {
        $ids = array_map('intval', array_column($db->select("SELECT user_id FROM iam_user WHERE company_id = ? AND employment_status = 1 AND deleted_at IS NULL AND permission_level = 'super_admin' AND user_id > 0"
            .' ORDER BY CASE WHEN user_id = ? THEN 0 ELSE 1 END, id', [$company, $installer]), 'user_id'));

        return $ids === [] ? 0 : self::firstUsable($ids, array_column(app(PortFactory::class)->members(new PortContext($company, $ids[0], 0), null), 'status', 'user'));
    }

    /** 按次序挑第一个没被冻结的；都冻结了是 0；挑不出来、又有查不到状态的，抛异常 @param list<int> $ids @param array<int, ?string> $status */
    public static function firstUsable(array $ids, array $status): int
    {
        foreach ($ids as $id) {
            if (! in_array($status[$id] ?? null, [null, 'frozen'], true)) {
                return $id;
            }
        }
        foreach ($ids as $id) {
            ($status[$id] ?? null) === null && throw new InstallerException('STATUS_UNKNOWN', self::STATUS_UNKNOWN, 503);
        }

        return 0;
    }
}
