<?php

namespace Jdy2\TenantKit\Portable;

use Jdy2\TenantKit\Adapters\DataFactory;
use Jdy2\TenantKit\Merge\ProductionWriter;
use Jdy2\TenantKit\Merge\WriteFailure;
use Jdy2\TenantKit\Merge3\ThreeWayMerger;

/**
 * 合并之后的补装（MergeApplier 之后、示例数据之前）：
 *  1. 成环的关联引用表单再存一版（把定义引用补齐）；
 *  2. 推迟的打印模板（引用了二维码配置）；
 *  3. 看板 / 聚合页：pageId、数据流令牌、数据流输出字段按名回查后建定义并发布；
 *  4. 发布范围：按包里的模板（角色已展开）写；装进已有系统默认灰度 —— 只给安装人，等「全员上线」再写（goLive）。
 *
 * 补偿记录沿用 MergeApplier 的 op（definition_saved / print_created / page_published / form_published），
 * 同一个 Rollbacker 就能逆序撤掉。
 */
final class PostInstaller
{
    private PortableRefs $refs;

    public function __construct()
    {
        $this->refs = new PortableRefs();
    }

    /**
     * @param  array<string, string>  $installed  业务键 → 真实逻辑键（会补上打印模板）
     * @param  array<string, mixed>  $opt  {only?: list<业务键>（升级只重写变了的）, keep_scopes?: bool（升级：不动已有发布范围）,
     *                                     installer_iam_user_id?: int, admin_iam_user_ids?: list<int>（在职超级管理员，给只许管理员看的页面用）}
     * @param  callable|null  $dfFields  数据流业务键 → [字段名 => fieldId]（DataFactory::fieldsResolver）
     * @return array{journal: list<array<string, mixed>>, changes: list<string>, errors: list<array<string, mixed>>, pending_publish: list<string>}
     */
    public function run(PortablePackage $pkg, LocalizedPlan $plan, array &$installed, ProductionWriter $w, InstallScope $scope, array $opt = [], ?callable $dfFields = null): array
    {
        $journal = [];
        $changes = [];
        $errors = [];
        $pending = [];
        $only = isset($opt['only']) ? array_flip((array) $opt['only']) : null;
        $sys = (int) substr((string) ($installed['sys'] ?? ''), 4);
        $idScope = function () use (&$installed, $scope, $w): InstallScope {
            $s = $scope->withMode(InstallScope::ID)->withLatestDefinition(static fn (int $app, int $col): ?int => $w->latestDefinitionId($app, $col));
            $s->keys = $installed + $scope->keys;

            return $s;
        };
        $colOf = static function (string $biz) use (&$installed): ?int {
            $l = $installed[$biz] ?? null;

            return $l !== null && preg_match('/^col:(\d+)$/', $l, $m) ? (int) $m[1] : null;
        };

        // 1 关联引用成环的表单再存一版
        foreach ($plan->resaveForms as $biz) {
            $o = $pkg->get($biz);
            if ($o === null || ($only !== null && ! isset($only[$biz]))) {
                continue;
            }
            try {
                $col = $colOf('col:'.substr($biz, 5));
                $d = $this->refs->fromPortable($o['data'], $idScope(), $biz);
                $schema = ['formSchema' => (array) ($d['formSchema'] ?? []), 'fieldSchema' => (array) ($d['fieldSchema'] ?? [])];
                $schema['formSchema']['fieldCodeSeq'] = $plan->codeSeq[$biz] ?? (int) ($o['meta']['code_seq'] ?? 0);
                foreach ((array) ($d['extra'] ?? []) as $k => $v) {
                    $schema[$k] = $v;
                }
                $def = $w->createDefinition($sys, (int) $col, $schema);
                $journal[] = ['op' => 'definition_saved', 'app' => $sys, 'col' => $col, 'def' => $def, 'old_schema' => null, 'col_is_new' => $plan->newSystem || ! $plan->base->has('col:'.$col)];
                $changes[] = '表单「'.$o['name'].'」再存一版（补齐互相关联的引用）';
            } catch (\Throwable $e) {
                $errors[] = self::err('definitions', $biz, $e);
            }
        }

        // 2 推迟的打印模板
        foreach ($plan->deferred as $biz => $o) {
            if ($o['type'] !== 'print' || ($only !== null && ! isset($only[$biz]))) {
                continue;
            }
            try {
                $col = (int) $colOf((string) $o['parent']);
                $d = $this->refs->fromPortable($o['data'], $idScope(), $biz);
                $existing = $installed[$biz] ?? null;
                if ($existing !== null && preg_match('#^print:\d+/(\d+)$#', $existing, $m)) {
                    $w->updatePrintTemplate($sys, (int) $m[1], (string) ($d['name'] ?? $o['name']), (array) ($d['body'] ?? []));
                    $journal[] = ['op' => 'print_updated', 'app' => $sys, 'tpl' => (int) $m[1], 'old_name' => (string) ($opt['old_print_names'][$biz] ?? $o['name']), 'old_body' => (array) ($opt['old_print_bodies'][$biz] ?? [])];
                    $changes[] = '更新打印模板「'.$o['name'].'」';

                    continue;
                }
                $tpl = $w->createPrintTemplate($sys, $col, (string) ($d['name'] ?? $o['name']), (array) ($d['body'] ?? []));
                $installed[$biz] = 'print:'.$sys.'/'.$tpl;
                $journal[] = ['op' => 'print_created', 'app' => $sys, 'tpl' => $tpl];
                $changes[] = '新建打印模板「'.$o['name'].'」';
            } catch (\Throwable $e) {
                $errors[] = self::err('prints', $biz, $e);
            }
        }

        $gray = $plan->gray;
        $grayScopes = isset($opt['installer_iam_user_id']) && (int) $opt['installer_iam_user_id'] > 0
            ? [['data_scope' => 'manage_all', 'member_scope' => 'custom', 'sort_order' => 0, 'iam_user_ids' => [(int) $opt['installer_iam_user_id']]]]
            : null;
        $donePublish = [];

        // 3 看板 / 聚合页
        foreach ($plan->deferred as $biz => $o) {
            if ($o['type'] !== 'page' || ($only !== null && ! isset($only[$biz]))) {
                continue;
            }
            try {
                $slug = substr($biz, 5);
                $col = (int) $colOf('col:'.$slug);
                $schema = (array) ($o['data']['schema'] ?? []);
                if ($dfFields !== null) {
                    $schema = DataFactory::bindPageFields($schema, $dfFields, $biz);
                }
                $schema = $this->refs->fromPortable($schema, $idScope(), $biz);
                $old = $w->publishedPageDefinitionId($sys, $col);
                if ($old !== null) {
                    // 先把正在用的这一版原样再发一次：发不出去（比如名单里有被冻结的员工）就在这里停，不留下一版没发布的新稿
                    $w->publishPage($sys, $col, $old, null);
                }
                $def = $w->createPageDefinition($sys, $col, (string) ($o['data']['kind'] ?? 'dashboard'), $schema);
                $scopes = null;
                if ($old === null && ($o['meta']['audience'] ?? '') === 'admins') {
                    // 升级时另放的新看板：只发给系统管理员；一位都发不到就先不发布，不能落到「不给范围 = 全员可见」，也不因为这个让整次升级失败
                    [$sent, $missed] = $this->publishToAdmins($w, $sys, $col, $def, (array) ($opt['admin_iam_user_ids'] ?? []));
                    $why = [];
                    foreach (array_count_values($missed) as $m => $n) {
                        $why[] = $n.' 位没发到：'.$m;
                    }
                    $who = match (true) {
                        $sent === [] && $missed === [] => '先存着，没有发布，现在谁都打不开。没找到系统管理员，请先设一位，再把这个栏目给他看',
                        $sent === [] => '先存着，没有发布，现在谁都打不开。系统管理员里有 '.implode('；', $why),
                        $missed !== [] => '只给系统管理员看，其中有 '.implode('；', $why),
                        default => '只给系统管理员看',
                    };
                    $name = (string) ($pkg->get('col:'.$slug)['name'] ?? $o['name']);
                    $notice = ['notice' => ['page:'.$slug => ThreeWayMerger::sideNotice($name, DashboardDefaults::scope($o) === 'all', $who)]];
                    $journal[] = $notice + ($sent !== [] ? ['op' => 'page_published', 'app' => $sys, 'col' => $col, 'new' => $def, 'old' => null]
                        : ['op' => 'definition_saved', 'app' => $sys, 'col' => $col, 'def' => $def, 'old_schema' => null, 'col_is_new' => true]);
                    $changes[] = '新建页面「'.$o['name'].'」，'.$who;
                    $installed['page:'.$slug] = 'page:'.$col;

                    continue;
                }
                if (! ($opt['keep_scopes'] ?? false) && $old === null) {
                    $scopes = $gray ? $grayScopes : $this->scopes($pkg->get('publish:'.$slug), $idScope());
                    $donePublish['publish:'.$slug] = true;
                    if ($gray) {
                        $pending[] = 'publish:'.$slug;
                    }
                }
                $w->publishPage($sys, $col, $def, $scopes);
                $installed['page:'.$slug] = 'page:'.$col;
                $journal[] = ['op' => 'page_published', 'app' => $sys, 'col' => $col, 'new' => $def, 'old' => $old];
                $changes[] = ($old === null ? '新建' : '更新').'页面「'.$o['name'].'」';
            } catch (\Throwable $e) {
                $errors[] = self::err('pages', $biz, $e);
            }
        }

        // 4 发布范围
        if (! ($opt['keep_scopes'] ?? false)) {
            foreach ($plan->publish as $biz => $o) {
                if (isset($donePublish[$biz]) || ($only !== null && ! isset($only[$biz]))) {
                    continue;
                }
                if ($gray) {
                    $pending[] = $biz;

                    continue;
                }
                try {
                    $col = (int) $colOf('col:'.substr($biz, 8));
                    $w->publishForm($sys, $col, $this->scopes($o, $idScope()));
                    $installed[$biz] = 'publish:'.$col;
                    $journal[] = ['op' => 'form_published', 'app' => $sys, 'col' => $col];
                    $changes[] = '按包里的模板写「'.$pkg->get('col:'.substr($biz, 8))['name'].'」的发布范围';
                } catch (\Throwable $e) {
                    $errors[] = self::err('publish', $biz, $e);
                }
            }
        }

        return ['journal' => $journal, 'changes' => $changes, 'errors' => $errors, 'pending_publish' => array_values(array_unique($pending))];
    }

    /**
     * 新页面只发给系统管理员。企业服务对名单是整份拒绝：里面有一位被冻结，谁都发不到。整份发不出去就一位一位加，发不到的那位不算进名单。
     *
     * @param  list<int|string>  $admins
     * @return array{0: list<int>, 1: array<int, string>} [发到的人, 没发到的人 => 原因和怎么办]
     */
    private function publishToAdmins(ProductionWriter $w, int $sys, int $col, int $def, array $admins): array
    {
        $admins = array_values(array_unique(array_filter(array_map('intval', $admins))));
        $publish = static fn (array $ids) => $w->publishPage($sys, $col, $def, [['data_scope' => 'manage_all', 'member_scope' => 'custom', 'sort_order' => 0, 'iam_user_ids' => $ids]]);
        if ($admins === []) {
            return [[], []];
        }
        try {
            $publish($admins);

            return [$admins, []];
        } catch (\Throwable $e) {
            if (count($admins) === 1) {
                return [[], [$admins[0] => self::notSent($e)]];
            }
        }
        $sent = [];
        $missed = [];
        foreach ($admins as $id) {
            try {
                $publish([...$sent, $id]);
                $sent[] = $id;
            } catch (\Throwable $e) {
                $missed[$id] = self::notSent($e);
            }
        }

        return [$sent, $missed];
    }

    /** 没发到的原因和怎么办，给客户看的 */
    private static function notSent(\Throwable $e): string
    {
        $frozen = str_contains($e->getMessage(), '冻结');

        return match (true) {
            $frozen && $e instanceof WriteFailure && $e->step === 'access_members' => '加不进这个系统的「已授权人员」，因为里面有已冻结的员工。请先到「组织权限 → 系统管理」移除已冻结的员工，再把这个栏目给他看；他自己被冻结的，要先解冻',
            $frozen => '账号已冻结。请先解冻，再把这个栏目给他看',
            default => '没发成（'.$e->getMessage().'）。请稍后再把这个栏目给他看',
        };
    }

    /**
     * 灰度上线 → 全员上线：把挂起的发布范围按包里的模板写下去（「我的应用 → 全员上线」）。
     *
     * @param  list<string>  $pending  run() 返回的 pending_publish
     * @param  array<string, string>  $installed
     * @return list<array<string, mixed>> 补偿记录
     */
    public function goLive(PortablePackage $pkg, array $pending, array $installed, ProductionWriter $w, InstallScope $scope): array
    {
        $journal = [];
        $sys = (int) substr((string) ($installed['sys'] ?? ''), 4);
        $s = $scope->withMode(InstallScope::ID);
        $s->keys = $installed + $scope->keys;
        foreach ($pending as $biz) {
            $o = $pkg->get($biz);
            $col = (int) substr((string) ($installed['col:'.substr($biz, 8)] ?? ''), 4);
            if ($o === null || $col <= 0) {
                continue;
            }
            $w->publishForm($sys, $col, $this->scopes($o, $s));
            $journal[] = ['op' => 'form_published', 'app' => $sys, 'col' => $col];
        }

        return $journal;
    }

    /** @return list<array<string, mixed>>|null */
    private function scopes(?array $publish, InstallScope $s): ?array
    {
        if ($publish === null) {
            return null;
        }
        $d = $this->refs->fromPortable($publish['data'], $s, (string) $publish['key']);
        $out = [];
        foreach ((array) ($d['scopes'] ?? []) as $i => $x) {
            $out[] = [
                'data_scope' => (string) $x['data_scope'],
                'member_scope' => (string) $x['member_scope'],
                'sort_order' => (int) ($x['sort_order'] ?? $i),
                'name' => $x['name'] ?? null,
                'iam_user_ids' => array_values(array_map('intval', (array) ($x['iam_user_ids'] ?? []))),
            ];
        }

        return $out;
    }

    private static function err(string $step, string $key, \Throwable $e): array
    {
        return $e instanceof WriteFailure ? $e->toArray() : ['step' => $step, 'object_key' => $key, 'message' => $e->getMessage(), 'http_status' => 0];
    }
}
