<?php

namespace Jdy2\TenantKit\Merge3;

use Jdy2\TenantKit\Diff\FieldTypes;
use Jdy2\TenantKit\Portable\DashboardDefaults;
use Jdy2\TenantKit\Portable\PortablePackage;
use Jdy2\TenantKit\Support\Canonical;

/**
 * 三方合并（M3 §6.2、04 §4.2）：在**可移植空间**里合并 base = 已装版本包、theirs = 新版本包、ours = 客户现状（Portabilizer mirror 模式导出、沿用 installedKeys 的业务键）。
 * 结果是一份新的 PortablePackage（再经 Localizer::rehydrate → MergeApplier 落库，见 Upgrader），外加三个桶和若干「旁路动作」。
 *
 * 对象级：
 *   - 只有一方改了 → 取改了的那方（厂商改 = auto；客户改 = 保留，不出条目）；两方改得一样 → auto；
 *   - 厂商新增 → auto 加；厂商删除 → 客户没改就删（栏目 / 表单除外：永远保留，字段与数据都在，记 kept）；客户删了的对象厂商改了 → 不复活，记 kept；
 *   - 发布范围：永不覆盖客户的（04 §4.2）；客户没有、厂商新增的才加；
 *   - 两方都改：
 *       form       → 字段级合并（下）
 *       approval   → 保留客户的；厂商的新版本存成「未启用的审批草稿」（旁路动作 flow_draft），记 kept
 *       print / dataflow → 保留客户的；厂商的版本另存一份副本（新键 …_v1_2_0，名字带版本号），记 kept
 *       page       → 保留客户的；厂商版本放在一个新的看板栏目里（col:slug_v1_2_0 + page:slug_v1_2_0），记 kept
 *       system / column → 按属性三方合并，冲突保留客户的（名称、图标、位置都算展示属性）
 *       其他（消息、单据转换、AI 工具…）→ decide（默认客户的）
 *
 * 看板没写统计范围的，企业服务第一次保存会补上：客户现状只比旧版多这一项的，算客户没改（DashboardDefaults）。只影响比较，合并结果里放的始终是原对象，不带补出来的值。
 *
 * 表单字段级（按字段 code 对齐，code 在实例内唯一且稳定，04 §4.2）：
 *   - 厂商新增字段 → 加（追加在它在新版里前一个字段之后）；字段 id 撞了客户的字段 → 换一个不冲突的 id 并报告；
 *   - 厂商删除字段 → 保留并隐藏（visible=false，数据不丢）；客户删了的字段 → 不复活；
 *   - 三方都有：类型 → 只有厂商改且兼容 = auto，不兼容或两方都改成不同类型 = decide；
 *              选项（specialSettings.options）→ 只有一方改取改的一方；两边都改按 label 求并集（客户的顺序在前，厂商新加的追加）；
 *              展示属性（label / order / layoutSpan / visible / tabId / required / readonly / placeholder / description）→ 冲突取客户的（kept）；
 *              其他属性 → 冲突 decide（默认客户的）。
 *   - formSchema 按属性三方合并，冲突取客户的；meta.code_seq 取两方最大。
 *
 * 决策：每个 decide 条目带 id（"<对象键>#<路径>"）；decisions[id] = 'ours' | 'theirs'；没给的按默认（ours）合并，并在 undecided 里列出 —— 调用方据此决定是否阻断。
 */
final class ThreeWayMerger
{
    public const DISPLAY_ATTRS = ['label', 'order', 'layoutSpan', 'visible', 'tabId', 'required', 'readonly', 'placeholder', 'description', 'name', 'icon', 'sort_order', 'title', 'layoutMode'];

    public const COPY_TYPES = ['print', 'dataflow'];

    /** @var list<array<string, mixed>> */
    private array $items = [];

    /** @var array<string, string> */
    private array $decisions = [];

    /**
     * @param  array<string, string>  $decisions  decide 条目 id => ours | theirs
     * @param  array{version?: string}  $opt  version：新版本号，用于副本键名和名字（默认取 theirs.manifest.package.version）
     * @return array{merged: PortablePackage, items: list<array<string, mixed>>, side: list<array<string, mixed>>, undecided: list<string>, changed: list<string>, stats: array<string, int>}
     */
    public function merge(PortablePackage $base, PortablePackage $theirs, PortablePackage $ours, array $decisions = [], array $opt = []): array
    {
        $this->items = [];
        $this->decisions = $decisions;
        $version = (string) ($opt['version'] ?? $theirs->manifest['package']['version'] ?? 'new');
        $vtag = 'v'.preg_replace('/[^0-9A-Za-z]+/', '_', $version);
        $merged = new PortablePackage($theirs->manifest);
        $merged->keys = $ours->keys;
        $merged->assets = $ours->assets + $theirs->assets;
        $side = [];
        $notices = [];
        $changed = [];

        $keys = array_unique(array_merge(array_keys($ours->objects), array_keys($theirs->objects), array_keys($base->objects)));
        foreach ($keys as $k) {
            $b = $base->get($k);
            $t = $theirs->get($k);
            $o = $ours->get($k);
            $type = (string) (($t ?? $o ?? $b)['type']);
            $hb = $b === null ? null : PortablePackage::objectHash($b);
            $ht = $t === null ? null : PortablePackage::objectHash($t);
            $ho = $o === null ? null : PortablePackage::objectHash($o);

            if ($type === 'publish_scope') {
                if ($o !== null) {
                    $merged->objects[$k] = $o;
                    if ($t !== null && $ht !== $ho && $ht !== $hb) {
                        $this->item('kept', $k, $type, null, '发布范围永不覆盖客户的设置，厂商的新范围没有应用');
                    }
                } elseif ($t !== null && $b === null) {
                    $merged->objects[$k] = $t;
                    $changed[] = $k;
                    $this->item('auto', $k, $type, null, '新增发布范围');
                }

                continue;
            }
            if ($ht === $hb) {                 // 厂商没改（含两边都没有）→ 客户现状
                if ($o !== null) {
                    $merged->objects[$k] = $this->withMeta($o, $t);
                }

                continue;
            }
            $widens = $this->widens($b, $t, $o);
            $untouched = ! $widens && ($ho === $hb || ($b !== null && $o !== null && $ht !== $ho && DashboardDefaults::untouched($b, $o)));
            if ($untouched) {                  // 客户没改 → 厂商的
                if ($t !== null) {
                    $merged->objects[$k] = $this->withMeta($t, $o);
                    $changed[] = $k;
                    $this->item('auto', $k, $type, null, $b === null ? '新增「'.$t['name'].'」' : '更新「'.$t['name'].'」');
                } elseif (in_array($type, ['column', 'form', 'system'], true)) {
                    $merged->objects[$k] = $o;
                    $this->item('kept', $k, $type, null, '新版删除了「'.$o['name'].'」，为保留数据没有删除（可自行删除）');
                } else {
                    $changed[] = $k;
                    $this->item('auto', $k, $type, null, '新版删除了「'.$o['name'].'」');
                }

                continue;
            }
            if ($ht === $ho || ($t !== null && $o !== null && DashboardDefaults::untouched($t, $o))) { // 两边改成一样
                $merged->objects[$k] = $this->withMeta($o, $t);

                continue;
            }
            // 两边都改了（或一边删一边改）
            if ($o === null) {
                $this->item('kept', $k, $type, null, '客户删除了「'.$t['name'].'」，新版对它的修改没有应用');

                continue;
            }
            if ($t === null) {
                $merged->objects[$k] = $o;
                $this->item('kept', $k, $type, null, '新版删除了「'.$o['name'].'」，但客户改过，保留');

                continue;
            }
            switch ($type) {
                case 'form':
                    $merged->objects[$k] = $this->form($k, $b, $t, $o);
                    $changed[] = $k;
                    break;
                case 'approval':
                    $merged->objects[$k] = $o;
                    $side[] = ['op' => 'flow_draft', 'key' => $k, 'name' => $t['name'], 'data' => $t['data']];
                    $this->item('kept', $k, $type, null, '审批流两边都改了：保留客户的，新版审批流存为未启用的草稿版本');
                    break;
                case 'print':
                case 'dataflow':
                    $merged->objects[$k] = $o;
                    $copy = $this->copyKey($k, $vtag, $merged);
                    $merged->put($copy, $type, $t['name'].'（'.$version.'）', $t['parent'], $t['data'], ['default' => false] + (array) $t['meta']);
                    $changed[] = $copy;
                    $this->item('kept', $k, $type, null, '「'.$o['name'].'」两边都改了：保留客户的，新版另存为「'.$t['name'].'（'.$version.'）」');
                    break;
                case 'page':
                    $merged->objects[$k] = $o;
                    $slug = substr($k, 5).'_'.$vtag;
                    $col = $ours->get('col:'.substr($k, 5)) ?? $theirs->get('col:'.substr($k, 5));
                    if ($col !== null && ! $merged->has('col:'.$slug)) {
                        $cd = $col['data'];
                        $cd['name'] = (string) ($cd['name'] ?? $col['name']).'（'.$version.'）';
                        $merged->put('col:'.$slug, 'column', (string) $cd['name'], $col['parent'], $cd, (array) $col['meta']);
                        $merged->put('page:'.$slug, 'page', $t['name'].'（'.$version.'）', 'col:'.$slug, $t['data'], ['published' => false, 'audience' => 'admins'] + (array) $t['meta']);
                        $notices['page:'.$slug] = self::sideNotice((string) $cd['name'], DashboardDefaults::scope($t) === 'all');
                        $changed[] = 'col:'.$slug;
                        $changed[] = 'page:'.$slug;
                    }
                    $this->item('kept', $k, $type, null, '看板「'.$o['name'].'」'.($widens ? '新版改成按全部数据统计，现在是按查看人的数据权限' : '两边都改了').'：保留客户的，新版放在新栏目「'.($col['name'] ?? '').'（'.$version.'）」里'.(isset($notices['page:'.$slug]) ? '，'.$notices['page:'.$slug] : ''));
                    break;
                case 'system':
                case 'column':
                    $data = $this->dict($k, (array) ($b['data'] ?? []), (array) $t['data'], (array) $o['data'], '', true);
                    $name = in_array('name', array_keys($data), true) ? (string) $data['name'] : $o['name'];
                    $merged->put($k, $type, $name, $this->pick3($b['parent'] ?? null, $t['parent'], $o['parent']), $data, (array) $o['meta']);
                    $changed[] = $k;
                    break;
                default:
                    $id = $k.'#';
                    $pick = $this->decide($id, $k, $type, '', '「'.$o['name'].'」两边都改了，选用哪一版？');
                    $merged->objects[$k] = $pick === 'theirs' ? $this->withMeta($t, $o) : $o;
                    if ($pick === 'theirs') {
                        $changed[] = $k;
                    }
            }
        }
        $undecided = [];
        $stats = ['auto' => 0, 'kept' => 0, 'decide' => 0];
        foreach ($this->items as $i) {
            $stats[$i['bucket']]++;
            if ($i['bucket'] === 'decide' && ! $i['decided']) {
                $undecided[] = $i['id'];
            }
        }

        return ['merged' => $merged, 'items' => $this->items, 'side' => $side, 'notices' => $notices, 'undecided' => $undecided, 'changed' => array_values(array_unique($changed)), 'stats' => $stats];
    }

    /**
     * 托管模式（M3 §6.2「客户改过的对象」报告）：ours 相对 base 改过的对象，升级前给客户看「这些你改过，会按三方合并处理」。
     *
     * @return list<array{key: string, type: string, name: string, op: string}>
     */
    public function managed(PortablePackage $base, PortablePackage $ours): array
    {
        $out = [];
        foreach ($base->objects as $k => $b) {
            $o = $ours->get($k);
            if ($o === null) {
                $out[] = ['key' => $k, 'type' => $b['type'], 'name' => $b['name'], 'op' => 'removed'];
            } elseif (! DashboardDefaults::untouched($b, $o)) {
                $out[] = ['key' => $k, 'type' => $b['type'], 'name' => $o['name'], 'op' => 'modified'];
            }
        }
        foreach ($ours->objects as $k => $o) {
            if (! $base->has($k)) {
                $out[] = ['key' => $k, 'type' => $o['type'], 'name' => $o['name'], 'op' => 'added'];
            }
        }

        return $out;
    }

    /**
     * 新版明写「按全部数据」、客户现在不是（按查看人，或没写过——没写过的，普通员工也只算自己能看的数据）。
     * 直接换成新版，员工一升级就看到原来看不到的数据，所以不管客户动没动过都当成两边都改了：保留客户的，新版另放、只给系统管理员看。
     */
    private function widens(?array $b, ?array $t, ?array $o): bool
    {
        return $b !== null && $t !== null && $o !== null && DashboardDefaults::applies($t)
            && DashboardDefaults::scope($t) === 'all' && DashboardDefaults::scope($o) !== 'all';
    }

    private function form(string $k, array $b, array $t, array $o): array
    {
        $bd = (array) $b['data'];
        $td = (array) $t['data'];
        $od = (array) $o['data'];
        $data = $od;
        $data['formSchema'] = $this->dict($k, (array) ($bd['formSchema'] ?? []), (array) ($td['formSchema'] ?? []), (array) ($od['formSchema'] ?? []), 'formSchema', true);
        foreach (array_unique(array_merge(array_keys($bd), array_keys($td), array_keys($od))) as $top) {
            if ($top === 'formSchema' || $top === 'fieldSchema') {
                continue;
            }
            $v = $this->value($k, $bd[$top] ?? null, $td[$top] ?? null, $od[$top] ?? null, (string) $top, false);
            if ($v === null && ! array_key_exists($top, $od) && ! array_key_exists($top, $td)) {
                unset($data[$top]);
            } else {
                $data[$top] = $v;
            }
        }
        $bf = $this->byCode($bd['fieldSchema'] ?? []);
        $tf = $this->byCode($td['fieldSchema'] ?? []);
        $of = $this->byCode($od['fieldSchema'] ?? []);
        $usedIds = [];
        foreach ($of as $f) {
            $usedIds[(string) ($f['id'] ?? '')] = (string) ($f['code'] ?? '');
        }
        $out = [];
        foreach ($of as $code => $f) {
            $bx = $bf[$code] ?? null;
            $tx = $tf[$code] ?? null;
            if ($bx !== null && $tx === null) {
                if (($f['visible'] ?? true) !== false) {
                    $f['visible'] = false;
                    $this->item('auto', $k, 'form', 'field:'.$code, '新版删除了字段「'.($f['label'] ?? $code).'」：已隐藏，数据保留');
                }
                $out[$code] = $f;

                continue;
            }
            if ($tx === null) {
                $out[$code] = $f;           // 客户自己加的字段

                continue;
            }
            $out[$code] = $this->field($k, $code, $bx, $tx, $f);
        }
        // 厂商新增字段：插在它在新版里前一个字段之后
        $prev = null;
        $insertAfter = [];
        foreach ($tf as $code => $f) {
            if (! isset($of[$code]) && ! isset($bf[$code])) {
                $id = (string) ($f['id'] ?? '');
                if ($id !== '' && isset($usedIds[$id])) {
                    $n = 1;
                    while (isset($usedIds['fld_u'.$n])) {
                        $n++;
                    }
                    $this->item('auto', $k, 'form', 'field:'.$code, '新版字段「'.($f['label'] ?? $code).'」的 id '.$id.' 与客户字段冲突，改为 fld_u'.$n.'（新版里按 id 引用它的配置需复核）');
                    $f['id'] = 'fld_u'.$n;
                }
                $usedIds[(string) $f['id']] = $code;
                $insertAfter[$prev ?? ''][] = [$code, $f];
                $this->item('auto', $k, 'form', 'field:'.$code, '新增字段「'.($f['label'] ?? $code).'」');
            } elseif (isset($of[$code]) || isset($bf[$code])) {
                $prev = $code;
            }
        }
        $list = [];
        foreach ($insertAfter[''] ?? [] as [$c, $f]) {
            $list[] = $f;
        }
        foreach ($out as $code => $f) {
            $list[] = $f;
            foreach ($insertAfter[$code] ?? [] as [$c, $nf]) {
                $list[] = $nf;
            }
        }
        foreach ($insertAfter as $after => $fs) {
            if ($after !== '' && ! isset($out[$after])) {
                foreach ($fs as [$c, $nf]) {
                    $list[] = $nf;
                }
            }
        }
        $data['fieldSchema'] = $list;
        $meta = (array) $o['meta'];
        $meta['code_seq'] = max((int) ($o['meta']['code_seq'] ?? 0), (int) ($t['meta']['code_seq'] ?? 0));

        return ['key' => $k, 'type' => 'form', 'name' => $o['name'], 'parent' => $o['parent'], 'data' => $data, 'meta' => $meta];
    }

    private function field(string $k, string $code, ?array $b, array $t, array $o): array
    {
        $b ??= $o;
        $out = $o;
        $label = (string) ($o['label'] ?? $code);
        $bt = (string) ($b['type'] ?? '');
        $tt = (string) ($t['type'] ?? '');
        $ot = (string) ($o['type'] ?? '');
        if ($tt !== $bt && $tt !== $ot) {
            if ($ot === $bt && FieldTypes::compatible($ot, $tt)) {
                $out['type'] = $tt;
                $this->item('auto', $k, 'form', 'field:'.$code.'.type', '字段「'.$label.'」类型 '.$ot.' → '.$tt.'（兼容）');
            } else {
                $why = $ot !== $bt ? '两边都改了类型（'.$ot.' / '.$tt.'）' : '新版把类型 '.$ot.' 改为 '.$tt.'，不兼容';
                if ($this->decide($k.'#field:'.$code.'.type', $k, 'form', 'field:'.$code.'.type', '字段「'.$label.'」'.$why) === 'theirs') {
                    $out['type'] = $tt;
                    $out['specialSettings'] = $t['specialSettings'] ?? [];

                    return $out;
                }
            }
        }
        foreach (array_unique(array_merge(array_keys($b), array_keys($t), array_keys($o))) as $attr) {
            if ($attr === 'type' || $attr === 'code' || $attr === 'id') {
                continue;
            }
            if ($attr === 'specialSettings') {
                $out['specialSettings'] = $this->settings($k, $code, $label, (array) ($b['specialSettings'] ?? []), (array) ($t['specialSettings'] ?? []), (array) ($o['specialSettings'] ?? []));

                continue;
            }
            $v = $this->value($k, $b[$attr] ?? null, $t[$attr] ?? null, $o[$attr] ?? null, 'field:'.$code.'.'.$attr, in_array($attr, self::DISPLAY_ATTRS, true), $label);
            if ($v === null && ! array_key_exists($attr, $o) && ! array_key_exists($attr, $t)) {
                unset($out[$attr]);
            } else {
                $out[$attr] = $v;
            }
        }

        return $out;
    }

    private function settings(string $k, string $code, string $label, array $b, array $t, array $o): array
    {
        $out = $o;
        foreach (array_unique(array_merge(array_keys($b), array_keys($t), array_keys($o))) as $attr) {
            $bothChanged = Canonical::json($o['options'] ?? null) !== Canonical::json($b['options'] ?? null) && Canonical::json($t['options'] ?? null) !== Canonical::json($b['options'] ?? null);
            if ($attr === 'options' && $bothChanged && (isset($t['options']) || isset($o['options']))) {
                $out['options'] = $this->options($k, $code, $label, (array) ($b['options'] ?? []), (array) ($t['options'] ?? []), (array) ($o['options'] ?? []));

                continue;
            }
            $v = $this->value($k, $b[$attr] ?? null, $t[$attr] ?? null, $o[$attr] ?? null, 'field:'.$code.'.specialSettings.'.$attr, false, $label);
            if ($v === null && ! array_key_exists($attr, $o) && ! array_key_exists($attr, $t)) {
                unset($out[$attr]);
            } else {
                $out[$attr] = $v;
            }
        }

        return $out;
    }

    /** 选项按 label 求并集：客户的顺序在前，厂商新加的追加；厂商删掉、客户还留着的不删（历史数据还在用） */
    private function options(string $k, string $code, string $label, array $b, array $t, array $o): array
    {
        $lab = static fn ($x): string => is_array($x) ? (string) ($x['label'] ?? $x['value'] ?? Canonical::json($x)) : (string) $x;
        $have = [];
        foreach ($o as $x) {
            $have[$lab($x)] = true;
        }
        $baseHave = [];
        foreach ($b as $x) {
            $baseHave[$lab($x)] = true;
        }
        $out = $o;
        $added = [];
        foreach ($t as $x) {
            $l = $lab($x);
            if (! isset($have[$l]) && ! isset($baseHave[$l])) {
                $out[] = $x;
                $have[$l] = true;
                $added[] = $l;
            }
        }
        if ($added !== []) {
            $this->item('auto', $k, 'form', 'field:'.$code.'.options', '字段「'.$label.'」新增选项：'.implode('、', $added));
        }

        return $out;
    }

    /** 关联数组按键三方合并；$display = 冲突取客户的（kept），否则 decide */
    private function dict(string $k, array $b, array $t, array $o, string $path, bool $display): array
    {
        $out = $o;
        foreach (array_unique(array_merge(array_keys($b), array_keys($t), array_keys($o))) as $attr) {
            $p = ltrim($path.'.'.$attr, '.');
            $v = $this->value($k, $b[$attr] ?? null, $t[$attr] ?? null, $o[$attr] ?? null, $p, $display || in_array($attr, self::DISPLAY_ATTRS, true));
            if ($v === null && ! array_key_exists($attr, $o) && ! array_key_exists($attr, $t)) {
                unset($out[$attr]);
            } elseif ($v === null && ! array_key_exists($attr, $t) && Canonical::json($o[$attr] ?? null) === Canonical::json($b[$attr] ?? null)) {
                unset($out[$attr]);
            } else {
                $out[$attr] = $v;
            }
        }

        return $out;
    }

    /** 单个值三方合并 */
    private function value(string $k, mixed $b, mixed $t, mixed $o, string $path, bool $display, string $label = ''): mixed
    {
        $jb = Canonical::json($b);
        $jt = Canonical::json($t);
        $jo = Canonical::json($o);
        if ($jt === $jb || $jt === $jo) {
            return $o;
        }
        if ($jo === $jb) {
            return $t;
        }
        if (is_array($b) && is_array($t) && is_array($o) && ! array_is_list($t) && ! array_is_list($o) && $t !== [] && $o !== []) {
            return $this->dict($k, $b, $t, $o, $path, $display);
        }
        $what = ($label !== '' ? '字段「'.$label.'」' : '').$path;
        if ($display) {
            $this->item('kept', $k, null, $path, $what.' 两边都改了，保留客户的');

            return $o;
        }

        return $this->decide($k.'#'.$path, $k, null, $path, $what.' 两边都改了，选用哪一版？') === 'theirs' ? $t : $o;
    }

    private function decide(string $id, string $k, ?string $type, string $path, string $msg): string
    {
        $d = $this->decisions[$id] ?? null;
        $this->items[] = ['bucket' => 'decide', 'id' => $id, 'key' => $k, 'type' => $type, 'path' => $path, 'msg' => $msg, 'choices' => ['ours', 'theirs'], 'default' => 'ours', 'decided' => $d !== null, 'decision' => $d ?? 'ours'];

        return $d === 'theirs' ? 'theirs' : 'ours';
    }

    private function item(string $bucket, string $k, ?string $type, ?string $path, string $msg): void
    {
        $this->items[] = ['bucket' => $bucket, 'id' => $k.'#'.($path ?? ''), 'key' => $k, 'type' => $type, 'path' => $path, 'msg' => $msg];
    }

    private function pick3(mixed $b, mixed $t, mixed $o): mixed
    {
        return $t === $b ? $o : ($o === $b ? $t : $o);
    }

    /** data 取 $x 的，meta 合并（客户的 meta 优先：已发布、默认模板是客户的运行状态） */
    private function withMeta(array $x, ?array $other): array
    {
        if ($other !== null) {
            $x['meta'] = (array) $other['meta'] + (array) $x['meta'];
            if (isset($x['meta']['code_seq'], $other['meta']['code_seq'])) {
                $x['meta']['code_seq'] = max((int) $x['meta']['code_seq'], (int) $other['meta']['code_seq']);
            }
        }

        return $x;
    }

    private function copyKey(string $k, string $vtag, PortablePackage $merged): string
    {
        $c = $k.'_'.$vtag;
        $n = 2;
        while ($merged->has($c)) {
            $c = $k.'_'.$vtag.'_'.$n++;
        }

        return $c;
    }

    /** @return array<string, array<string, mixed>> */
    private function byCode(mixed $fields): array
    {
        $out = [];
        foreach (is_array($fields) ? $fields : [] as $f) {
            if (is_array($f)) {
                $code = (string) ($f['code'] ?? '');
                $out[$code !== '' ? $code : '#'.($f['id'] ?? count($out))] = $f;
            }
        }

        return $out;
    }

    /** 另放的新看板给谁看：预览时说打算怎么做，升级完按真发到的人说 */
    public static function sideNotice(string $name, bool $allData, string $who = '只给系统管理员看'): string
    {
        return '「'.$name.'」'.$who.'。'.($allData ? '新看板能看到全部数据，' : '').'要给谁看请自己设';
    }
}
