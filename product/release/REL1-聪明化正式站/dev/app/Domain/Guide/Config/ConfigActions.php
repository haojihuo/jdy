<?php

namespace App\Domain\Guide\Config;

use App\Domain\Guide\EntrySchema;
use App\Domain\PlatformContent\ContentException;
use App\Domain\PlatformSettings\AiSettingsRegistry;

/**
 * 配置助手能做的操作（白名单，product/34 第 7.3 节）。不在这里的一律做不了。
 *
 * 模型只给「操作名 + 对象 + 新值」；读哪个接口、写哪个接口、请求体、等级、提醒，全部在这里算。
 * 值在内部用原始单位（分、百万分之一元、万分比），模型和人看到的是元和百分比。
 */
final class ConfigActions
{
    /** level = 最低等级；native = 已有的双审通道 */
    private const SPECS = [
        'edition.update_info' => ['label' => '修改套餐介绍', 'entity' => 'edition', 'level' => 2],
        'edition.update_quota' => ['label' => '修改套餐额度', 'entity' => 'edition', 'level' => 3],
        'edition.update_features' => ['label' => '修改套餐功能', 'entity' => 'edition', 'level' => 3],
        'edition.set_sale' => ['label' => '修改套餐上下架', 'entity' => 'edition', 'level' => 3],
        'sku.update' => ['label' => '修改套餐价格', 'entity' => 'sku', 'level' => 3],
        'pack.create' => ['label' => '新建加量包', 'entity' => 'pack', 'level' => 3],
        'pack.update' => ['label' => '修改加量包', 'entity' => 'pack', 'level' => 3],
        'meter.update' => ['label' => '修改按量价格', 'entity' => 'meter', 'level' => 3],
        'ai_settings.update' => ['label' => '修改 AI 点数与限流', 'entity' => 'setting', 'level' => 3],
        'market.sku_price' => ['label' => '修改商品价格', 'entity' => 'product_sku', 'level' => 3],
        'market.product_status' => ['label' => '修改商品上下架', 'entity' => 'product', 'level' => 2],
        'market.force_delist' => ['label' => '强制下架服务商商品', 'entity' => 'product', 'level' => 3, 'native' => 'market'],
        'partner.tier_update' => ['label' => '修改服务商等级', 'entity' => 'tier', 'level' => 2],
        'commission.rules_update' => ['label' => '修改佣金规则', 'entity' => 'commission', 'level' => 3, 'native' => 'commission'],
        'switch.change' => ['label' => '修改功能开关', 'entity' => 'switch', 'level' => 3, 'native' => 'switch'],
        'guide_entry.create' => ['label' => '新增教程资料', 'entity' => 'entry', 'level' => 1],
        'guide_entry.update' => ['label' => '修改教程资料', 'entity' => 'entry', 'level' => 1],
        'guide_entry.status' => ['label' => '启用或停用教程资料', 'entity' => 'entry', 'level' => 1],
    ];

    /** 查询：名称 => 接口路径。只有这些能读 */
    private const READS = [
        'editions' => 'billing/admin/editions',
        'skus' => 'billing/admin/skus',
        'packs' => 'billing/admin/packs',
        'meters' => 'billing/admin/meters',
        'ai_settings' => 'ai-generator/platform-content/settings',
        'products' => 'market/admin/products',
        'tiers' => 'partner/admin/tiers',
        'commission' => 'billing/admin/commission/rules',
        'switches' => 'ops/config-changes/catalog',
        'entries' => 'ai-generator/platform-content/guide/entries',
    ];

    /** 查询结果里给模型看的字段；其余不给 */
    private const SHOW = [
        'editions' => ['code', 'name', 'description', 'sort', 'sellable', 'trial_allowed', 'status', 'meters', 'features', 'active_subscriptions'],
        'skus' => ['code', 'edition_code', 'cycle', 'price_cents', 'status'],
        'packs' => ['code', 'name', 'meter_key', 'amount', 'price_cents', 'validity', 'min_edition_rank', 'status', 'sort'],
        'meters' => ['key', 'name', 'type', 'unit', 'unit_price_micros', 'unit_cost_micros'],
        'ai_settings' => ['key', 'label', 'help', 'effective', 'min', 'max', 'allow_zero', 'unit'],
        'products' => ['id', 'code', 'title', 'product_type', 'status', 'owner_partner_id'],
        'tiers' => ['code', 'name', 'description', 'min_effective_clients', 'entitlements'],
        'commission' => ['revenue_type', 'tier_code', 'rate_bp'],
        'switches' => ['key', 'label', 'values', 'current'],
        'entries' => ['id', 'key', 'module', 'title', 'support', 'status', 'summary'],
    ];

    private const ENTRY_FIELDS = ['title' => '能力名称', 'support' => '支持程度', 'summary' => '一句话结论', 'can' => '能做', 'cannot' => '做不到', 'steps' => '步骤', 'alternatives' => '替代做法', 'questions' => '常见问法', 'keywords' => '关键词'];

    private const STATUS_LABEL = ['DRAFT' => '草稿', 'IN_REVIEW' => '审核中', 'APPROVED' => '待上架', 'REJECTED' => '审核没通过', 'LOCKED' => '已锁定', 'ARCHIVED' => '已归档', 'ON_SALE' => '上架', 'PAUSED' => '暂停销售', 'OFF_SHELF' => '下架', 'FORCE_DELISTED' => '强制下架', 'active' => '启用', 'disabled' => '停用', 'PLAN' => '跟随套餐', '12M' => '12 个月', 'yes' => '支持', 'partial' => '部分支持', 'no' => '不支持'];

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::SPECS);
    }

    /** @return list<string> */
    public static function reads(): array
    {
        return array_keys(self::READS);
    }

    public static function label(string $action): string
    {
        return self::SPECS[$action]['label'] ?? $action;
    }

    public static function native(string $action): ?string
    {
        return self::SPECS[$action]['native'] ?? null;
    }

    /** 给模型的查询结果 @return list<array<string, mixed>>|array<string, mixed> */
    public static function query(PlatformApi $api, string $what, string $keyword = '', string $id = ''): array
    {
        if (! isset(self::READS[$what])) {
            throw new ActionRejected('不能查这个。可以查：'.implode('、', self::reads()));
        }
        if ($what === 'products' && $id !== '') {
            $p = $api->read(self::READS[$what].'/'.self::number($id));

            return array_intersect_key($p, array_flip(self::SHOW['products'])) + ['skus' => array_map(static fn ($s): array => array_intersect_key((array) $s, array_flip(['id', 'name', 'sku_code', 'pricing_mode', 'list_price_cents', 'status'])), (array) ($p['skus'] ?? []))];
        }
        if ($what === 'entries' && $id !== '') {
            $e = $api->read(self::READS[$what].'/'.self::number($id));

            return ['id' => $e['id'] ?? null, 'status' => $e['status'] ?? null, 'entry' => array_intersect_key((array) ($e['entry'] ?? []), self::ENTRY_FIELDS)];
        }
        $qs = match ($what) {
            'products' => '?per_page=30'.($keyword === '' ? '' : '&q='.rawurlencode(mb_substr($keyword, 0, 60))),
            'entries' => '?page_size=30'.($keyword === '' ? '' : '&keyword='.rawurlencode(mb_substr($keyword, 0, 60))),
            default => '',
        };
        $show = array_flip(self::SHOW[$what]);

        return array_map(static fn (array $r): array => array_intersect_key($r, $show), array_slice(self::rows($what, $api->read(self::READS[$what].$qs)), 0, 200));
    }

    /**
     * 按真实现状算出这一步的内容。新值和现在一样、对象不存在、字段不许改都会抛 ActionRejected。
     *
     * @param  array<string, mixed>  $values
     * @return array{action: string, target: string, object_key: string, before: array<string, mixed>, after: array<string, mixed>, view: array<string, mixed>, level: int}
     */
    public static function draft(PlatformApi $api, string $action, string $target, array $values): array
    {
        if (! isset(self::SPECS[$action])) {
            throw new ActionRejected('没有「'.mb_substr($action, 0, 40).'」这个操作。能做的只有：'.implode('、', self::names()));
        }
        $target = trim($target);
        if ($target === '' && $action === 'commission.rules_update') {
            $target = 'rules';
        }
        if ($target === '' || preg_match('#^[A-Za-z0-9_.:/-]{1,100}$#', $target) !== 1) {
            throw new ActionRejected('对象编号不对，请先查询得到真实编号');
        }
        if ($values === []) {
            throw new ActionRejected('没有说要改成什么');
        }
        $now = self::current($api, $action, $target);
        $after = [];
        foreach ($values as $k => $v) {
            $k = (string) $k;
            if (! array_key_exists($k, $now['fields'])) {
                throw new ActionRejected('这个操作不能改「'.mb_substr($k, 0, 40).'」。能改的：'.implode('、', array_slice(array_keys($now['fields']), 0, 60)));
            }
            $after[$k] = self::parse($now['fields'][$k], $v);
        }
        $before = array_intersect_key($now['state'], $after) + array_fill_keys(array_keys($after), null);
        foreach ($after as $k => $v) {
            if ($before[$k] !== null && self::matches([$k => $before[$k]], [$k => $v])) {
                unset($after[$k], $before[$k]);
            }
        }
        if ($after === []) {
            throw new ActionRejected('现在已经是这个值了，不用改');
        }
        if ($action === 'pack.create' && array_diff(['name', 'meter_key', 'amount', 'price_yuan'], array_keys($after)) !== []) {
            throw new ActionRejected('新建加量包要写齐名称、计量项、数量和价格');
        }
        if (in_array($action, ['guide_entry.create', 'guide_entry.update'], true)) {
            [$clean, $errors] = EntrySchema::clean($after + (array) ($now['raw']['entry'] ?? []));
            if ($errors !== []) {
                throw new ActionRejected(implode('；', $errors));
            }
            $after = array_intersect_key($clean, $after); // 存规整后的，执行完回读才对得上
        }

        return ['action' => $action, 'target' => $target, 'object_key' => $now['key'], 'before' => $before, 'after' => $after] + self::judge($action, $now, $before, $after);
    }

    /**
     * 等级和提醒。只看操作、字段、真实现状，模型给的任何「等级」都不读。
     *
     * @return array{level: int, view: array<string, mixed>}
     */
    public static function judge(string $action, array $now, array $before, array $after): array
    {
        $level = self::SPECS[$action]['level'];
        $why = $level === 3 ? '涉及价格、额度、佣金或平台开关，按平台规定要两个人同意' : ($level === 2 ? '会影响客户看到或用到的内容，要确认是你本人' : '随时能改回，不影响客户');
        if ($action === 'ai_settings.update') {
            $why = '对所有企业生效，按平台规定要两个人同意';
        }
        if ($action === 'partner.tier_update' && array_diff(array_keys($after), ['name', 'description']) !== []) {
            [$level, $why] = [3, '会马上影响现有服务商，按平台规定要两个人同意'];
        }

        $warnings = [];
        $cost = '';
        foreach ($after as $k => $v) {
            $f = $now['fields'][$k];
            $old = $before[$k] ?? null;
            if (in_array($f['type'], ['cents', 'micros'], true) && empty($f['is_cost'])) {
                if ($v === 0) {
                    $warnings['ZERO_PRICE'] = '价格会变成 0 元，等于免费';
                }
                if (is_int($old) && $old > 0 && abs($v - $old) * 2 > $old) {
                    $warnings['BIG_CHANGE'] = '「'.$f['label'].'」变动超过 50%';
                }
            }
            if ($f['type'] === 'rate' && is_int($old) && $old > 0 && abs($v - $old) * 2 > $old) {
                $warnings['BIG_CHANGE'] = '「'.$f['label'].'」变动超过 50%';
            }
            if (! empty($f['unlimited']) && $v == $f['unlimited'][0]) {
                $warnings['UNLIMITED'] = '「'.$f['label'].'」会变成不限量';
            }
        }
        $merged = $after + $now['state'];
        $unit = match ($action) {
            'pack.create', 'pack.update' => (int) ($now['raw']['costs'][$merged['meter_key'] ?? ''] ?? 0),
            'meter.update' => (int) ($merged['cost_yuan'] ?? 0),
            default => 0,
        };
        if ($unit > 0) {
            // 百万分之一元 → 分要除以 10000；向上取整，宁可多提醒
            [$sell, $need] = $action === 'meter.update'
                ? [(int) ($merged['price_yuan'] ?? 0), $unit]
                : [(int) ($merged['price_yuan'] ?? 0), intdiv($unit * (int) ($merged['amount'] ?? 0) + 9999, 10000)];
            $type = $action === 'meter.update' ? 'micros' : 'cents';
            $cost = '成本约 '.self::show(['type' => $type], $need).'，售价 '.self::show(['type' => $type], $sell);
            if ($sell < $need) {
                $warnings['BELOW_COST'] = '售价低于成本，卖得越多亏得越多';
            }
        }
        $impact = $now['impact'];
        if (($impact['companies'] ?? null) !== null && $impact['companies'] > 10) {
            $warnings['MANY_COMPANIES'] = '一次影响 '.$impact['companies'].' 家';
        } elseif (! empty($impact['existing']) && $impact['companies'] === null) {
            $warnings['IMPACT_UNKNOWN'] = '会影响现有客户，但没查到具体多少家';
        }
        if ($warnings !== [] && $level < 3) {
            [$level, $why] = [3, '触发了风险提醒，升级为两个人同意'];
        }

        $rows = [];
        foreach ($after as $k => $v) {
            $rows[] = ['key' => $k, 'label' => $now['fields'][$k]['label'], 'before' => ($before[$k] ?? null) === null ? null : self::show($now['fields'][$k], $before[$k]), 'after' => self::show($now['fields'][$k], $v)];
        }

        return ['level' => $level, 'view' => [
            'title' => self::label($action).'：'.$now['name'],
            'summary' => implode('；', array_map(static fn (array $r): string => mb_substr($r['label'].'：'.($r['before'] ?? '（没有）').' → '.$r['after'], 0, 120), array_slice($rows, 0, 3))).(count($rows) > 3 ? '；等 '.count($rows).' 项' : ''),
            'level_reason' => $why,
            'rows' => $rows,
            'impact' => ['companies' => $impact['companies'], 'text' => $impact['text']],
            'effective' => $now['effective'],
            'undo' => $now['undo'],
            'cost' => $cost,
            'warnings' => array_map(static fn (string $c, string $t): array => ['code' => $c, 'text' => $t], array_keys($warnings), $warnings),
        ]];
    }

    /**
     * 回读真实现状。
     *
     * @return array{key: string, name: string, fields: array<string, array<string, mixed>>, state: array<string, mixed>, raw: array<string, mixed>, impact: array<string, mixed>, effective: string, undo: string}
     */
    public static function current(PlatformApi $api, string $action, string $target): array
    {
        $entity = self::SPECS[$action]['entity'] ?? throw new ActionRejected('没有这个操作');
        $undo = '想改回去，让助手再出一张改回原值的卡，或到对应页面修改';
        $new = ['companies' => 0, 'text' => '只影响以后购买的客户，已经买了的不变'];
        switch ($entity) {
            case 'edition':
                $e = self::find(self::rows('editions', $api->read(self::READS['editions'])), 'code', $target);
                $n = (int) ($e['active_subscriptions'] ?? 0);
                $names = in_array($action, ['edition.update_quota', 'edition.update_features'], true) ? array_column(self::rows('meters', $api->read(self::READS['meters'])), 'name', 'key') : [];
                $fields = $state = [];
                if ($action === 'edition.update_info') {
                    $fields = ['name' => ['label' => '名称', 'type' => 'text', 'max' => 64], 'description' => ['label' => '介绍', 'type' => 'text', 'max' => 500], 'sort' => ['label' => '排序', 'type' => 'int', 'min' => 0, 'max' => 9999]];
                } elseif ($action === 'edition.set_sale') {
                    $fields = ['sellable' => ['label' => '对外销售', 'type' => 'bool'], 'trial_allowed' => ['label' => '可以试用', 'type' => 'bool'], 'status' => ['label' => '启用', 'type' => 'bool']];
                } else {
                    $feature = $action === 'edition.update_features';
                    foreach ((array) ($e[$feature ? 'features' : 'meters'] ?? []) as $k => $v) {
                        $fields[$k] = ['label' => $names[$k] ?? $k] + ($feature ? ['type' => 'bool'] : ['type' => 'int', 'min' => -1, 'max' => 1_000_000_000_000, 'unlimited' => [-1]]);
                        $state[$k] = $feature ? (int) $v !== 0 : (int) $v;
                    }
                }
                $state = $state ?: ['name' => (string) ($e['name'] ?? ''), 'description' => (string) ($e['description'] ?? ''), 'sort' => (int) ($e['sort'] ?? 0), 'sellable' => (bool) ($e['sellable'] ?? false), 'trial_allowed' => (bool) ($e['trial_allowed'] ?? false), 'status' => (int) ($e['status'] ?? 0) === 1];
                $impact = $action === 'edition.update_info' ? ['companies' => 0, 'text' => '只改展示文字和顺序，不影响已经买了的客户'] : ['companies' => $n, 'text' => "现在有 {$n} 家在用这个套餐；已经买了的按购买时的额度走，续费或新买时用新的"];

                return self::shape('edition:'.$target, (string) ($e['name'] ?? $target), $fields, $state, $e, $impact, '保存后马上生效', $undo);
            case 'sku':
                $s = self::find(self::rows('skus', $api->read(self::READS['skus'])), 'code', $target);

                return self::shape('sku:'.$target, ($s['edition_code'] ?? '').(($s['cycle'] ?? '') === 'YEAR' ? ' 年付' : ' 月付'),
                    ['price_yuan' => ['label' => '价格', 'type' => 'cents'], 'status' => ['label' => '启用', 'type' => 'bool']],
                    ['price_yuan' => (int) ($s['price_cents'] ?? 0), 'status' => (int) ($s['status'] ?? 0) === 1], $s, $new, '保存后马上生效，新下的订单按新价格', $undo);
            case 'pack':
                $meters = self::rows('meters', $api->read(self::READS['meters']));
                $all = self::rows('packs', $api->read(self::READS['packs']));
                $create = $action === 'pack.create';
                $exists = in_array($target, array_column($all, 'code'), true);
                if ($create && $exists) {
                    throw new ActionRejected('已经有编号为 '.$target.' 的加量包了');
                }
                if ($create && preg_match('/^[A-Z][A-Z0-9_]{1,47}$/', $target) !== 1) {
                    throw new ActionRejected('加量包编号只能用大写字母、数字和下划线');
                }
                $p = $create ? [] : self::find($all, 'code', $target);
                $fields = ['name' => ['label' => '名称', 'type' => 'text', 'max' => 64], 'amount' => ['label' => '数量', 'type' => 'int', 'min' => 1, 'max' => 1_000_000_000_000], 'price_yuan' => ['label' => '价格', 'type' => 'cents'],
                    'validity' => ['label' => '有效期', 'type' => 'enum', 'values' => ['PLAN', '12M']], 'status' => ['label' => '启用', 'type' => 'bool'], 'sort' => ['label' => '排序', 'type' => 'int', 'min' => 0, 'max' => 9999]]
                    + ($create ? ['meter_key' => ['label' => '计量项', 'type' => 'enum', 'values' => array_column($meters, 'key'), 'names' => array_column($meters, 'name', 'key')]] : []);
                $state = $create ? [] : ['name' => (string) $p['name'], 'amount' => (int) $p['amount'], 'price_yuan' => (int) $p['price_cents'], 'validity' => (string) $p['validity'], 'status' => (int) $p['status'] === 1, 'sort' => (int) ($p['sort'] ?? 0), 'meter_key' => (string) $p['meter_key']];

                return self::shape('pack:'.$target, (string) ($p['name'] ?? $target), $fields, $state, $p + ['costs' => array_column($meters, 'unit_cost_micros', 'key')], $new, '保存后马上生效', $create ? '不想卖了可以停用；系统不能删除加量包' : $undo);
            case 'meter':
                $m = self::find(self::rows('meters', $api->read(self::READS['meters'])), 'key', $target);
                if (($m['type'] ?? '') !== 'FLOW') {
                    throw new ActionRejected('「'.($m['name'] ?? $target).'」不是按量计费的项目，没有按量价格');
                }

                return self::shape('meter:'.$target, (string) $m['name'], ['price_yuan' => ['label' => '按量单价', 'type' => 'micros'], 'cost_yuan' => ['label' => '成本单价', 'type' => 'micros', 'is_cost' => true]],
                    ['price_yuan' => (int) $m['unit_price_micros'], 'cost_yuan' => (int) $m['unit_cost_micros']], $m, ['companies' => null, 'existing' => true, 'text' => '开了超额按量付费的企业，以后的用量都按新价算'], '保存后马上生效，已经算过的不重算', $undo);
            case 'setting':
                $s = self::find(self::rows('ai_settings', $api->read(self::READS['ai_settings'])), 'key', $target);

                return self::shape('setting:'.$target, (string) $s['label'], ['value' => ['label' => (string) $s['label'], 'type' => 'setting', 'key' => $target, 'unit' => (string) ($s['unit'] ?? '')] + (empty($s['allow_zero']) ? [] : ['unlimited' => [0]])],
                    ['value' => self::num($s['effective'] ?? null)], $s, ['companies' => null, 'existing' => true, 'text' => '对所有企业生效'], '保存后一分钟内生效', $undo);
            case 'product_sku':
                [$pid, $sid] = array_pad(explode('/', $target, 2), 2, '');
                $p = $api->read(self::READS['products'].'/'.self::number($pid));
                self::selfRun($p);
                $s = self::find(array_map(static fn ($x): array => (array) $x, (array) ($p['skus'] ?? [])), 'id', self::number($sid));

                return self::shape('product:'.$pid, (string) ($p['title'] ?? '').'（'.($s['name'] ?? $s['sku_code'] ?? '').'）', ['price_yuan' => ['label' => '价格', 'type' => 'cents']],
                    ['price_yuan' => (int) ($s['list_price_cents'] ?? 0)], $s, $new, '保存后马上生效，新下的订单按新价格', $undo);
            case 'product':
                $p = $api->read(self::READS['products'].'/'.self::number($target));
                $force = $action === 'market.force_delist';
                if ($force && (int) ($p['owner_partner_id'] ?? 0) === 0) {
                    throw new ActionRejected('这是平台自营商品，直接下架就行，不用强制下架');
                }
                $force || self::selfRun($p);

                return self::shape('product:'.$target, (string) ($p['title'] ?? $target), ['status' => ['label' => '状态', 'type' => 'enum', 'values' => $force ? ['FORCE_DELISTED'] : ['ON_SALE', 'PAUSED', 'OFF_SHELF']]],
                    ['status' => (string) ($p['status'] ?? '')], $p, ['companies' => 0, 'text' => '只影响新购买；包含它的组合商品会一起暂停'], '保存后马上生效', $force ? '恢复上架要服务商重新提交审核' : $undo);
            case 'tier':
                $d = $api->read(self::READS['tiers']);
                $t = self::find(self::rows('tiers', $d), 'code', $target);
                $n = (int) ($d['counts'][$target] ?? 0);
                $fields = ['name' => ['label' => '名称', 'type' => 'text', 'max' => 32], 'description' => ['label' => '说明', 'type' => 'text', 'max' => 500], 'min_effective_clients' => ['label' => '最少有效客户数', 'type' => 'int', 'min' => 0, 'max' => 1000000]];
                $state = ['name' => (string) $t['name'], 'description' => (string) ($t['description'] ?? ''), 'min_effective_clients' => (int) $t['min_effective_clients']];
                $defs = array_column((array) ($d['entitlement_defs'] ?? []), null, 'key');
                foreach ((array) ($t['entitlements'] ?? []) as $k => $v) {
                    $fields['ent.'.$k] = ['label' => (string) ($defs[$k]['name'] ?? $k)] + (is_int($v) ? ['type' => 'int', 'min' => -1, 'max' => 1000000, 'unlimited' => [-1]] : ['type' => 'text', 'max' => 60]);
                    $state['ent.'.$k] = is_int($v) ? $v : (string) $v;
                }

                return self::shape('tier:'.$target, (string) $t['name'], $fields, $state, $t, ['companies' => $n, 'existing' => true, 'text' => "现在有 {$n} 个服务商在这个等级，马上按新规则算"], '保存后马上生效', $undo);
            case 'commission':
                $d = $api->read(self::READS['commission']);
                $fields = $state = [];
                foreach ((array) ($d['rules'] ?? []) as $r) {
                    $k = $r['revenue_type'].'|'.$r['tier_code'];
                    $fields[$k] = ['label' => self::tr($d['types'] ?? [], $r['revenue_type']).' · '.self::tr($d['tiers'] ?? [], $r['tier_code']), 'type' => 'rate'];
                    $state[$k] = (int) $r['rate_bp'];
                }

                return self::shape('commission:rules', '分成规则', $fields, $state, ['version' => (int) ($d['version'] ?? 0), 'rules' => (array) ($d['rules'] ?? [])], ['companies' => null, 'existing' => true, 'text' => '影响所有服务商以后的分成，已经结算的不变'], '第二个人审核通过后生效', $undo);
            case 'switch':
                $s = self::find(self::rows('switches', $api->read(self::READS['switches'])), 'key', $target);

                return self::shape('switch:'.$target, (string) $s['label'], ['value' => ['label' => (string) $s['label'], 'type' => 'enum', 'values' => array_values((array) $s['values'])]],
                    ['value' => isset($s['current']['value']) ? (string) $s['current']['value'] : null], $s, ['companies' => null, 'existing' => true, 'text' => '对整个平台生效'], '两位审核人都通过后，系统自动执行，大约一分钟', '再提交一张改回原值的变更单，同样要审核');
            default:
                $create = $action === 'guide_entry.create';
                $e = $create ? ['module' => $target, 'entry' => []] : $api->read(self::READS['entries'].'/'.self::number($target));
                $fields = $state = [];
                if ($action === 'guide_entry.status') {
                    $fields = ['status' => ['label' => '状态', 'type' => 'enum', 'values' => ['active', 'disabled']]];
                    $state = ['status' => (string) ($e['status'] ?? '')];
                } else {
                    foreach (self::ENTRY_FIELDS as $k => $label) {
                        $list = ! in_array($k, ['title', 'support', 'summary'], true);
                        $fields[$k] = ['label' => $label] + ($k === 'support' ? ['type' => 'enum', 'values' => ['yes', 'partial', 'no']] : ($list ? ['type' => 'list'] : ['type' => 'text', 'max' => $k === 'title' ? 120 : 500]));
                        $create || $state[$k] = $list ? array_values((array) ($e['entry'][$k] ?? [])) : (string) ($e['entry'][$k] ?? '');
                    }
                }

                return self::shape('entry:'.$target, (string) ($e['title'] ?? '新资料'), $fields, $state, $e, ['companies' => 0, 'text' => '只影响教程问答的回答，企业看不到'], '保存后马上生效', '在教程资料库里可以还原或停用');
        }
    }

    /**
     * 真正的写请求。参数只来自卡里存的对象和新值。
     *
     * @return array{0: string, 1: string, 2: array<string, mixed>} 方法、路径、请求体
     */
    public static function request(string $action, string $target, array $before, array $after, array $now, string $reason): array
    {
        $raw = $now['raw'];
        $flag = static fn (array $a): array => array_map(static fn ($v) => is_bool($v) ? (int) $v : $v, $a);
        $cents = static function (array $a): array {
            if (array_key_exists('price_yuan', $a)) {
                $a['price_cents'] = $a['price_yuan'];
                unset($a['price_yuan']);
            }

            return $a;
        };

        return match ($action) {
            'edition.update_info', 'edition.set_sale' => ['PUT', self::READS['editions'], ['items' => [['code' => $target, 'expect' => $flag($before)] + $flag($after)]]],
            'edition.update_quota', 'edition.update_features' => ['PUT', self::READS['editions'], ['items' => [['code' => $target, 'quotas' => $flag($after), 'expect' => ['quotas' => array_intersect_key((array) $raw['quotas'], $after)]]]]],
            'sku.update' => ['PUT', self::READS['skus'], ['items' => [['code' => $target, 'edition_code' => $raw['edition_code'], 'cycle' => $raw['cycle'], 'expect' => $cents($flag($before))] + $cents($flag($after)) + ['price_cents' => (int) $raw['price_cents'], 'status' => (int) $raw['status']]]]],
            'pack.create' => ['PUT', self::READS['packs'], ['items' => [['code' => $target, 'expect_absent' => true] + $cents($flag($after))]]],
            'pack.update' => ['PUT', self::READS['packs'], ['items' => [['code' => $target, 'expect' => $cents($flag($before))] + $cents($flag($after))]]],
            'meter.update' => ['PUT', self::READS['meters'], ['items' => [['key' => $target, 'expect' => self::micros($before)] + self::micros($after)]]],
            'ai_settings.update' => ['PUT', self::READS['ai_settings'], ['values' => [$target => $after['value']], 'reason' => $reason, 'confirm' => true]],
            'market.sku_price' => ['PUT', self::READS['products'].'/'.str_replace('/', '/skus/', $target), ['list_price_cents' => $after['price_yuan'], 'expect_list_price_cents' => $before['price_yuan']]],
            'market.product_status' => ['POST', self::READS['products'].'/'.$target.'/status', ['to' => $after['status'], 'reason' => $reason]],
            'market.force_delist' => ['POST', self::READS['products'].'/'.$target.'/force-delist', ['reason' => $reason]],
            'partner.tier_update' => ['PUT', self::READS['tiers'].'/'.$target, self::tierBody($after) + ['expect_version' => (int) ($raw['version'] ?? 0), 'reason' => mb_substr($reason, 0, 255)]],
            'commission.rules_update' => ['PUT', self::READS['commission'], ['rules' => array_map(static fn ($r): array => ['revenue_type' => $r['revenue_type'], 'tier_code' => $r['tier_code'], 'rate_bp' => $after[$r['revenue_type'].'|'.$r['tier_code']] ?? (int) $r['rate_bp']], $raw['rules']), 'note' => mb_substr($reason, 0, 255), 'base_version' => $raw['version']]],
            'switch.change' => ['POST', 'ops/config-changes', ['key' => $target, 'value' => $after['value'], 'reason' => $reason]],
            'guide_entry.create' => ['POST', self::READS['entries'], ['module' => $target, 'entry' => $after]],
            'guide_entry.update' => ['PUT', self::READS['entries'].'/'.$target, ['entry' => $after + (array) ($raw['entry'] ?? []), 'version' => (string) ($raw['version'] ?? ''), 'reason' => $reason]],
            'guide_entry.status' => ['POST', self::READS['entries'].'/'.$target.'/status', ['status' => $after['status'], 'version' => (string) ($raw['version'] ?? '')]],
            default => throw new ActionRejected('没有这个操作'),
        };
    }

    /** 平台返回的原因里夹着「DRAFT」这类内部写法，换成页面上的说法 */
    public static function plain(string $message): string
    {
        return (string) preg_replace_callback('/「([A-Z_]+)」/u', static fn (array $m): string => '「'.(self::STATUS_LABEL[$m[1]] ?? $m[1]).'」', $message);
    }

    /** 现值里是不是已经全是新值 */
    public static function matches(array $state, array $want): bool
    {
        foreach ($want as $k => $v) {
            if (! array_key_exists($k, $state) || $state[$k] !== $v && ! (is_numeric($v) && is_numeric($state[$k]) && ! is_string($v) && (float) $state[$k] === (float) $v)) {
                return false;
            }
        }

        return true;
    }

    /** 新建类操作：对象建出来了没有。返回现值，没有就是 null */
    public static function created(PlatformApi $api, string $action, string $target, array $after): ?array
    {
        if ($action === 'pack.create') {
            $hit = array_values(array_filter(self::rows('packs', $api->read(self::READS['packs'])), static fn (array $p): bool => ($p['code'] ?? '') === $target));

            return $hit === [] ? null : self::current($api, 'pack.update', $target)['state'];
        }
        foreach (self::rows('entries', $api->read(self::READS['entries'].'?page_size=30&keyword='.rawurlencode((string) $after['title']))) as $e) {
            if (($e['title'] ?? '') === $after['title'] && ($e['module'] ?? '') === $target) {
                return self::current($api, 'guide_entry.update', (string) $e['id'])['state'];
            }
        }

        return null;
    }

    public static function creates(string $action): bool
    {
        return in_array($action, ['pack.create', 'guide_entry.create'], true);
    }

    /** @return array{label: string, path: string}|null 原生审核在哪个页面 */
    public static function nativeLink(string $action): ?array
    {
        return match (self::native($action)) {
            'commission' => ['label' => '推广佣金', 'path' => '/platform-manage/partner-commission'],
            'switch' => ['label' => '配置变更单', 'path' => '/platform-manage/sys-changes'],
            'market' => ['label' => '商品管理', 'path' => '/platform-manage/market-products'],
            default => null,
        };
    }

    /** 现有审核通道要几位审核人通过（不含发起人）。由那个通道自己说，读不到就是 null，不猜 */
    public static function requiredApprovals(PlatformApi $api, string $action): ?int
    {
        $path = match (self::native($action)) {
            'switch' => self::READS['switches'],
            'commission' => self::READS['commission'],
            'market' => 'market/admin/dual-reviews?actions=PRODUCT_FORCE_DELIST&per_page=1',
            default => null,
        };
        if ($path === null) {
            return null;
        }
        try {
            $n = $api->read($path)['required_approvals'] ?? null;
        } catch (ContentException) {
            return null;
        }

        return is_int($n) && $n > 0 ? $n : null;
    }

    /** 提交现有双审后的单号 */
    public static function nativeRef(string $action, array $data): ?string
    {
        $id = self::native($action) === 'market' ? ($data['review_id'] ?? null) : ($data['id'] ?? null);

        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (string) $id : null;
    }

    /**
     * 现有双审走到哪了。ref 为空（提交时超时）就按内容找自己刚提交的那张。
     *
     * @return array{ref: string, status: string, by: ?int, at: ?string, note: ?string, name: ?string}|null  status: pending/approved/rejected/withdrawn/failed
     */
    public static function nativeStatus(PlatformApi $api, string $action, string $target, array $after, ?string $ref, int $userId): ?array
    {
        $native = self::native($action);
        if ($native === 'switch') {
            if ($ref === null) {
                $open = self::find(self::rows('switches', $api->read(self::READS['switches'])), 'key', $target)['open_change_id'] ?? null;
                if ($open === null) {
                    return null;
                }
            }
            $c = $api->read('ops/config-changes/'.($ref ?? (int) $open));
            if ($ref === null && (empty($c['requested_by_me']) || ($c['meta']['config_key'] ?? '') !== $target || ($c['diff'][0]['after'] ?? null) !== $after['value'])) {
                return null;
            }
            $status = ['succeeded' => 'approved', 'rejected' => 'rejected', 'withdrawn' => 'withdrawn', 'failed' => 'failed', 'expired' => 'failed'][$c['status'] ?? ''] ?? 'pending';

            return ['ref' => (string) $c['id'], 'status' => $status, 'by' => $c['reviewed_by'] ?? null, 'at' => $c['reviewed_at'] ?? null, 'note' => $c['review_note'] ?? null, 'name' => $c['reviewed_by_name'] ?? null];
        }
        $rows = $native === 'commission' ? (array) ($api->read(self::READS['commission'].'/changes')['items'] ?? []) : (array) ($api->read('market/admin/dual-reviews?status=ALL&actions=PRODUCT_FORCE_DELIST&per_page=100')['items'] ?? []);
        foreach ($rows as $c) {
            $same = $ref !== null ? (string) ($c['id'] ?? '') === $ref
                : ($c['status'] ?? '') === 'PENDING' && (int) ($c['requested_by'] ?? 0) === $userId && ($native === 'market' ? (string) ($c['target_id'] ?? '') === $target : self::sameRules((array) ($c['rules'] ?? []), $after));
            if ($same) {
                return ['ref' => (string) $c['id'], 'status' => strtolower((string) $c['status']), 'by' => $c['reviewed_by'] ?? null, 'at' => $c['reviewed_at'] ?? null, 'note' => $c['reject_reason'] ?? $c['review_note'] ?? null, 'name' => null];
            }
        }

        return null;
    }

    // ---------- 内部 ----------

    private static function sameRules(array $rules, array $after): bool
    {
        $have = [];
        foreach ($rules as $r) {
            $have[$r['revenue_type'].'|'.$r['tier_code']] = (int) $r['rate_bp'];
        }

        return self::matches($have, $after);
    }

    private static function tierBody(array $after): array
    {
        $out = [];
        foreach ($after as $k => $v) {
            str_starts_with($k, 'ent.') ? $out['entitlements'][substr($k, 4)] = $v : $out[$k] = $v;
        }

        return $out;
    }

    private static function micros(array $a): array
    {
        $out = [];
        foreach (['price_yuan' => 'unit_price_micros', 'cost_yuan' => 'unit_cost_micros'] as $k => $col) {
            if (array_key_exists($k, $a)) {
                $out[$col] = $a[$k];
            }
        }

        return $out;
    }

    private static function shape(string $key, string $name, array $fields, array $state, array $raw, array $impact, string $effective, string $undo): array
    {
        return compact('key', 'name', 'fields', 'state', 'raw', 'impact', 'effective', 'undo');
    }

    /** @return list<array<string, mixed>> */
    private static function rows(string $what, array $data): array
    {
        $list = match ($what) {
            'tiers' => $data['tiers'] ?? [],
            'commission' => $data['rules'] ?? [],
            'switches' => $data['keys'] ?? [],
            default => $data['items'] ?? [],
        };

        return array_values(array_filter((array) $list, 'is_array'));
    }

    private static function find(array $rows, string $by, string $want): array
    {
        foreach ($rows as $r) {
            if ((string) ($r[$by] ?? '') === $want) {
                return $r;
            }
        }
        throw new ActionRejected('没有找到编号为 '.mb_substr($want, 0, 60).' 的对象，请先查询得到真实编号');
    }

    private static function selfRun(array $product): void
    {
        if ((int) ($product['owner_partner_id'] ?? -1) !== 0) {
            throw new ActionRejected('这是服务商的商品，价格和上下架由服务商自己改；平台只能强制下架');
        }
    }

    private static function number(string $id): string
    {
        return preg_match('/^[1-9]\d{0,17}$/', $id) === 1 ? $id : throw new ActionRejected('编号要是数字');
    }

    private static function tr(mixed $labels, string $key): string
    {
        $v = is_array($labels) ? ($labels[$key] ?? null) : null;

        return is_string($v) ? $v : (is_array($v) && is_string($v['label'] ?? null) ? $v['label'] : $key);
    }

    private static function num(mixed $v): int|float|null
    {
        return is_numeric($v) ? $v + 0 : null;
    }

    private static function parse(array $f, mixed $v): mixed
    {
        $bad = static fn (string $why): ActionRejected => new ActionRejected('「'.$f['label'].'」'.$why);
        if ($f['type'] === 'list') {
            if (! is_array($v)) {
                throw $bad('要给一个列表');
            }

            return array_values(array_filter(array_map(static fn ($x): string => is_string($x) ? trim(mb_substr($x, 0, 400)) : '', array_slice($v, 0, 40)), static fn (string $x): bool => $x !== ''));
        }
        if (is_array($v) || $v === null) {
            throw $bad('的值不对');
        }
        $s = is_bool($v) ? ($v ? '1' : '0') : trim((string) $v);
        switch ($f['type']) {
            case 'bool':
                return match (strtolower($s)) {
                    '1', 'true' => true, '0', 'false' => false, default => throw $bad('只能是 true 或 false'),
                };
            case 'text':
                $s = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s);
                if ($s === '' && $f['label'] === '名称' || mb_strlen($s) > $f['max']) {
                    throw $bad('不能为空，也不能超过 '.$f['max'].' 个字');
                }

                return $s;
            case 'enum':
                return in_array($s, $f['values'], true) ? $s : throw $bad('只能是：'.implode('、', $f['values']));
            case 'setting':
                [$n, $err] = AiSettingsRegistry::normalize($f['key'], $s);

                return $err === null ? $n + 0 : throw $bad($err);
            case 'int':
                if (preg_match('/^-?\d{1,13}$/', $s) !== 1 || (int) $s < $f['min'] || (int) $s > $f['max']) {
                    throw $bad('要是 '.$f['min'].' 到 '.$f['max'].' 之间的整数');
                }

                return (int) $s;
            default:
                // 元 → 分 / 百万分之一元；百分数 → 万分比。按字符串算，不走浮点
                $scale = ['cents' => 2, 'micros' => 6, 'rate' => 2][$f['type']];
                if (preg_match('/^(\d{1,9})(?:\.(\d{1,'.$scale.'})0*)?$/', $s, $m) !== 1) {
                    throw $bad(str_starts_with($s, '-') ? '不能是负数' : ($f['type'] === 'rate' ? '要写百分数，最多两位小数' : '要写多少元，最多 '.$scale.' 位小数'));
                }
                $n = (int) $m[1] * 10 ** $scale + (int) str_pad($m[2] ?? '', $scale, '0');
                if ($f['type'] === 'rate' && $n > 10000) {
                    throw $bad('不能超过 100%');
                }

                return $n;
        }
    }

    /** 给人看的写法 */
    public static function show(array $f, mixed $v): string
    {
        if ($v !== null && ! empty($f['unlimited']) && $v == $f['unlimited'][0]) {
            return '不限';
        }

        return match ($f['type']) {
            'bool' => $v ? '是' : '否',
            'cents' => '¥'.number_format((int) $v / 100, 2, '.', ''),
            'micros' => '¥'.(rtrim(rtrim(number_format((int) $v / 1_000_000, 6, '.', ''), '0'), '.') ?: '0'),
            'rate' => rtrim(rtrim(number_format((int) $v / 100, 2, '.', ''), '0'), '.').'%',
            'list' => implode("\n", (array) $v),
            'enum' => $f['names'][$v] ?? self::STATUS_LABEL[$v] ?? (string) $v,
            'setting' => $v.($f['unit'] ?? '' ? ' '.$f['unit'] : ''),
            default => (string) $v,
        };
    }
}
