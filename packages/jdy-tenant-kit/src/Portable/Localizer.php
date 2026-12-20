<?php

namespace Jdy2\TenantKit\Portable;

use Jdy2\TenantKit\Package\LogicalPackage;
use Jdy2\TenantKit\Support\Ids;

/**
 * 可移植层 → 逻辑层（M3 §3.1 Localizer，安装时执行）。
 *
 *  - 每个业务键分一个 ≥ Ids::NEW_OBJECT_FLOOR 的临时 id（col:hazard → col:1000000001）；目标是已有系统时 sys 映射到真实 system_id；
 *  - role:* 按向导绑定展开成成员（审批成员是 {id,name}，发布范围是 iam_user_id）；
 *  - asset:* 换成目标企业 oss 的文件 id（PackageInstaller 先上传）；
 *  - 选项本地化（M3 §4.4）：向导改过的选项值连同审批条件、数据流里同名的值一起替换；
 *  - 表单 fieldCodeSeq 从 manifest 的 code_seq 还原；装进已有系统时抬到 ≥ 10000（M3 §3.3，防止 code 撞车）；
 * 得到 target（配合空 base，或装进已有系统时 base = 该系统现状），交给 MergeApplier::apply —— 安装、委托发布、升级用同一个合并引擎。
 *
 * 临时 id 的发放顺序：表单之间有「关联数据」引用（sourceDefinitionId → form:x）时，被引用的表单先发号，
 * 因为 MergeApplier 按逻辑键顺序建定义、建到引用方时才去查被引用表单的最新定义 id；成环的记进 resaveForms，合并后再存一版。
 *
 * rehydrate()：升级时把「已装版本包 / 新版本包」按本实例的 installedKeys 还原成生产 id 空间的逻辑包（已有对象用真实 id，新对象发临时 id）。
 */
final class Localizer
{
    private PortableRefs $refs;

    public function __construct()
    {
        $this->refs = new PortableRefs();
    }

    /**
     * @param  array<string, mixed>  $opt  {
     *     target: new_system | into_system,
     *     system_id?: int, parent_column_id?: int, as_group?: bool,   // into_system
     *     existing?: LogicalPackage,                                     // into_system：目标系统现状（TenantReader）
     *     bindings: {role:x: [{id, name}]}, assets: {sha: {id, url}}, resolved: {tool:x: 'tool:77'},
     *     option_overrides: {'form:x/code': [新选项标题...]},
     *     tag: 'mk<installation_id>', installer_iam_user_id?: int, gray_release?: bool
     * }
     */
    public function localize(PortablePackage $pkg, array $opt): LocalizedPlan
    {
        $into = ($opt['target'] ?? 'new_system') === 'into_system';
        $existing = $opt['existing'] ?? null;
        if ($into && ! $existing instanceof LogicalPackage) {
            throw new \InvalidArgumentException('装进已有系统要传 existing（目标系统现状）');
        }
        $kind = $pkg->kind();
        if (! in_array($kind, ['system', 'template.form'], true)) {
            throw new \InvalidArgumentException($kind.' 是挂到已有表单的模板，用 TemplateInstaller 安装');
        }
        $next = Ids::NEW_OBJECT_FLOOR + 1;
        $keyMap = [];
        $sysKey = $into ? 'sys:'.(int) $opt['system_id'] : 'sys:'.($next++);
        $keyMap['sys'] = $sysKey;
        $sysId = Ids::of($sysKey);

        // 1 栏目临时 id：被关联引用的表单先发号
        $plan = null;
        $order = $this->columnOrder($pkg, $cycles);
        $asGroup = $into && ($opt['as_group'] ?? false) && $kind === 'system';
        if ($asGroup) {
            $keyMap['col:__group'] = 'col:'.($next++);
        }
        foreach ($order as $colBiz) {
            $t = $next++;
            $slug = substr($colBiz, 4);
            $keyMap[$colBiz] = 'col:'.$t;
            foreach (['form', 'flow', 'page', 'publish'] as $p) {
                $keyMap[$p.':'.$slug] = $p.':'.$t;
            }
        }
        foreach (array_keys($pkg->ofType('print')) as $pk) {
            $keyMap[$pk] = 'print:'.$sysId.'/'.($next++);
        }
        foreach ((array) ($opt['resolved'] ?? []) as $biz => $logical) {
            $keyMap[(string) $biz] = (string) $logical;
        }

        $base = $into ? $existing : new LogicalPackage();
        $target = new LogicalPackage(['systems' => [$sysId], 'source' => 'market']);
        if ($into) {
            foreach ($existing->objects as $k => $o) {
                $target->objects[$k] = $o;
            }
        }
        $gray = $into ? (bool) ($opt['gray_release'] ?? true) : (bool) ($opt['gray_release'] ?? false);
        $scope = new InstallScope($keyMap, (array) ($opt['bindings'] ?? []), [], (array) ($opt['assets'] ?? []), InstallScope::LOGICAL);
        $optionMap = $this->optionRewrites($pkg, (array) ($opt['option_overrides'] ?? []));
        $rootParent = $into && ! empty($opt['parent_column_id']) ? 'col:'.(int) $opt['parent_column_id'] : $sysKey;
        if ($asGroup) {
            $name = (string) ($pkg->ofType('system') !== [] ? array_values($pkg->ofType('system'))[0]['data']['name'] : ($pkg->manifest['package']['name'] ?? '应用'));
            $target->put($keyMap['col:__group'], 'column', $name, $sysKey, $rootParent, ['name' => $name, 'node_type' => 'group']);
            $rootParent = $keyMap['col:__group'];
        }

        $plan = new LocalizedPlan($base, $target, $keyMap, $sysKey, ! $into, [
            'tag' => (string) ($opt['tag'] ?? 'mk'),
            'hidden_fields_mode' => 'hide',
            'gray_release' => $gray,
            'reviewer_iam_user_ids' => isset($opt['installer_iam_user_id']) ? [(int) $opt['installer_iam_user_id']] : [],
        ], $gray);
        foreach ($cycles as $c) {
            $plan->resaveForms[] = $c;
        }

        foreach ($pkg->ofType('column') as $biz => $o) {
            if (isset($o['meta']['sort'], $keyMap[$biz])) {
                $target->meta['column_sort'][$keyMap[$biz]] = (int) $o['meta']['sort'];
            }
        }
        foreach ($pkg->objects as $biz => $o) {
            $type = (string) $o['type'];
            if (! in_array($type, ['system', 'column', 'form', 'approval', 'print', 'page', 'publish_scope'], true)) {
                continue;
            }
            if ($type === 'system') {
                if (! $into) {
                    $target->put($sysKey, 'system', (string) $o['name'], $sysKey, null, $this->dec($this->applyOptions($o['data'], $optionMap), $scope, $biz));
                }

                continue;
            }
            if ($type === 'publish_scope') {
                $plan->publish[$biz] = $o;

                continue;
            }
            $hasLaterRefs = PortableRefs::hasTokens($o['data']) || $this->mentionsKind($o['data'], ['qr:', 'df:']);
            if ($type === 'page' || ($type === 'print' && $hasLaterRefs)) {
                $plan->deferred[$biz] = $o;

                continue;
            }
            if ($hasLaterRefs) {
                throw new LocalizeException('「'.$o['name'].'」里有合并前解析不了的引用（字符串令牌 / 数据流 / 二维码），这类对象暂不支持', $biz);
            }
            $logicalKey = $keyMap[$biz] ?? null;
            if ($logicalKey === null) {
                throw new LocalizeException('对象 '.$biz.' 没有分到目标键', $biz);
            }
            $parent = $o['parent'] === null ? null : ($o['parent'] === 'sys' ? $rootParent : ($keyMap[(string) $o['parent']] ?? null));
            if ($o['parent'] !== null && $parent === null) {
                throw new LocalizeException('对象 '.$biz.' 的父对象 '.$o['parent'].' 不在包里', $biz);
            }
            $data = $this->dec($this->applyOptions($o['data'], $optionMap, $type === 'form' ? $biz : null), $scope, $biz);
            if ($type === 'form') {
                $seq = (int) ($o['meta']['code_seq'] ?? 0);
                if ($into) {
                    $seq = max($seq, (int) ($opt['code_seq_floor'] ?? 10000));
                }
                if ($seq > 0 || array_key_exists('code_seq', (array) $o['meta'])) {
                    $data['formSchema'] = (array) ($data['formSchema'] ?? []);
                    $data['formSchema']['fieldCodeSeq'] = $seq;
                }
                $plan->codeSeq[$biz] = $seq;
            }
            if ($type === 'print') {
                $data = ['name' => $data['name'] ?? $o['name'], 'is_default' => (bool) ($o['meta']['default'] ?? false)] + $data;
            }
            $target->put($logicalKey, $type, (string) $o['name'], $sysKey, $parent, $data);
        }

        return $plan;
    }

    /**
     * 升级：已装版本包 / 新版本包 → 生产 id 空间的逻辑包（已有对象 = installedKeys 里的真实键，新对象发临时 id）。
     * 看板与引用二维码的打印不进逻辑包（由 PostInstaller 比对后补写），发布范围不进（永不覆盖客户的，04 §4.2）。
     *
     * @param  array<string, string>  $installed  业务键 → 真实逻辑键（ins_objects）
     * @param  array<string, mixed>  $opt  bindings / assets / tag
     */
    public function rehydrate(PortablePackage $pkg, array $installed, array $opt = []): LocalizedPlan
    {
        $sysKey = (string) ($installed['sys'] ?? '');
        if ($sysKey === '') {
            throw new \InvalidArgumentException('installedKeys 里没有 sys');
        }
        $sysId = Ids::of($sysKey);
        $next = Ids::NEW_OBJECT_FLOOR + 1;
        $keyMap = $installed;
        foreach ($this->columnOrder($pkg, $cycles) as $colBiz) {
            if (isset($keyMap[$colBiz])) {
                continue;
            }
            $t = $next++;
            $slug = substr($colBiz, 4);
            $keyMap[$colBiz] = 'col:'.$t;
            foreach (['form', 'flow', 'page', 'publish'] as $p) {
                $keyMap[$p.':'.$slug] ??= $p.':'.$t;
            }
        }
        foreach (array_keys($pkg->ofType('print')) as $pk) {
            $keyMap[$pk] ??= 'print:'.$sysId.'/'.($next++);
        }
        $scope = new InstallScope($keyMap, (array) ($opt['bindings'] ?? []), (array) ($opt['field_map'] ?? []), (array) ($opt['assets'] ?? []), InstallScope::LOGICAL);
        $target = new LogicalPackage(['systems' => [$sysId], 'source' => 'market-upgrade']);
        $plan = new LocalizedPlan(new LogicalPackage(), $target, $keyMap, $sysKey, false, ['tag' => (string) ($opt['tag'] ?? 'mk'), 'hidden_fields_mode' => 'hide', 'gray_release' => false]);
        foreach ($cycles as $c) {
            $plan->resaveForms[] = $c;
        }
        foreach ($pkg->objects as $biz => $o) {
            $type = (string) $o['type'];
            if (! in_array($type, ['system', 'column', 'form', 'approval', 'print', 'page', 'publish_scope'], true)) {
                continue;
            }
            if ($type === 'publish_scope') {
                $plan->publish[$biz] = $o;

                continue;
            }
            if ($type === 'page' || ($type === 'print' && (PortableRefs::hasTokens($o['data']) || $this->mentionsKind($o['data'], ['qr:'])))) {
                $plan->deferred[$biz] = $o;

                continue;
            }
            $logicalKey = $type === 'system' ? $sysKey : ($keyMap[$biz] ?? null);
            if ($logicalKey === null) {
                throw new LocalizeException('对象 '.$biz.' 没有分到目标键', $biz);
            }
            $parent = $o['parent'] === null ? null : ($o['parent'] === 'sys' ? $sysKey : ($keyMap[(string) $o['parent']] ?? null));
            $data = $this->dec($o['data'], $scope, $biz);
            if ($type === 'form') {
                $data['formSchema'] = (array) ($data['formSchema'] ?? []);
                $data['formSchema']['fieldCodeSeq'] = (int) ($o['meta']['code_seq'] ?? 0);
            }
            if ($type === 'print') {
                $data = ['name' => $data['name'] ?? $o['name'], 'is_default' => (bool) ($o['meta']['default'] ?? false)] + $data;
            }
            $target->put($logicalKey, $type, (string) $o['name'], $sysKey, $parent, $data);
        }

        return $plan;
    }

    private function dec(mixed $data, InstallScope $scope, string $biz): mixed
    {
        return $this->refs->fromPortable($data, $scope, $biz);
    }

    /**
     * 栏目发号顺序：父在子前不重要（MergeApplier 按深度建栏目），要紧的是「被关联引用的表单先建」。
     *
     * @param  list<string>  $cycles  输出：成环时需要合并后再存一版的表单业务键
     * @return list<string> 栏目业务键
     */
    private function columnOrder(PortablePackage $pkg, ?array &$cycles = null): array
    {
        $cycles = [];
        $cols = array_keys($pkg->ofType('column'));
        $deps = [];
        foreach ($cols as $c) {
            $slug = substr($c, 4);
            $form = $pkg->get('form:'.$slug);
            $deps[$c] = [];
            if ($form === null) {
                continue;
            }
            foreach (PortablePackage::refsIn($form['data']) as $r) {
                if (str_starts_with($r, 'form:') && $r !== 'form:'.$slug && $pkg->has('col:'.substr($r, 5))) {
                    $deps[$c][] = 'col:'.substr($r, 5);
                }
            }
        }
        $out = [];
        $state = [];
        $visit = function (string $c) use (&$visit, &$out, &$state, $deps, &$cycles): void {
            if (($state[$c] ?? 0) === 2) {
                return;
            }
            if (($state[$c] ?? 0) === 1) {
                $cycles[] = 'form:'.substr($c, 4);

                return;
            }
            $state[$c] = 1;
            foreach ($deps[$c] ?? [] as $d) {
                $visit($d);
            }
            $state[$c] = 2;
            $out[] = $c;
        };
        foreach ($cols as $c) {
            $visit($c);
        }
        $cycles = array_values(array_unique($cycles));

        return $out;
    }

    /** @param list<string> $prefixes */
    private function mentionsKind(mixed $data, array $prefixes): bool
    {
        foreach (PortablePackage::refsIn($data) as $r) {
            foreach ($prefixes as $p) {
                if (str_starts_with($r, $p)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 选项本地化：{'form:x/code': [新标题...]} → 旧标题 → 新标题（按位置对应；新列表更长的部分是新增选项）。
     *
     * @return array{fields: array<string, array<string, mixed>>, values: array<string, string>}
     */
    private function optionRewrites(PortablePackage $pkg, array $overrides): array
    {
        $fields = [];
        $values = [];
        foreach ($overrides as $fk => $labels) {
            if (! preg_match('#^(form:[^/]+)/(.+)$#', (string) $fk, $m)) {
                continue;
            }
            $allowed = false;
            foreach ((array) ($pkg->manifest['localizable'] ?? []) as $l) {
                if ($l['form'] === $m[1] && $l['code'] === $m[2]) {
                    $allowed = true;
                }
            }
            if (! $allowed) {
                throw new LocalizeException('字段 '.$fk.' 不是可本地化选项，不能改', $fk);
            }
            $form = $pkg->get($m[1]);
            foreach ((array) ($form['data']['fieldSchema'] ?? []) as $f) {
                if (($f['code'] ?? null) !== $m[2]) {
                    continue;
                }
                $old = array_values(array_map(static fn ($o) => is_array($o) ? (string) ($o['label'] ?? '') : (string) $o, (array) ($f['specialSettings']['options'] ?? [])));
                $new = array_values(array_map('strval', (array) $labels));
                foreach ($old as $i => $label) {
                    if (isset($new[$i]) && $new[$i] !== $label) {
                        $values[$label] = $new[$i];
                    }
                }
                $fields[$m[1]][$m[2]] = $new;
            }
        }

        return ['fields' => $fields, 'values' => $values];
    }

    private function applyOptions(mixed $data, array $map, ?string $formBiz = null): mixed
    {
        if ($map['fields'] === [] && $map['values'] === []) {
            return $data;
        }
        if ($formBiz !== null && isset($map['fields'][$formBiz]) && is_array($data)) {
            foreach ((array) ($data['fieldSchema'] ?? []) as $i => $f) {
                $new = $map['fields'][$formBiz][(string) ($f['code'] ?? '')] ?? null;
                if ($new !== null) {
                    $data['fieldSchema'][$i]['specialSettings']['options'] = array_map(static fn (string $l) => ['label' => $l], $new);
                }
            }

            return $data;
        }
        if ($formBiz === null) {
            return $this->replaceValues($data, $map['values']);
        }

        return $data;
    }

    private function replaceValues(mixed $v, array $values): mixed
    {
        if ($values === []) {
            return $v;
        }
        if (is_string($v)) {
            if (isset($values[$v])) {
                return $values[$v];
            }
            foreach ($values as $old => $new) {
                $v = str_replace(["'".$old."'", '"'.$old.'"'], ["'".$new."'", '"'.$new.'"'], $v);
            }

            return $v;
        }
        if (is_array($v)) {
            foreach ($v as $k => $x) {
                $v[$k] = $this->replaceValues($x, $values);
            }
        }

        return $v;
    }

    /** 选项本地化对其他对象（审批条件、数据流）的值替换，适配器原始数据安装前也要过一遍 */
    public function localizeValues(PortablePackage $pkg, mixed $data, array $overrides): mixed
    {
        return $this->replaceValues($data, $this->optionRewrites($pkg, $overrides)['values']);
    }
}
