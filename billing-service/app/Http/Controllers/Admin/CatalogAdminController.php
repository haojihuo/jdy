<?php

namespace App\Http\Controllers\Admin;

use App\Billing\AuditLogger;
use App\Billing\Catalog;
use App\Billing\Support\Api;
use App\Billing\Support\BillingException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 平台端目录配置（§5.4）：版本、价格、资源包、计量项。所有写操作记审计。
 * 配额模板只增不改：改了某版本的配额就给它生成一个新的模板号（version + 1），已售订阅仍按买时的模板号取配额。
 */
class CatalogAdminController extends Controller
{
    public function __construct(
        private readonly Catalog $catalog,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * 保存接口既认 {items:[...]}，也认单个对象（平台端页面 PUT 集合路径、请求体里带 code / key）。
     *
     * @return array<string, mixed>
     */
    private function itemsOf(Request $request): array
    {
        $all = $request->all();
        if (! isset($all['items']) && (isset($all['code']) || isset($all['key']))) {
            $request->replace(['items' => [$all]]);
        }

        return $request->all();
    }

    /**
     * 可选的前置条件：expect = 调用方看到的原值。行锁内比对，和现在不一样就整批不改（AI 配置助手用，页面不传就和原来一样）。
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $now
     */
    private function assertExpected(array $item, array $now): void
    {
        foreach ((array) ($item['expect'] ?? []) as $k => $v) {
            if (! is_scalar($v ?? '') || ! array_key_exists($k, $now) || (string) ($now[$k] ?? '') !== (string) ($v ?? '')) {
                throw BillingException::conflict('STALE_VALUE', '这一项刚被别人改过，请刷新后再改');
            }
        }
    }

    public function editions(): JsonResponse
    {
        $out = [];
        $meters = $this->catalog->meters();
        foreach ($this->catalog->editions() as $code => $e) {
            $quotas = $this->catalog->quotas($code, (int) $e->version);
            $out[] = [
                'code' => $code, 'name' => $e->name, 'rank' => (int) $e->rank, 'sellable' => (bool) $e->sellable,
                'trial_allowed' => (bool) $e->trial_allowed,
                'trial_days' => $e->trial_allowed ? (int) config('billing.trial_days') : 0,
                'version' => (int) $e->version, 'status' => (int) $e->status,
                'sort' => (int) $e->sort, 'sort_order' => (int) $e->sort, 'description' => $e->description,
                'upstream_plan_id' => $e->upstream_plan_id !== null ? (int) $e->upstream_plan_id : null,
                'quotas' => $quotas,
                'meters' => array_filter($quotas, fn ($k) => isset($meters[$k]) && $meters[$k]->type !== 'FEATURE', ARRAY_FILTER_USE_KEY),
                'features' => array_filter($quotas, fn ($k) => isset($meters[$k]) && $meters[$k]->type === 'FEATURE', ARRAY_FILTER_USE_KEY),
                'active_subscriptions' => DB::table('subscriptions')->where('edition_code', $code)->count(),
                'updated_at' => $e->updated_at,
                'updated_by_name' => null,
                // 应用市场 K8：版本赠送的市场应用（product/15 MH8；只加字段）
                'market_gift_items' => is_string($e->market_gift_items ?? null) ? (json_decode($e->market_gift_items, true) ?: []) : [],
            ];
        }

        return Api::ok(['items' => $out]);
    }

    public function updateEditions(Request $request): JsonResponse
    {
        // 页面字段名：meters / features（合并成 quotas）、sort_order、trial_days（>0 = 可试用）
        $body = $this->itemsOf($request);
        foreach ((array) ($body['items'] ?? []) as $i => $item) {
            if (! is_array($item)) {
                continue;
            }
            if (isset($item['meters']) || isset($item['features'])) {
                $item['quotas'] = array_merge((array) ($item['quotas'] ?? []), (array) ($item['meters'] ?? []), (array) ($item['features'] ?? []));
            }
            if (isset($item['sort_order']) && ! isset($item['sort'])) {
                $item['sort'] = $item['sort_order'];
            }
            if (isset($item['trial_days']) && ! isset($item['trial_allowed'])) {
                $item['trial_allowed'] = (int) $item['trial_days'] > 0;
            }
            unset($item['meters'], $item['features'], $item['sort_order'], $item['trial_days']);
            $body['items'][$i] = $item;
        }
        $request->replace($body);
        $in = $request->validate([
            'items' => 'required|array|min:1|max:20',
            'items.*.code' => ['required', 'string', 'max:32', 'regex:/^[A-Z][A-Z0-9_]*$/'],
            'items.*.name' => 'sometimes|string|max:64',
            'items.*.rank' => 'sometimes|integer|min:0|max:99',
            'items.*.sellable' => 'sometimes|boolean',
            'items.*.trial_allowed' => 'sometimes|boolean',
            'items.*.status' => 'sometimes|integer|in:0,1',
            'items.*.sort' => 'sometimes|integer',
            'items.*.description' => 'sometimes|nullable|string|max:500',
            'items.*.quotas' => 'sometimes|array',
            'items.*.quotas.*' => 'integer|min:-1',
            'items.*.expect' => 'sometimes|array',
            'items.*.market_gift_items' => 'sometimes|nullable|array|max:20',
        ]);
        $meters = $this->catalog->meters();
        $changed = [];
        DB::transaction(function () use ($in, $meters, $request, &$changed): void {
            foreach ($in['items'] as $item) {
                $code = $item['code'];
                $before = DB::table('editions')->where('code', $code)->lockForUpdate()->first();
                if ($before === null) {
                    if (! isset($item['name'])) {
                        throw BillingException::invalid('EDITION_FIELDS_REQUIRED', '新建版本要给 name（rank 不给时按 50）');
                    }
                    DB::table('editions')->insert([
                        'code' => $code, 'name' => $item['name'], 'rank' => $item['rank'] ?? 50, 'sellable' => $item['sellable'] ?? false,
                        'trial_allowed' => $item['trial_allowed'] ?? false, 'version' => 0, 'status' => $item['status'] ?? 1,
                        'sort' => $item['sort'] ?? 100, 'description' => $item['description'] ?? null, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $before = DB::table('editions')->where('code', $code)->first();
                }
                $beforeQuotas = (int) $before->version > 0 ? $this->catalog->quotas($code, (int) $before->version) : [];
                $expect = (array) ($item['expect'] ?? []);
                $this->assertExpected(['expect' => array_diff_key($expect, ['quotas' => 1])], (array) $before);
                $this->assertExpected(['expect' => (array) ($expect['quotas'] ?? [])], $beforeQuotas);
                $row = array_intersect_key($item, array_flip(['name', 'rank', 'sellable', 'trial_allowed', 'status', 'sort', 'description']));
                $version = (int) $before->version;
                if (isset($item['quotas'])) {
                    foreach (array_keys($item['quotas']) as $k) {
                        if (! isset($meters[$k])) {
                            throw BillingException::invalid('UNKNOWN_METER', '没有这个计量项：'.$k);
                        }
                    }
                    $newQuotas = array_merge($beforeQuotas, array_map('intval', $item['quotas']));
                    if ($newQuotas != $beforeQuotas || $version === 0) {
                        $version++;
                        foreach ($newQuotas as $k => $v) {
                            DB::table('edition_quotas')->insert([
                                'edition_code' => $code, 'version' => $version, 'meter_key' => $k, 'limit_value' => $v,
                                'created_at' => now(), 'updated_at' => now(),
                            ]);
                        }
                        $row['version'] = $version;
                    }
                }
                if (array_key_exists('market_gift_items', $item)) {
                    $gifts = \App\Billing\Market\EditionGiftService::normalizeItems($item['market_gift_items']);
                    $row['market_gift_items'] = $gifts === [] ? null : json_encode($gifts, JSON_UNESCAPED_UNICODE);
                }
                if ($row !== []) {
                    DB::table('editions')->where('code', $code)->update($row + ['updated_at' => now()]);
                }
                $this->catalog->flush();
                $after = DB::table('editions')->where('code', $code)->first();
                $this->audit->log($request, 'admin.edition.update', 'edition', $code,
                    ['edition' => $before, 'quotas' => $beforeQuotas],
                    ['edition' => $after, 'quotas' => $this->catalog->quotas($code, (int) $after->version)]);
                $changed[] = $code;
            }
        });
        $this->catalog->flush();

        return $this->editions();
    }

    public function skus(): JsonResponse
    {
        return Api::ok(['items' => DB::table('skus')->orderBy('edition_code')->orderBy('months')->get()->map(fn ($s) => [
            'code' => $s->code, 'edition_code' => $s->edition_code, 'cycle' => $s->cycle, 'months' => (int) $s->months,
            'price_cents' => (int) $s->price_cents, 'status' => (int) $s->status, 'enabled' => (int) $s->status === 1, 'updated_at' => $s->updated_at,
        ])->all()]);
    }

    public function updateSkus(Request $request): JsonResponse
    {
        $body = $this->itemsOf($request);
        foreach ((array) ($body['items'] ?? []) as $i => $item) {
            if (is_array($item) && array_key_exists('enabled', $item) && ! isset($item['status'])) {
                $body['items'][$i]['status'] = $item['enabled'] ? 1 : 0;
            }
        }
        $request->replace($body);
        $in = $request->validate([
            'items' => 'required|array|min:1|max:50',
            'items.*.code' => ['required', 'string', 'max:48', 'regex:/^[A-Z][A-Z0-9_]*$/'],
            'items.*.edition_code' => 'required|string|max:32',
            'items.*.cycle' => 'required|in:MONTH,YEAR',
            'items.*.price_cents' => 'required|integer|min:0',
            'items.*.status' => 'sometimes|integer|in:0,1',
            'items.*.expect' => 'sometimes|array',
        ]);
        DB::transaction(function () use ($in, $request): void {
            foreach ($in['items'] as $item) {
                $this->catalog->editionOrFail($item['edition_code']);
                $before = DB::table('skus')->where('code', $item['code'])->lockForUpdate()->first();
                $this->assertExpected($item, (array) $before);
                $row = [
                    'edition_code' => $item['edition_code'], 'cycle' => $item['cycle'], 'months' => $item['cycle'] === 'YEAR' ? 12 : 1,
                    'price_cents' => $item['price_cents'], 'status' => $item['status'] ?? 1, 'updated_at' => now(),
                ];
                if ($before) {
                    DB::table('skus')->where('id', $before->id)->update($row);
                } else {
                    DB::table('skus')->insert($row + ['code' => $item['code'], 'created_at' => now()]);
                }
                $this->audit->log($request, 'admin.sku.upsert', 'sku', $item['code'], $before, DB::table('skus')->where('code', $item['code'])->first());
            }
        });

        return $this->skus();
    }

    public function packs(): JsonResponse
    {
        $ranks = [];
        foreach ($this->catalog->editions() as $code => $e) {
            $ranks[(int) $e->rank] ??= $code;
        }

        return Api::ok(['items' => DB::table('packs')->orderBy('sort')->get()->map(fn ($p) => [
            'code' => $p->code, 'name' => $p->name, 'meter' => $p->meter_key, 'meter_key' => $p->meter_key,
            'qty' => (int) $p->amount, 'amount' => (int) $p->amount, 'price_cents' => (int) $p->price_cents,
            'validity' => $p->validity, 'validity_months' => $p->validity === '12M' ? 12 : null,
            'min_edition_rank' => (int) $p->min_edition_rank, 'min_edition' => $ranks[(int) $p->min_edition_rank] ?? null,
            'status' => (int) $p->status, 'enabled' => (int) $p->status === 1, 'sort' => (int) $p->sort, 'updated_at' => $p->updated_at,
        ])->all()]);
    }

    public function updatePacks(Request $request): JsonResponse
    {
        // 页面字段名：meter、qty、validity_months（null/0 = 跟随主套餐，12 = 12 个月）、min_edition、enabled
        $body = $this->itemsOf($request);
        foreach ((array) ($body['items'] ?? []) as $i => $item) {
            if (! is_array($item)) {
                continue;
            }
            if (isset($item['meter']) && ! isset($item['meter_key'])) {
                $item['meter_key'] = $item['meter'];
            }
            if (isset($item['qty']) && ! isset($item['amount'])) {
                $item['amount'] = $item['qty'];
            }
            if (array_key_exists('validity_months', $item) && ! isset($item['validity'])) {
                $item['validity'] = (int) $item['validity_months'] > 0 ? '12M' : 'PLAN';
            }
            if (! empty($item['min_edition']) && ! isset($item['min_edition_rank'])) {
                $item['min_edition_rank'] = (int) ($this->catalog->edition((string) $item['min_edition'])->rank ?? 1);
            }
            if (array_key_exists('enabled', $item) && ! isset($item['status'])) {
                $item['status'] = $item['enabled'] ? 1 : 0;
            }
            unset($item['meter'], $item['qty'], $item['validity_months'], $item['min_edition'], $item['enabled']);
            $body['items'][$i] = $item;
        }
        $request->replace($body);
        $in = $request->validate([
            'items' => 'required|array|min:1|max:50',
            'items.*.code' => ['required', 'string', 'max:48', 'regex:/^[A-Z][A-Z0-9_]*$/'],
            'items.*.name' => 'sometimes|string|max:64',
            'items.*.meter_key' => 'sometimes|string|max:48',
            'items.*.amount' => 'sometimes|integer|min:1',
            'items.*.price_cents' => 'sometimes|integer|min:0',
            'items.*.validity' => 'sometimes|in:PLAN,12M',
            'items.*.min_edition_rank' => 'sometimes|integer|min:0',
            'items.*.status' => 'sometimes|integer|in:0,1',
            'items.*.sort' => 'sometimes|integer',
            'items.*.expect' => 'sometimes|array',
            'items.*.expect_absent' => 'sometimes|boolean',
        ]);
        DB::transaction(function () use ($in, $request): void {
            foreach ($in['items'] as $item) {
                $before = DB::table('packs')->where('code', $item['code'])->lockForUpdate()->first();
                $this->assertExpected($item, (array) $before);
                if ($before && ! empty($item['expect_absent'])) {
                    throw BillingException::conflict('STALE_VALUE', '已经有这个编号的加量包了');
                }
                if (isset($item['meter_key'])) {
                    $m = $this->catalog->meterOrFail($item['meter_key']);
                    if (! in_array($m->type, ['FLOW', 'STOCK'], true)) {
                        throw BillingException::invalid('PACK_METER_INVALID', '资源包只能加月度用量或存量类计量项');
                    }
                }
                $row = array_intersect_key($item, array_flip(['name', 'meter_key', 'amount', 'price_cents', 'validity', 'min_edition_rank', 'status', 'sort']));
                if ($before) {
                    DB::table('packs')->where('id', $before->id)->update($row + ['updated_at' => now()]);
                } else {
                    if (! isset($item['name'], $item['meter_key'], $item['amount'], $item['price_cents'])) {
                        throw BillingException::invalid('PACK_FIELDS_REQUIRED', '新建资源包要给 name、meter_key、amount、price_cents');
                    }
                    DB::table('packs')->insert($row + ['code' => $item['code'], 'created_at' => now(), 'updated_at' => now()]);
                }
                $this->audit->log($request, 'admin.pack.upsert', 'pack', $item['code'], $before, DB::table('packs')->where('code', $item['code'])->first());
            }
        });

        return $this->packs();
    }

    public function meters(): JsonResponse
    {
        return Api::ok(['items' => array_values(array_map(fn ($m) => [
            'key' => $m->key, 'name' => $m->name, 'type' => $m->type, 'unit' => $m->unit,
            'unit_price_micros' => $m->type === 'FLOW' ? (int) $m->unit_price_micros : null, 'unit_cost_micros' => (int) $m->unit_cost_micros,
            'enforce' => (bool) $m->enforce, 'reverse' => (bool) $m->reverse, 'executors' => $m->executors,
            'route_hint' => $m->route_hint, 'sort' => (int) $m->sort, 'sort_order' => (int) $m->sort, 'updated_at' => $m->updated_at,
        ], $this->catalog->meters())), 'global_enforce' => (bool) config('billing.enforce')]);
    }

    public function updateMeters(Request $request): JsonResponse
    {
        $this->itemsOf($request);
        $in = $request->validate([
            'items' => 'required|array|min:1|max:100',
            'items.*.key' => 'required|string|max:48',
            'items.*.name' => 'sometimes|string|max:64',
            'items.*.unit_price_micros' => 'sometimes|nullable|integer|min:0',
            'items.*.unit_cost_micros' => 'sometimes|nullable|integer|min:0',
            'items.*.enforce' => 'sometimes|boolean',
            'items.*.expect' => 'sometimes|array',
        ]);
        DB::transaction(function () use ($in, $request): void {
            foreach ($in['items'] as $item) {
                $before = DB::table('meters')->where('key', $item['key'])->lockForUpdate()->first();
                $this->assertExpected($item, (array) $before);
                if ($before === null) {
                    throw BillingException::invalid('UNKNOWN_METER', '没有这个计量项：'.$item['key'].'（计量项 key 由种子数据决定，不能新建）');
                }
                $row = array_intersect_key($item, array_flip(['name', 'unit_price_micros', 'unit_cost_micros', 'enforce']));
                // null = 不按量卖 / 没配成本，存 0
                foreach (['unit_price_micros', 'unit_cost_micros'] as $c) {
                    if (array_key_exists($c, $row) && $row[$c] === null) {
                        $row[$c] = 0;
                    }
                }
                DB::table('meters')->where('id', $before->id)->update($row + ['updated_at' => now()]);
                $this->audit->log($request, 'admin.meter.update', 'meter', $item['key'], $before, DB::table('meters')->where('id', $before->id)->first());
            }
        });
        $this->catalog->flush();

        return $this->meters();
    }
}
