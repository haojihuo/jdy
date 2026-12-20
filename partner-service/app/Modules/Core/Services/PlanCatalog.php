<?php

namespace App\Modules\Core\Services;

use App\Support\PartnerException;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;

/** 角色类型与套餐的只读查询（Core 内部用；其他模块读配置也可以用它） */
class PlanCatalog
{
    public function roleType(string $code): ?object
    {
        return DB::table('pt_role_types')->where('code', $code)->first();
    }

    public function roleTypeById(int $id): ?object
    {
        return DB::table('pt_role_types')->where('id', $id)->first();
    }

    public function plan(int $planId): object
    {
        $p = DB::table('pt_plans')->where('id', $planId)->first();
        if ($p === null) {
            throw PartnerException::validation(['plan' => ['套餐不存在']]);
        }

        return $p;
    }

    /** 同 code 的最新版本（续费、升级都切到它，P1 §3.1） */
    public function latest(string $planCode, ?int $roleTypeId = null): ?object
    {
        return DB::table('pt_plans')->where('code', $planCode)->where('is_latest', true)
            ->when($roleTypeId !== null, fn ($q) => $q->where('role_type_id', $roleTypeId))->first();
    }

    /** @return array{price_cents:int, first_price_cents:?int, months:int} */
    public function price(int $planId, ?int $months = null): array
    {
        $plan = $this->plan($planId);
        $months ??= (int) $plan->period_months;
        $row = DB::table('pt_plan_prices')->where('plan_id', $planId)->where('months', $months)->first()
            ?? DB::table('pt_plan_prices')->where('plan_id', $planId)->orderBy('months')->first();
        if ($row === null) {
            return ['price_cents' => 0, 'first_price_cents' => null, 'months' => $months];
        }

        return ['price_cents' => (int) $row->price_cents, 'first_price_cents' => $row->first_price_cents !== null ? (int) $row->first_price_cents : null, 'months' => (int) $row->months];
    }

    /** @return list<array{months:int, price_cents:int, first_price_cents:?int}> */
    public function prices(int $planId): array
    {
        return DB::table('pt_plan_prices')->where('plan_id', $planId)->orderBy('months')->get()
            ->map(fn ($r) => ['months' => (int) $r->months, 'price_cents' => (int) $r->price_cents, 'first_price_cents' => $r->first_price_cents !== null ? (int) $r->first_price_cents : null])->all();
    }

    /** @return list<array{key:string, source:string, value:int, value_str:?string, combine_mode:?string}> */
    public function entitlements(int $planId): array
    {
        return DB::table('pt_plan_entitlements')->where('plan_id', $planId)->orderBy('source')->orderBy('key')->get()
            ->map(fn ($r) => ['key' => (string) $r->key, 'source' => (string) $r->source, 'value' => (int) $r->value, 'value_str' => $r->value_str, 'combine_mode' => $r->combine_mode])->all();
    }

    /** A 类权益 → billing grants 的 items：{meter:{value, mode}}（契约 H5） */
    public function billingItems(int $planId): array
    {
        $items = [];
        foreach ($this->entitlements($planId) as $e) {
            if ($e['source'] === 'BILLING') {
                $items[$e['key']] = ['value' => $e['value'], 'mode' => $e['combine_mode'] ?: 'ADD'];
            }
        }

        return $items;
    }

    /** @return list<object> */
    public function giftItems(?int $bundleId): array
    {
        if ($bundleId === null) {
            return [];
        }

        return DB::table('pt_gift_bundle_items')->where('bundle_id', $bundleId)->orderBy('id')->get()->all();
    }

    /** 流程 / 门槛 code：套餐上填了用套餐的，否则用角色类型默认 */
    public function flowCode(object $plan, string $kind): ?string
    {
        $col = $kind.'_flow_code';
        if (! empty($plan->{$col})) {
            return (string) $plan->{$col};
        }
        $rt = $this->roleTypeById((int) $plan->role_type_id);
        $def = 'default_'.$kind.'_flow_code';

        return $rt && ! empty($rt->{$def}) ? (string) $rt->{$def} : null;
    }

    /** 门槛编码；给了主体类型时先看 threshold_by_subject（键存在且为空 = 该主体类型不挂门槛） */
    public function thresholdCode(object $plan, ?string $subjectType = null): ?string
    {
        if ($subjectType !== null && $this->thresholdSkipped($plan, $subjectType)) {
            return null;
        }
        $map = Clock::decode($plan->threshold_by_subject ?? null);
        if ($subjectType !== null && ! empty($map[$subjectType])) {
            return (string) $map[$subjectType];
        }
        if (! empty($plan->threshold_code)) {
            return (string) $plan->threshold_code;
        }
        $rt = $this->roleTypeById((int) $plan->role_type_id);

        return $rt && ! empty($rt->default_threshold_code) ? (string) $rt->default_threshold_code : null;
    }

    /** 这个主体类型在该套餐上明确不挂门槛（如推广渠道对自然人：TH_CHANNEL 是企业指标，自然人只看实名，而实名已是主体资格前置） */
    public function thresholdSkipped(object $plan, string $subjectType): bool
    {
        $map = Clock::decode($plan->threshold_by_subject ?? null);

        return array_key_exists($subjectType, $map) && empty($map[$subjectType]);
    }
}
