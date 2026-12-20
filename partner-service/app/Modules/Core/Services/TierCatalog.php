<?php

namespace App\Modules\Core\Services;

use App\Support\Clock;
use App\Support\PartnerException;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * 合作等级配置（product/20 §1.2、V4）：pt_tiers（门槛、默认分成比例）+ 权益表（角色 PARTNER 下对应等级套餐的 pt_plan_entitlements）。
 * 每次修改 version + 1 并写 pt_tier_versions 快照（tierAt 按时间取当时的比例；已计提的佣金由 N2 自己快照，不受改动影响）。
 */
class TierCatalog
{
    public const ROLE = 'PARTNER';

    /** 权益表里平台可改的键（等级页只展示 / 修改这些，其他 p_* 键仍可在通用套餐配置里改） */
    public const EDITABLE_KEYS = [
        'p_directory_listed', 'p_directory_pin_weight', 'p_homepage_cases',
        'p_concurrent_delegations', 'p_delegation_staff', 'p_delegation_max_days', 'p_sandbox_systems', 'p_demo_tenants',
        'p_pool_monthly_claims', 'p_search_daily', 'p_outreach_daily', 'p_temp_chats', 'p_collab_mails_monthly',
        'p_market_listings', 'p_market_bundles', 'p_market_joint_bundles', 'p_support_level',
    ];

    /** 权益分组（前端分块展示） */
    public const GROUPS = [
        'delegation' => ['委托搭建', ['p_concurrent_delegations', 'p_delegation_staff', 'p_delegation_max_days']],
        'sandbox' => ['沙箱与演示', ['p_sandbox_systems', 'p_demo_tenants']],
        'directory' => ['名录与主页', ['p_directory_listed', 'p_directory_pin_weight', 'p_homepage_cases']],
        'leads' => ['线索与拓客', ['p_pool_monthly_claims', 'p_search_daily', 'p_outreach_daily', 'p_temp_chats', 'p_collab_mails_monthly']],
        'market' => ['应用上架', ['p_market_listings', 'p_market_bundles', 'p_market_joint_bundles']],
        'support' => ['平台支持', ['p_support_level']],
    ];

    /** @return list<object> 按 rank 升序 */
    public function rows(): array
    {
        return DB::table('pt_tiers')->orderBy('rank')->get()->all();
    }

    public function row(string $code): ?object
    {
        return DB::table('pt_tiers')->where('code', $code)->first();
    }

    public function require(string $code): object
    {
        return $this->row($code) ?? throw PartnerException::validation(['tier_code' => ['没有这个合作等级：'.$code]]);
    }

    public function lowest(): ?object
    {
        return DB::table('pt_tiers')->orderBy('rank')->first();
    }

    /** 有效客户数 $clients 能达到的最高等级 */
    public function forClients(int $clients): ?object
    {
        return DB::table('pt_tiers')->where('min_effective_clients', '<=', max(0, $clients))->orderByDesc('rank')->first() ?? $this->lowest();
    }

    public function next(object $tier): ?object
    {
        return DB::table('pt_tiers')->where('rank', '>', (int) $tier->rank)->orderBy('rank')->first();
    }

    public function byPlanCode(string $planCode): ?object
    {
        return DB::table('pt_tiers')->where('plan_code', $planCode)->first();
    }

    /** 等级对应的权益套餐（最新版本） */
    public function plan(object $tier): ?object
    {
        $rt = DB::table('pt_role_types')->where('code', self::ROLE)->value('id');

        return $rt === null ? null : DB::table('pt_plans')->where('role_type_id', $rt)->where('code', $tier->plan_code)->where('is_latest', true)->first();
    }

    /** @return array<string, int|string> key => 值（ENUM 为字符串） */
    public function entitlements(object $tier): array
    {
        $plan = $this->plan($tier);
        if ($plan === null) {
            return [];
        }

        return DB::table('pt_plan_entitlements')->where('plan_id', $plan->id)->where('source', 'PARTNER')->orderBy('key')->get()
            ->mapWithKeys(fn ($e) => [(string) $e->key => $e->value_str !== null ? (string) $e->value_str : (int) $e->value])->all();
    }

    /** @return array<string, mixed> 对外形状 */
    public function shape(object $tier, bool $withEntitlements = true): array
    {
        $out = [
            'code' => (string) $tier->code, 'name' => (string) $tier->name, 'rank' => (int) $tier->rank, 'plan_code' => (string) $tier->plan_code,
            'min_effective_clients' => (int) $tier->min_effective_clients,
            'first_rate_bp' => (int) $tier->first_rate_bp, 'renew_rate_bp' => (int) $tier->renew_rate_bp, 'app_rate_bp' => (int) $tier->app_rate_bp,
            'description' => $tier->description, 'version' => (int) $tier->version, 'updated_at' => $tier->updated_at,
        ];
        if ($withEntitlements) {
            $out['entitlements'] = $this->entitlements($tier);
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function all(bool $withEntitlements = true): array
    {
        return array_map(fn ($t) => $this->shape($t, $withEntitlements), $this->rows());
    }

    /**
     * 某时刻生效的配置版本（快照）；没有快照时退回当前行。
     *
     * @return array<string, mixed>
     */
    public function versionAt(string $code, CarbonInterface $at): array
    {
        $v = DB::table('pt_tier_versions')->where('tier_code', $code)->where('effective_from', '<=', $at->format('Y-m-d H:i:s'))
            ->orderByDesc('effective_from')->orderByDesc('version')->first();
        if ($v !== null) {
            return Clock::decode($v->snapshot) + ['version' => (int) $v->version];
        }
        $row = $this->row($code);

        return $row === null ? [] : $this->shape($row, false);
    }

    /**
     * 校验一次修改（只校验，不落库）。$changes 可含 name / description / min_effective_clients / first_rate_bp / renew_rate_bp / app_rate_bp / entitlements{key:值}。
     *
     * @return array{changes: array<string, mixed>, rates_changed: bool}
     */
    public function validateChanges(string $code, array $changes): array
    {
        $tier = $this->require($code);
        $errors = [];
        $clean = [];
        foreach (['name' => 32, 'description' => 500] as $f => $max) {
            if (array_key_exists($f, $changes)) {
                $v = trim((string) $changes[$f]);
                if ($f === 'name' && $v === '') {
                    $errors[$f][] = '名称不能为空';
                }
                $clean[$f] = mb_substr($v, 0, $max);
            }
        }
        if (array_key_exists('min_effective_clients', $changes)) {
            $v = (int) $changes['min_effective_clients'];
            $prev = DB::table('pt_tiers')->where('rank', '<', (int) $tier->rank)->orderByDesc('rank')->first();
            $next = DB::table('pt_tiers')->where('rank', '>', (int) $tier->rank)->orderBy('rank')->first();
            if ($prev === null && $v !== 0) {
                $errors['min_effective_clients'][] = '最低等级的门槛固定为 0（申请通过即可）';
            } elseif ($v < 0 || $v > 1000000) {
                $errors['min_effective_clients'][] = '门槛要在 0–1000000 之间';
            } elseif (($prev !== null && $v <= (int) $prev->min_effective_clients) || ($next !== null && $v >= (int) $next->min_effective_clients)) {
                $errors['min_effective_clients'][] = '门槛要比下一级低、比上一级高';
            }
            $clean['min_effective_clients'] = $v;
        }
        $ratesChanged = false;
        foreach (['first_rate_bp', 'renew_rate_bp', 'app_rate_bp'] as $f) {
            if (array_key_exists($f, $changes)) {
                $v = (int) $changes[$f];
                if ($v < 0 || $v > 10000) {
                    $errors[$f][] = '比例要在 0–10000（万分比）之间';
                }
                $clean[$f] = $v;
                $ratesChanged = $ratesChanged || $v !== (int) $tier->{$f};
            }
        }
        if (array_key_exists('entitlements', $changes)) {
            $keys = DB::table('pt_entitlement_keys')->get()->keyBy('key');
            $ents = [];
            foreach ((array) $changes['entitlements'] as $k => $v) {
                $k = (string) $k;
                $def = $keys[$k] ?? null;
                if ($def === null || ! in_array($k, self::EDITABLE_KEYS, true)) {
                    $errors['entitlements.'.$k][] = '不能在等级页修改这个权益';

                    continue;
                }
                if ($def->type === 'ENUM') {
                    $opts = Clock::decode($def->enum_options);
                    if (! in_array((string) $v, $opts, true)) {
                        $errors['entitlements.'.$k][] = '只能是 '.implode(' / ', $opts);
                    }
                    $ents[$k] = (string) $v;
                } else {
                    if (! is_numeric($v) || (int) $v < -1 || (int) $v > 1000000 || ($def->type === 'BOOL' && ! in_array((int) $v, [0, 1], true))) {
                        $errors['entitlements.'.$k][] = $def->type === 'BOOL' ? '只能是 0 或 1' : '要是 -1（不限）到 1000000 的整数';
                    }
                    $ents[$k] = (int) $v;
                }
            }
            $clean['entitlements'] = $ents;
        }
        if ($errors !== []) {
            throw PartnerException::validation($errors);
        }

        return ['changes' => $clean, 'rates_changed' => $ratesChanged];
    }

    /** 落库一次修改：pt_tiers + 权益表就地更新（对现有伙伴立即生效），version + 1 并写快照。@return array<string, mixed> 新形状 */
    public function apply(string $code, array $changes, int $actorId, ?int $requestId = null, ?string $reason = null): array
    {
        $clean = $this->validateChanges($code, $changes)['changes'];

        return DB::transaction(function () use ($code, $clean, $actorId, $requestId, $reason) {
            $tier = DB::table('pt_tiers')->where('code', $code)->lockForUpdate()->first();
            $cols = array_intersect_key($clean, array_flip(['name', 'description', 'min_effective_clients', 'first_rate_bp', 'renew_rate_bp', 'app_rate_bp']));
            $version = (int) $tier->version + 1;
            DB::table('pt_tiers')->where('code', $code)->update($cols + ['version' => $version, 'updated_at' => now()]);
            if (! empty($clean['entitlements'])) {
                $plan = $this->plan($tier);
                if ($plan === null) {
                    throw PartnerException::validation(['tier_code' => ['等级「'.$tier->name.'」没有对应的权益套餐 '.$tier->plan_code]]);
                }
                $types = DB::table('pt_entitlement_keys')->pluck('type', 'key');
                foreach ($clean['entitlements'] as $k => $v) {
                    $enum = ($types[$k] ?? null) === 'ENUM';
                    DB::table('pt_plan_entitlements')->updateOrInsert(['plan_id' => $plan->id, 'key' => $k],
                        ['source' => 'PARTNER', 'value' => $enum ? 0 : (int) $v, 'value_str' => $enum ? (string) $v : null, 'combine_mode' => null]);
                }
            }
            if (array_key_exists('name', $cols)) {
                $plan = $this->plan($tier);
                if ($plan !== null) {
                    DB::table('pt_plans')->where('id', $plan->id)->update(['name' => $cols['name'], 'updated_at' => now()]);
                }
            }
            $fresh = $this->shape(DB::table('pt_tiers')->where('code', $code)->first());
            DB::table('pt_tier_versions')->insert(['tier_code' => $code, 'version' => $version, 'snapshot' => json_encode(array_diff_key($fresh, ['updated_at' => 1]), JSON_UNESCAPED_UNICODE),
                'effective_from' => now(), 'changed_by' => $actorId, 'admin_request_id' => $requestId, 'reason' => $reason !== null ? mb_substr($reason, 0, 500) : null, 'created_at' => now()]);

            return $fresh;
        });
    }

    /** @return list<array<string, mixed>> */
    public function versions(?string $code = null, int $limit = 100): array
    {
        return DB::table('pt_tier_versions')->when($code !== null, fn ($q) => $q->where('tier_code', $code))->orderByDesc('id')->limit($limit)->get()
            ->map(fn ($v) => ['tier_code' => (string) $v->tier_code, 'version' => (int) $v->version, 'snapshot' => Clock::decode($v->snapshot),
                'effective_from' => $v->effective_from, 'changed_by' => (int) $v->changed_by, 'admin_request_id' => $v->admin_request_id !== null ? (int) $v->admin_request_id : null,
                'reason' => $v->reason])->all();
    }

    /** 权益字典（等级页的列定义） @return list<array<string, mixed>> */
    public function entitlementDefs(): array
    {
        $keys = DB::table('pt_entitlement_keys')->whereIn('key', self::EDITABLE_KEYS)->get()->keyBy('key');
        $out = [];
        foreach (self::GROUPS as $g => [$gname, $list]) {
            foreach ($list as $k) {
                if (! isset($keys[$k])) {
                    continue;
                }
                $d = $keys[$k];
                $out[] = ['key' => $k, 'name' => (string) $d->name, 'type' => (string) $d->type, 'unit' => $d->unit, 'group' => $g, 'group_name' => $gname,
                    'enum_options' => $d->enum_options !== null ? Clock::decode($d->enum_options) : null];
            }
        }

        return $out;
    }
}
