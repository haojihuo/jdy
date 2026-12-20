<?php

namespace App\Modules\Pricing\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Modules\Pricing\Services\PolicyResolver;
use App\Modules\Pricing\Services\PricingEngine;
use App\Modules\Pricing\Services\RuleStore;
use App\Modules\Pricing\Support\FieldRegistry;
use App\Support\Api;
use App\Support\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * 平台端「定价规则」（M2 §4.6）：字段注册表、规则列表 / 编辑草稿、提交发布（双人，审批在 /admin/dual-reviews）、
 * 回滚（以旧版本起草新版本）、影响面、版本对比、试算器、伙伴视角预览。
 */
final class AdminPriceRuleController extends Controller
{
    public function __construct(private readonly RuleStore $store, private readonly PricingEngine $engine, private readonly PolicyResolver $resolver, private readonly AuditLogger $audit) {}

    public function fields(): JsonResponse
    {
        $out = [];
        foreach (FieldRegistry::fields() as $code => $f) {
            $out[] = ['code' => $code] + $f;
        }

        return Api::ok(['items' => $out, 'layers' => FieldRegistry::LAYER_NAMES, 'lock_layers' => FieldRegistry::LOCK_LAYERS, 'scope_dims' => FieldRegistry::SCOPE_DIMS]);
    }

    public function index(Request $r): JsonResponse
    {
        return Api::ok(Api::page($this->store->list($r->query()), $r, fn ($x) => RuleStore::shape($x)));
    }

    public function show(int $id): JsonResponse
    {
        return Api::ok($this->store->get($id));
    }

    public function store(Request $r): JsonResponse
    {
        $rule = $this->store->create($r->all(), Ctx::userId($r));
        $this->audit->log($r, 'pricing.rule.create', 'price_rule', $rule['id'], null, $rule);

        return Api::ok($rule);
    }

    public function update(Request $r, int $id): JsonResponse
    {
        $before = $this->store->get($id);
        $rule = $this->store->update($id, $r->all());
        $this->audit->log($r, 'pricing.rule.update', 'price_rule', $id, $before, $rule);

        return Api::ok($rule);
    }

    public function submit(Request $r, int $id): JsonResponse
    {
        $b = $r->validate(['reason' => 'required|string|max:500']);

        return Api::ok($this->store->submit($r, $id, $b['reason']));
    }

    public function rollback(Request $r, int $id): JsonResponse
    {
        return Api::ok($this->store->rollbackDraft($id, Ctx::userId($r)));
    }

    public function impact(int $id): JsonResponse
    {
        return Api::ok($this->store->impactSummary($this->store->get($id)));
    }

    public function diff(Request $r): JsonResponse
    {
        $b = $r->validate(['a' => 'required|integer', 'b' => 'required|integer']);

        return Api::ok(['items' => $this->store->diff((int) $b['a'], (int) $b['b'])]);
    }

    /** 试算器：真实商品（product_id）或虚拟商品（类型 + 类目 + 等级 + 套餐 + 评分 + 地区）+ 价格；可带 rule_id 把草稿一起算 */
    public function trial(Request $r): JsonResponse
    {
        $b = $r->validate(['product_id' => 'nullable|integer', 'product_type' => 'nullable|string|max:16', 'category_ids' => 'nullable|array', 'partner_level' => 'nullable|string|max:16',
            'partner_plan_code' => 'nullable|string|max:32', 'partner_role_type' => 'nullable|string|max:32', 'score' => 'nullable|numeric', 'score_band' => 'nullable|string|max:4',
            'region' => 'nullable|string|max:16', 'industry' => 'nullable|string|max:32', 'subject_id' => 'nullable|integer', 'sku' => 'nullable|array', 'promo' => 'nullable|array',
            'bundle' => 'nullable|array', 'rule_id' => 'nullable|integer']);
        if (! empty($b['rule_id'])) {
            $rule = $this->store->get((int) $b['rule_id']);
            $ctx = $b + ['product_type' => 'APP_SYSTEM'];
            $res = $this->resolver->resolve($ctx + ['extra_rules' => [$rule]]);

            return Api::ok(['policy' => $res['policy'], 'trace' => $res['trace'], 'fee' => $this->resolver->commission($res['policy'], $ctx)]);
        }

        return Api::ok($this->engine->check($b));
    }

    /** 伙伴视角：选一个伙伴，看他的定价助手（按商品类型） */
    public function preview(Request $r): JsonResponse
    {
        $b = $r->validate(['subject_id' => 'required|integer|min:1', 'product_type' => 'nullable|string|max:16']);
        $ctx = ['product_type' => $b['product_type'] ?? 'APP_SYSTEM', 'partner_id' => (int) $b['subject_id']] + $this->engine->partnerDims((int) $b['subject_id']);
        $res = $this->resolver->resolve($ctx);

        return Api::ok(['context' => $ctx, 'trace' => $res['trace'], 'fee' => $this->resolver->commission($res['policy'], $ctx)]);
    }
}
