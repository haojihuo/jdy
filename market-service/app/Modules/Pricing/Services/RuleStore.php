<?php

namespace App\Modules\Pricing\Services;

use App\Modules\Core\Services\DualReview;
use App\Modules\Pricing\Support\FieldRegistry;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 规则的保存、校验、发布（M2 §4.1、§4.3、§4.6）。
 *   - 保存草稿时就做：字段 / 层合法、锁只在 LOCK_LAYERS、跨字段一致性、同层平局冲突（RULE_CONFLICT）；
 *   - 发布（含回滚 = 以旧版本内容发新版本）一律走双人审核 PRICE_RULE_PUBLISH：发起人 ≠ 审批人（DualReview 校验）；
 *   - L6 单品特批：必须有原因、必须限定 product_id、有效期 ≤ 180 天（破锁的口子必须窄）；
 *   - 生效：effective_from 未到 → SCHEDULED，由 market:pricing-sweep 切 ACTIVE；同 code 旧版本同时转 RETIRED。
 */
final class RuleStore
{
    public const PUBLISH_ACTION = 'PRICE_RULE_PUBLISH';

    public const EDITABLE = ['DRAFT'];

    public function list(array $q): \Illuminate\Database\Query\Builder
    {
        $b = DB::table('mkp_price_rules')->orderBy('layer')->orderBy('code')->orderByDesc('version');
        foreach (['layer', 'status', 'code'] as $k) {
            if (! empty($q[$k])) {
                $b->where($k, $q[$k]);
            }
        }

        return $b;
    }

    public function get(int $id): array
    {
        $r = DB::table('mkp_price_rules')->where('id', $id)->first() ?? throw MarketException::notFound('规则不存在');

        return self::shape($r);
    }

    /** 新建草稿：code 已有生效版本时 = 起草新版本 */
    public function create(array $in, int $operatorId): array
    {
        $in = $this->normalize($in);
        $code = $in['code'];
        $prevLayer = DB::table('mkp_price_rules')->where('code', $code)->value('layer');
        if ($prevLayer !== null && $prevLayer !== $in['layer']) {
            throw MarketException::validation(['layer' => ['同一个规则 code 不能换层（新层请新建规则）']]);
        }
        if (DB::table('mkp_price_rules')->where('code', $code)->whereIn('status', ['DRAFT', 'PENDING_APPROVAL'])->exists()) {
            throw MarketException::duplicate('这条规则已有未发布的草稿，请先改草稿');
        }
        $this->check($in, null);
        $version = (int) DB::table('mkp_price_rules')->where('code', $code)->max('version') + 1;
        $id = (int) DB::table('mkp_price_rules')->insertGetId($this->dbRow($in) + ['code' => $code, 'version' => $version, 'layer' => $in['layer'], 'status' => 'DRAFT',
            'created_by' => $operatorId, 'created_at' => now(), 'updated_at' => now()]);

        return $this->get($id);
    }

    public function update(int $id, array $in): array
    {
        $old = $this->get($id);
        if (! in_array($old['status'], self::EDITABLE, true)) {
            throw MarketException::stateConflict($old['status'], self::EDITABLE, '只有草稿能改；已发布的规则请起草新版本');
        }
        $in = $this->normalize(['code' => $old['code'], 'layer' => $old['layer']] + $in + $old);
        $this->check($in, $id);
        DB::table('mkp_price_rules')->where('id', $id)->update($this->dbRow($in) + ['updated_at' => now()]);

        return $this->get($id);
    }

    /** 提交发布：生成双人审核单（另一位平台管理员批准时才真正发布） */
    public function submit(Request $r, int $id, string $reason): array
    {
        $rule = $this->get($id);
        if ($rule['status'] !== 'DRAFT') {
            throw MarketException::stateConflict($rule['status'], ['DRAFT'], '只有草稿能提交发布');
        }
        $this->check($rule, $id);
        $impact = $this->impactSummary($rule);
        $reviewId = app(DualReview::class)->request($r, self::PUBLISH_ACTION, 'price_rule', (string) $id, ['rule_id' => $id, 'code' => $rule['code'], 'version' => $rule['version'], 'impact' => $impact], $reason);
        DB::table('mkp_price_rules')->where('id', $id)->update(['status' => 'PENDING_APPROVAL', 'dual_review_id' => $reviewId, 'reason' => mb_substr($reason, 0, 500), 'updated_at' => now()]);

        return $this->get($id) + ['dual_review_id' => $reviewId, 'impact' => $impact];
    }

    /** 回滚 = 以旧版本内容起草新版本（再走提交审批） */
    public function rollbackDraft(int $id, int $operatorId): array
    {
        $old = $this->get($id);
        $in = ['code' => $old['code'], 'name' => $old['name'], 'layer' => $old['layer'], 'scope' => $old['scope'], 'constraints' => $old['constraints'], 'priority' => $old['priority'],
            'effective_from' => null, 'effective_to' => $old['effective_to'], 'grace_days' => $old['grace_days'], 'reason' => '回滚到 v'.$old['version']];

        return $this->create($in, $operatorId);
    }

    /** 双人审核执行器：PENDING_APPROVAL → SCHEDULED / ACTIVE */
    public function publish(array $payload, object $req): array
    {
        $id = (int) $payload['rule_id'];
        $rule = $this->get($id);
        if ($rule['status'] !== 'PENDING_APPROVAL') {
            throw MarketException::stateConflict($rule['status'], ['PENDING_APPROVAL'], '规则不在待审批状态');
        }
        $this->check($rule, $id);
        $now = Clock::ts();
        $active = $rule['effective_from'] === null || $rule['effective_from'] <= $now;
        DB::transaction(function () use ($id, $rule, $active, $req) {
            DB::table('mkp_price_rules')->where('id', $id)->update(['status' => $active ? 'ACTIVE' : 'SCHEDULED', 'approved_by' => (int) ($req->reviewed_by ?? $req->reviewer_id ?? 0),
                'published_at' => now(), 'effective_from' => $rule['effective_from'] ?? Clock::ts(), 'updated_at' => now()]);
            if ($active) {
                DB::table('mkp_price_rules')->where('code', $rule['code'])->where('id', '<>', $id)->whereIn('status', ['ACTIVE', 'SCHEDULED'])
                    ->update(['status' => 'RETIRED', 'updated_at' => now()]);
            }
        });
        PolicyResolver::flush();

        return ['rule_id' => $id, 'status' => $active ? 'ACTIVE' : 'SCHEDULED'];
    }

    /** 审核单被驳回：退回草稿 */
    public function onReviewRejected(int $ruleId): void
    {
        DB::table('mkp_price_rules')->where('id', $ruleId)->where('status', 'PENDING_APPROVAL')->update(['status' => 'DRAFT', 'dual_review_id' => null, 'updated_at' => now()]);
    }

    /** 到点切换（market:pricing-sweep） */
    public function activateDue(): int
    {
        $now = Clock::ts();
        $n = 0;
        foreach (DB::table('mkp_price_rules')->where('status', 'SCHEDULED')->where('effective_from', '<=', $now)->get() as $r) {
            DB::transaction(function () use ($r) {
                DB::table('mkp_price_rules')->where('id', $r->id)->update(['status' => 'ACTIVE', 'updated_at' => now()]);
                DB::table('mkp_price_rules')->where('code', $r->code)->where('id', '<>', $r->id)->where('status', 'ACTIVE')->update(['status' => 'RETIRED', 'updated_at' => now()]);
            });
            $n++;
        }
        $n += DB::table('mkp_price_rules')->where('status', 'ACTIVE')->whereNotNull('effective_to')->where('effective_to', '<=', $now)->update(['status' => 'RETIRED', 'updated_at' => now()]);
        PolicyResolver::flush();

        return $n;
    }

    /** 字段级版本对比 */
    public function diff(int $a, int $b): array
    {
        $x = $this->get($a);
        $y = $this->get($b);
        $out = [];
        foreach (array_unique(array_merge(array_keys($x['constraints']), array_keys($y['constraints']))) as $f) {
            $l = $x['constraints'][$f] ?? null;
            $r = $y['constraints'][$f] ?? null;
            if ($l != $r) {
                $out[] = ['field' => $f, 'name' => FieldRegistry::get($f)['name'] ?? $f, 'from' => $l, 'to' => $r];
            }
        }
        foreach (['scope', 'priority', 'effective_from', 'effective_to'] as $k) {
            if ($x[$k] != $y[$k]) {
                $out[] = ['field' => '@'.$k, 'from' => $x[$k], 'to' => $y[$k]];
            }
        }

        return $out;
    }

    /**
     * 影响面：草稿生效后，伙伴在售 SKU 有多少会越界、多少商品佣金会变（按当前伙伴上下文的缓存值，问不到的伙伴只按商品维度算）。
     */
    public function impactSummary(array $rule, int $limit = 2000): array
    {
        $engine = app(PricingEngine::class);
        $out = ['products' => 0, 'skus_out_of_range' => 0, 'commission_changed' => 0, 'partners' => [], 'samples' => []];
        $products = DB::table('mkt_products')->where('owner_partner_id', '>', 0)->whereIn('status', ['ON_SALE', 'PAUSED', 'APPROVED'])->limit($limit)->get();
        foreach ($products as $p) {
            $ctx = $engine->contextFor((array) $p, null, true);
            $before = app(PolicyResolver::class)->resolve($ctx);
            $after = app(PolicyResolver::class)->resolve($ctx + ['extra_rules' => [$rule + ['status' => 'DRAFT']]]);
            $out['products']++;
            $bad = 0;
            foreach (DB::table('mkt_skus')->where('product_id', $p->id)->where('status', 'ACTIVE')->whereNull('private_company_id')->get() as $s) {
                if ($engine->skuErrors((array) $s, $after['policy'], (string) $p->product_type) !== []) {
                    $bad++;
                }
            }
            $cb = app(PolicyResolver::class)->commission($before['policy'], $ctx)['final_bp'];
            $ca = app(PolicyResolver::class)->commission($after['policy'], $ctx)['final_bp'];
            if ($bad > 0 || $cb !== $ca) {
                $out['partners'][(int) $p->owner_partner_id] = true;
                if (count($out['samples']) < 20) {
                    $out['samples'][] = ['product_id' => (int) $p->id, 'title' => $p->title, 'skus_out_of_range' => $bad, 'commission_bp' => [$cb, $ca]];
                }
            }
            $out['skus_out_of_range'] += $bad;
            $out['commission_changed'] += $cb !== $ca ? 1 : 0;
        }
        $out['partners'] = count($out['partners']);

        return $out;
    }

    public static function shape(object|array $r): array
    {
        $r = (array) $r;

        return ['id' => (int) $r['id'], 'code' => $r['code'], 'version' => (int) $r['version'], 'name' => $r['name'], 'layer' => $r['layer'], 'layer_name' => FieldRegistry::LAYER_NAMES[$r['layer']] ?? $r['layer'],
            'status' => $r['status'], 'scope' => Clock::decode($r['scope']), 'constraints' => Clock::decode($r['constraints']), 'priority' => (int) $r['priority'],
            'effective_from' => $r['effective_from'], 'effective_to' => $r['effective_to'], 'grace_days' => $r['grace_days'] !== null ? (int) $r['grace_days'] : null,
            'reason' => $r['reason'], 'dual_review_id' => $r['dual_review_id'] !== null ? (int) $r['dual_review_id'] : null, 'created_by' => (int) $r['created_by'],
            'approved_by' => $r['approved_by'] !== null ? (int) $r['approved_by'] : null, 'published_at' => $r['published_at'], 'updated_at' => (string) $r['updated_at']];
    }

    private function normalize(array $in): array
    {
        $code = strtoupper(trim((string) ($in['code'] ?? '')));
        if (! preg_match('/^[A-Z0-9][A-Z0-9_-]{1,47}$/', $code)) {
            throw MarketException::validation(['code' => ['规则 code 只能用大写字母、数字、横线、下划线']]);
        }
        $layer = (string) ($in['layer'] ?? '');
        if (! in_array($layer, FieldRegistry::LAYERS, true)) {
            throw MarketException::validation(['layer' => ['层只能是 '.implode(' / ', FieldRegistry::LAYERS)]]);
        }
        $scope = array_intersect_key((array) ($in['scope'] ?? []), array_flip(FieldRegistry::SCOPE_DIMS));
        $cons = [];
        foreach ((array) ($in['constraints'] ?? []) as $k => $c) {
            $cons[$k] = is_array($c) && array_key_exists('value', $c) ? ['value' => $c['value'], 'lock' => (bool) ($c['lock'] ?? false), 'note' => isset($c['note']) ? mb_substr((string) $c['note'], 0, 200) : null]
                : ['value' => $c, 'lock' => false, 'note' => null];
        }

        return ['code' => $code, 'name' => mb_substr((string) ($in['name'] ?? $code), 0, 128), 'layer' => $layer, 'scope' => $scope, 'constraints' => $cons,
            'priority' => (int) ($in['priority'] ?? 0), 'effective_from' => isset($in['effective_from']) && $in['effective_from'] !== '' ? Clock::ts(Clock::parse((string) $in['effective_from'])) : null,
            'effective_to' => isset($in['effective_to']) && $in['effective_to'] !== '' ? Clock::ts(Clock::parse((string) $in['effective_to'])) : null,
            'grace_days' => isset($in['grace_days']) ? max(0, min(90, (int) $in['grace_days'])) : null, 'reason' => isset($in['reason']) ? mb_substr((string) $in['reason'], 0, 500) : null,
            'change_ticket' => isset($in['change_ticket']) ? mb_substr((string) $in['change_ticket'], 0, 64) : null];
    }

    private function dbRow(array $in): array
    {
        return ['name' => $in['name'], 'scope' => Clock::json($in['scope'] ?: null), 'constraints' => (string) Clock::json($in['constraints']), 'priority' => $in['priority'],
            'effective_from' => $in['effective_from'], 'effective_to' => $in['effective_to'], 'grace_days' => $in['grace_days'], 'reason' => $in['reason'], 'change_ticket' => $in['change_ticket'] ?? null];
    }

    /** 保存 / 提交 / 发布都跑一遍：字段、层、锁、一致性、L6 约束、同层平局 */
    private function check(array $in, ?int $selfId): void
    {
        $errors = [];
        $layer = $in['layer'];
        if ($in['constraints'] === []) {
            $errors['constraints'][] = '至少设置一个字段';
        }
        foreach ($in['constraints'] as $f => $c) {
            $def = FieldRegistry::get($f);
            if ($def === null) {
                $errors['constraints.'.$f][] = '没有这个字段（字段只能由研发在注册表里加）';

                continue;
            }
            if (! in_array($layer, $def['layers'], true)) {
                $errors['constraints.'.$f][] = '「'.$def['name'].'」不能在 '.$layer.'（'.(FieldRegistry::LAYER_NAMES[$layer] ?? '').'）层设置';
            }
            if ($c['lock'] && ! in_array($layer, FieldRegistry::LOCK_LAYERS, true)) {
                $errors['constraints.'.$f][] = '只有 '.implode(' / ', FieldRegistry::LOCK_LAYERS).' 层能加锁';
            }
            if ($e = FieldRegistry::valueError($f, $c['value'])) {
                $errors['constraints.'.$f][] = $e;
            }
        }
        $v = fn (string $k) => $in['constraints'][$k]['value'] ?? null;
        if ($v('price_min_cents') !== null && $v('price_max_cents') !== null && $v('price_min_cents') > $v('price_max_cents')) {
            $errors['constraints.price_min_cents'][] = '标价下限不能大于上限';
        }
        if ($v('commission_floor_bp') !== null && $v('commission_ceiling_bp') !== null && $v('commission_floor_bp') > $v('commission_ceiling_bp')) {
            $errors['constraints.commission_floor_bp'][] = '佣金下限不能大于上限';
        }
        if ($v('bundle_discount_max_pct') !== null && ($v('bundle_discount_max_pct') > 90 || $v('bundle_discount_max_pct') < 0)) {
            $errors['constraints.bundle_discount_max_pct'][] = '组合折扣上限必须在 0~90% 之间';
        }
        if ($v('discount_max_pct') !== null && ($v('discount_max_pct') > 100 || $v('discount_max_pct') < 0)) {
            $errors['constraints.discount_max_pct'][] = '折扣必须在 0~100% 之间';
        }
        $m = $v('milestone_rule');
        if (is_array($m) && (int) ($m['first_max_pct'] ?? 0) + (int) ($m['final_min_pct'] ?? 0) > 100) {
            $errors['constraints.milestone_rule'][] = '首期上限 + 尾款下限不能超过 100%';
        }
        foreach (['commission_rate_bp', 'commission_floor_bp', 'commission_ceiling_bp', 'renewal_commission_rate_bp'] as $k) {
            if ($v($k) !== null && ($v($k) < 0 || $v($k) > 10000)) {
                $errors['constraints.'.$k][] = '佣金必须在 0~10000（万分比）之间';
            }
        }
        if ($in['effective_from'] !== null && $in['effective_to'] !== null && $in['effective_from'] >= $in['effective_to']) {
            $errors['effective_to'][] = '结束时间要晚于开始时间';
        }
        if ($layer === 'L0' && $in['scope'] !== []) {
            $errors['scope'][] = '全局层不能带作用域';
        }
        if ($layer === 'L6') {
            if (empty($in['scope']['product_id'])) {
                $errors['scope.product_id'][] = '单品特批必须指定商品';
            }
            if (trim((string) $in['reason']) === '') {
                $errors['reason'][] = '单品特批必须写原因';
            }
            $from = Clock::parse($in['effective_from'] ?? Clock::ts()) ?? Clock::now();
            if ($in['effective_to'] === null || Clock::parse($in['effective_to']) > $from->addDays(180)) {
                $errors['effective_to'][] = '单品特批有效期不能超过 180 天';
            }
        }
        if ($layer === 'LC' && ($in['effective_from'] === null || $in['effective_to'] === null)) {
            $errors['effective_to'][] = '营销活动层必须有起止时间';
        }
        if ($errors !== []) {
            throw MarketException::validation($errors, '规则不合法');
        }
        $this->conflicts($in, $selfId);
    }

    /** 同层平局：维度数相同、priority 相同、作用域可能同时命中、生效期重叠、设置了同一字段 → RULE_CONFLICT */
    private function conflicts(array $in, ?int $selfId): void
    {
        $spec = PolicyResolver::specificity($in['scope']);
        $q = DB::table('mkp_price_rules')->where('layer', $in['layer'])->where('code', '<>', $in['code'])->where('priority', $in['priority'])
            ->whereIn('status', ['DRAFT', 'PENDING_APPROVAL', 'SCHEDULED', 'ACTIVE']);
        if ($selfId) {
            $q->where('id', '<>', $selfId);
        }
        foreach ($q->get() as $o) {
            $o = PolicyResolver::row($o);
            if (PolicyResolver::specificity($o['scope']) !== $spec || ! self::overlap($in['scope'], $o['scope'])) {
                continue;
            }
            if (! self::timeOverlap($in['effective_from'], $in['effective_to'], $o['effective_from'], $o['effective_to'])) {
                continue;
            }
            $shared = array_values(array_intersect(array_keys($in['constraints']), array_keys($o['constraints'])));
            if ($shared !== []) {
                throw new MarketException('RULE_CONFLICT', '与规则 '.$o['code'].'@v'.$o['version'].' 同层平局（作用域维度数和优先级都相同），请调整优先级或作用域', 409,
                    ['rule' => $o['code'], 'version' => $o['version'], 'fields' => $shared]);
            }
        }
    }

    private static function overlap(array $a, array $b): bool
    {
        foreach (FieldRegistry::SCOPE_DIMS as $d) {
            $x = $a[$d] ?? null;
            $y = $b[$d] ?? null;
            if ($x === null || $x === [] || $y === null || $y === []) {
                continue;
            }
            if (array_intersect(array_map('strval', (array) $x), array_map('strval', (array) $y)) === []) {
                return false;
            }
        }

        return true;
    }

    private static function timeOverlap(?string $af, ?string $at, ?string $bf, ?string $bt): bool
    {
        return ($at === null || $bf === null || $bf < $at) && ($bt === null || $af === null || $af < $bt);
    }
}
