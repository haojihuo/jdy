<?php

namespace App\Market\Tasks;

use App\Market\Support\UndoScope;
use App\Market\Support\AccessMembersWriter;
use App\Market\Support\Operator;
use App\Market\Support\PlainError;
use App\Market\Ports\PortContext;
use App\Market\Services\Lifecycle;
use App\Market\Services\ReviewSandbox;
use App\Tasks\TaskContext;
use Illuminate\Support\Facades\DB;
use Jdy2\TenantKit\Merge3\MigrationExecutor;
use Jdy2\TenantKit\Merge3\Upgrader;
use Jdy2\TenantKit\Portable\PackageInstaller;
use Jdy2\TenantKit\Portable\PortablePackage;

/**
 * upgrade_drill（G7，版本 ≥ 2，review 通道）：第一个上架版本装进审核沙箱（二批开启时带示例数据）→ 一版一版升到上一版、再升到新版（与企业升级同一条 Upgrader 路径，ours = 沙箱现状镜像）
 *   → 断言：升级成功、新版每个对象都在、再导出与新版包逐对象比（厂商删的字段被隐藏而不是删，属预期差异，只记不判失败）→ 撤回升级 → 撤回安装 → 销毁自建沙箱。
 * payload {previous_sha256, package_sha256, sandbox_company_id? | origin_company_id?, keep_sandbox?, review_id?}。
 * 事件 drill.done，data {passed, summary?（没过的原因，市场给厂商看）, path（走过的版本）, upgrade_status, undecided, migrations{steps, errors, patched}, diffs, sandbox_company_id}。
 */
final class UpgradeDrillHandler extends MarketHandler
{
    public function writeCompanyId(array $payload): int
    {
        return max(0, (int) ($payload['sandbox_company_id'] ?? 0));
    }

    public function validate(array $payload): array
    {
        $this->requireSha($payload);
        $this->requireSha($payload, 'previous_sha256');

        return $payload;
    }

    public function handle(TaskContext $ctx): array
    {
        $this->guardOrigin($ctx);
        $p = (array) $ctx->task->payload;
        $sb = app(ReviewSandbox::class);
        $life = app(Lifecycle::class);
        $old = $this->repo->read((string) $p['previous_sha256'], false)['package'];
        $new = $this->repo->read((string) $p['package_sha256'], false)['package'];
        if (($stop = $this->tooManyNewColumns($new, $old)) !== null) {
            $ctx->log($stop, 'warn', 'new_columns');
            $data = ['passed' => false, 'summary' => $stop, 'upgrade_status' => 'skipped', 'package_sha256' => (string) $p['package_sha256'], 'previous_sha256' => (string) $p['previous_sha256'], 'review_id' => $p['review_id'] ?? null];

            return $this->done($ctx, 'SUCCEEDED', ['outcome' => 'succeeded'] + $data, 'drill.done', [], $data);
        }
        [$company, $created] = $this->step($ctx, 'sandbox', fn () => $sb->acquire($p, (int) $ctx->task->id));
        $this->setExt($ctx, ['child_key' => 'sandbox:'.$company.($created ? ':auto' : '')]);
        $out = ['upgrade_status' => 'skipped', 'undecided' => [], 'migrations' => ['steps' => 0, 'errors' => [], 'patched' => 0], 'diffs' => [], 'missing' => []];
        $passed = false;
        try {
            $path = $this->path($new, $old, (string) $p['previous_sha256']);
            $out['path'] = array_map(self::ver(...), array_column($path, 1));
            [$firstSha, $cur] = $path[0];
            $ctx->progress(15, '装第一版 '.self::ver($cur));
            $bindings = $sb->roleBindings($new, $company);
            foreach (array_reverse($path) as [, $v]) {
                $bindings += $sb->roleBindings($v, $company);
            }
            $res = $this->installer->install($ctx, ['company_id' => $company, 'operator_id' => 0, 'package_sha256' => $firstSha, 'mode' => 'COPY',
                'sandbox' => true, 'require_signed' => false, 'bindings' => $bindings]);
            $instId = (int) $res['installation_id'];
            $this->setExt($ctx, ['installation_id' => $instId]);
            if ($res['status'] === 'failed') {
                $out['upgrade_status'] = 'install_failed';
                $out['summary'] = '第一步装 '.self::ver($cur).' 就没装上'.self::why((array) ($res['errors'] ?? []));
            } else {
                $inst = $this->installations->find($instId);
                $pc = new PortContext($company, 0, (int) $ctx->task->id, $instId, true);
                $upJournal = [];
                $made = []; // 新建出来的栏目：编号 => 名字，写原因时用
                $hops = [...array_slice($path, 1), [(string) $p['package_sha256'], $new]];
                foreach ($hops as $n => [$sha, $next]) {
                    $step = '从 '.self::ver($cur).' 升到 '.self::ver($next);
                    $ctx->progress(30 + intdiv(40 * $n, count($hops)), $step);
                    $installed = $this->installations->keys($instId);
                    $prodNow = $life->prodNow($inst);
                    $ours = $life->mirror($inst, $cur, $pc, $prodNow);
                    // 一次试升级里要升好几回，编号前缀每回都不一样，和客户那边「每次升级是一个新任务」一致
                    $up = $this->step($ctx, $next === $new ? 'upgrade' : 'upgrade:'.self::ver($next), function () use ($ctx, $cur, $next, $ours, $installed, $prodNow, $company, $bindings, $instId, $n, &$upJournal, &$made): array { // 不能用箭头函数：它按值带变量，撤回清单和名字会丢
                        return (new Upgrader())->upgrade($cur, $next, $ours, $installed, $prodNow, AccessMembersWriter::wrap($this->writers->make($company, Operator::id(0)), $company, Operator::id(0)),
                        ['bindings' => $bindings, 'tag' => UpgradeHandler::tag($instId, (int) $ctx->task->id).'n'.$n],
                        function (string $m, string $o, array $e = []) use (&$upJournal, &$made, $ctx) {
                            $upJournal[] = $e;
                            if ($o === 'column_created' && preg_match('/「(.*)」/u', $m, $x)) {
                                $made[(string) $e['col']] = $x[1];
                            }
                            $ctx->log($m, 'info', mb_substr($o, 0, 40));
                        });
                    });
                    $out['upgrade_status'] = $up['status'];
                    $out['undecided'] = $up['undecided'];
                    $out['errors'] = array_slice($up['errors'], 0, 50);
                    if (! in_array($up['status'], ['succeeded', 'partial'], true)) {
                        $names = array_values(array_unique([...UpgradeHandler::names($up['errors'], $cur, $next, ($up['installed_keys'] ?? []) + $installed),
                            ...array_values(array_intersect_key($made, array_flip(array_map(static fn ($e) => (string) ($e['object_key'] ?? ''), $up['errors']))))]));
                        $out['summary'] = $step.'没成功'.($names !== [] ? '，没升上去的是「'.implode('」「', array_slice($names, 0, 5)).'」' : '').self::why($up['errors']);
                        break;
                    }
                    $top = $life->topUp($next, $up['installed_keys'], (int) $inst->system_id, $pc, ['bindings' => $bindings, 'sandbox' => true]);
                    $upJournal = array_merge($upJournal, $top['journal']);
                    $this->installations->saveObjects($instId, $top['installed'], $next);
                    $this->installations->update($instId, ['version' => self::ver($next), 'package_sha256' => $sha]);
                    $inst = $this->installations->find($instId);
                    $plan = $next->ofType('migration') === [] ? ['steps' => [], 'errors' => []] : (new MigrationExecutor())->plan($next, self::ver($cur), self::ver($next));
                    $out['migrations'] = ['steps' => count($plan['steps']), 'errors' => $plan['errors'], 'patched' => 0];
                    if ($this->ports->batch2() && $plan['steps'] !== [] && $plan['errors'] === []) {
                        $mx = (new MigrationExecutor())->execute($plan['steps'], $top['installed'], $life->fieldIdsFn($company), $this->ports->migration($pc, $next === $new ? 'drill' : 'drill'.$n), $instId);
                        $out['migrations']['patched'] = $mx['patched'];
                        $out['migrations']['errors'] = $mx['errors'];
                    }
                    $rt = $sb->roundTrip($next, $inst, $pc, $life);
                    $out['missing'] = array_values(array_filter($rt['diffs'], static fn ($d) => $d['op'] === 'missing'));
                    $out['diffs'] = array_slice($rt['diffs'], 0, 200);
                    if ($out['missing'] !== [] || $out['migrations']['errors'] !== []) {
                        $lost = UpgradeHandler::names(array_map(static fn ($d) => ['object_key' => $d['key'] ?? ''], $out['missing']), $cur, $next, []);
                        $out['summary'] = $step.($lost !== [] ? '以后，少了或被改坏了「'.implode('」「', array_slice($lost, 0, 5)).'」' : '以后，内容对不上').self::why($up['errors'] ?: array_map(static fn ($e) => ['message' => '搬数据没成功，'.$e], $out['migrations']['errors']));
                        break;
                    }
                    $cur = $next;
                }
                $passed = $cur === $new;
                if ($passed) {
                    $ctx->progress(75, '断言：再导出与新版比对');
                    $out['g6'] = $sb->smoke($inst, $life, $new)['status'];
                }
                // 撤回：先撤升级，再撤安装
                $ctx->progress(85, '撤回演练');
                $pi = new PackageInstaller($this->ports->registry($pc), $this->ports->assets($pc));
                $w = $this->writers->make($company, Operator::id(0));
                $rb1 = $pi->rollback($upJournal, UndoScope::limit($w, $upJournal));
                $rb2 = $pi->rollback($this->installations->journal($this->installations->find($instId)), UndoScope::limit($w, $this->installations->journal($this->installations->find($instId))));
                $this->installations->update($instId, ['status' => 'ROLLED_BACK']);
                $out['cleanup'] = ['ok' => $rb1['ok'] && $rb2['ok'], 'incomplete' => array_merge($rb1['incomplete'], $rb2['incomplete'])];
            }
        } finally {
            $destroyErr = $sb->release($company, $created, (bool) ($p['keep_sandbox'] ?? false));
        }
        $data = ['passed' => $passed, 'package_sha256' => (string) $p['package_sha256'], 'previous_sha256' => (string) $p['previous_sha256'], 'sandbox_company_id' => $company,
            'sandbox_destroyed' => $created && empty($p['keep_sandbox']) && $destroyErr === null, 'review_id' => $p['review_id'] ?? null] + $out;
        $ctx->log('升级演练'.($passed ? '通过' : '不通过').'：'.$out['upgrade_status'], $passed ? 'info' : 'warn', 'done');

        return $this->done($ctx, 'SUCCEEDED', ['outcome' => 'succeeded'] + $data, 'drill.done', [], $data);
    }

    /**
     * 要走一遍的版本：第一个上架版本起，到上一版为止。只从上一版升的话，每版只加一个栏目时看不出前后几次撞在一起。
     *
     * @return non-empty-list<array{0: string, 1: PortablePackage}>
     */
    private function path(PortablePackage $new, PortablePackage $old, string $oldSha): array
    {
        $code = (string) ($new->manifest['package']['id'] ?? '');
        $shas = [];
        foreach ($code === '' ? [] : DB::table('pkg_signatures as s')->join('pkg_blobs as b', 'b.sha256', '=', 's.blob_sha256')->where('b.product_code', $code)->orderBy('s.id')->get(['s.blob_sha256', 'b.version']) as $r) {
            $shas[(string) $r->version] = (string) $r->blob_sha256;
        }
        uksort($shas, version_compare(...));
        $path = [];
        foreach ($shas as $ver => $sha) {
            if (version_compare((string) $ver, self::ver($old)) < 0) {
                $path[] = [$sha, $this->repo->read($sha, false)['package']];
            }
        }
        $path[] = [$oldSha, $old];
        $max = max(2, (int) config('installer_market.drill_max_versions', 20));

        return count($path) > $max ? [$path[0], ...array_slice($path, 1 - $max)] : $path;
    }

    private static function ver(PortablePackage $p): string
    {
        return (string) ($p->manifest['package']['version'] ?? '');
    }

    /** @param  list<array<string, mixed>>  $errors */
    private static function why(array $errors): string
    {
        $m = trim((string) ($errors[0]['message'] ?? ''));

        return $m === '' ? '' : '：'.PlainError::say($m);
    }

    /**
     * 上架拦截（默认不拦；installer_market.upgrade_new_columns_max 配成 1 就拦）。给还没换上「新栏目带任务号」修法的环境先挡着：
     * 那里每次升级都从同一个号起给新栏目编号，从第一个上架版本起一共新加两个以上，就可能写到客户原有的栏目上。
     * 所以按「第一个上架版本之后一共新加过几个」算，不只和上一版比。
     */
    private function tooManyNewColumns(PortablePackage $new, PortablePackage $old): ?string
    {
        $max = (int) config('installer_market.upgrade_new_columns_max', 0);
        if ($max < 1) {
            return null;
        }
        $code = (string) ($new->manifest['package']['id'] ?? '');
        $first = $old;
        $seen = $old->ofType('column') + $new->ofType('column');
        foreach ($code === '' ? [] : DB::table('pkg_signatures as s')->join('pkg_blobs as b', 'b.sha256', '=', 's.blob_sha256')->where('b.product_code', $code)->orderBy('s.id')->pluck('s.blob_sha256') as $i => $sha) {
            $v = $this->repo->read((string) $sha, false)['package'];
            $first = $i === 0 ? $v : $first;
            $seen += $v->ofType('column');
        }
        $names = array_values(array_map(static fn ($o) => '「'.($o['name'] ?? $o['data']['name'] ?? '').'」', array_diff_key($seen, $first->ofType('column'))));
        if (count($names) <= $max) {
            return null;
        }

        return '从第一个上架版本到这一版，一共新加了 '.count($names).' 个栏目（'.implode('、', array_slice($names, 0, 5)).(count($names) > 5 ? ' 等' : '').'）。现在的升级程序新加两个以上栏目时，可能写到客户原有的栏目上，修好前先不能上架。请先把新功能放进原有栏目，或等平台通知后再提交';
    }

    public function recover(TaskContext $ctx): array
    {
        $ext = $this->ext($ctx);
        $instId = (int) ($ext?->installation_id ?? 0);
        if ($instId > 0 && ($inst = $this->installations->find($instId)) !== null) {
            $pc = new PortContext((int) $inst->company_id, 0, (int) $ctx->task->id, $instId, true);
            try {
                (new PackageInstaller($this->ports->registry($pc), $this->ports->assets($pc)))->rollback($this->installations->journal($inst), UndoScope::limit($this->writers->make((int) $inst->company_id, Operator::id(0)), $this->installations->journal($inst)));
            } catch (\Throwable) {
            }
            $this->installations->update($instId, ['status' => 'ROLLED_BACK']);
        }
        if (str_ends_with((string) ($ext?->child_key ?? ''), ':auto')) {
            app(ReviewSandbox::class)->release((int) explode(':', (string) $ext->child_key)[1], true, false);
        }

        return parent::recover($ctx);
    }
}
