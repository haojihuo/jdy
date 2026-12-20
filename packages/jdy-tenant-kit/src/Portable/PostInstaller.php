<?php

namespace Jdy2\TenantKit\Portable;

use Jdy2\TenantKit\Adapters\DataFactory;
use Jdy2\TenantKit\Merge\ProductionWriter;
use Jdy2\TenantKit\Merge\WriteFailure;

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
     *                                     installer_iam_user_id?: int}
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
                $def = $w->createPageDefinition($sys, $col, (string) ($o['data']['kind'] ?? 'dashboard'), $schema);
                $scopes = null;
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
