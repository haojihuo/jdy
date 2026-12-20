<?php

namespace App\Modules\Core\Http\Controllers\Admin;

use App\Modules\Core\Http\Controllers\CoreController;
use App\Modules\Core\Services\DualReview;
use App\Modules\Core\Services\PlanCatalog;
use App\Modules\Core\Services\Rules;
use App\Support\Api;
use App\Support\AuditLogger;
use App\Support\Clock;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 平台端配置（/api/v1/partner/admin/*，X-Platform-Admin）：能力字典 / 权益字典（只读）、角色类型、伙伴套餐、礼包、通知模板。
 * 规则（P1 §6.5）：
 *   - 角色类型改能力集 → 版本 +1（草稿），发布时：只增能力 → 存量身份立即切到新版本；有减少 → 存量续费时才切，
 *     勾 force（合规强制）→ 走双人审核后立即切；
 *   - 已发布的套餐改动 → 生成新版本（旧版本保留给存量身份，续费时切到新版本）；
 *   - 被引用过的只能下线，不能删除（这里没有删除接口）。
 * 所有写操作记 pt_audit_logs。
 */
class CatalogAdminController extends CoreController
{
    public function __construct(private readonly AuditLogger $audit, private readonly PlanCatalog $plans, private readonly DualReview $review) {}

    public function capabilities(): JsonResponse
    {
        // 注意 `数组 + 数组` 是左边优先：原来 `(array)$c + [解码值]` 下发的仍是 JSON 字符串（R3 P1-2）。这里一律用解码值覆盖。
        return Api::ok(['items' => DB::table('pt_capabilities')->orderBy('sort')->get()->map(fn ($c) => self::shapeCapability($c))]);
    }

    /**
     * 能力行 → 前端形状。种子里 system_requires 是对象 {any_of:[能力], certified_company:bool, wallet:钱包类型}，
     * 前端角色编辑器要的是「全部都要」和「至少其一」两个能力列表，另外两项是运行时硬约束（企业认证、钱包），单独给出。
     * 兼容：老数据也可能直接存成能力数组（= 全部都要）。
     */
    public static function shapeCapability(object $c): array
    {
        $req = Clock::decode($c->system_requires ?? null);
        $isList = array_is_list($req);
        $all = $isList ? $req : (array) ($req['all_of'] ?? []);

        return array_merge((array) $c, [
            'params_schema' => Clock::decode($c->params_schema ?? null),
            'system_requires' => array_values(array_filter($all, 'is_string')),
            'requires_any' => $isList ? [] : array_values(array_filter((array) ($req['any_of'] ?? []), 'is_string')),
            'requires_certified_company' => ! $isList && ! empty($req['certified_company']),
            'requires_wallet' => $isList ? null : ($req['wallet'] ?? null),
            'system_requires_raw' => $req ?: null,
            'natural_person_allowed' => (bool) ($c->natural_person_allowed ?? false),
            'enabled' => (bool) ($c->enabled ?? true),
        ]);
    }

    public function entitlementKeys(): JsonResponse
    {
        return Api::ok(['items' => DB::table('pt_entitlement_keys')->orderBy('sort')->get()->map(fn ($k) => array_merge((array) $k, ['required_caps' => Clock::decode($k->required_caps), 'enum_options' => Clock::decode($k->enum_options)]))]);
    }

    // ---------------------------------------------------------------- 角色类型

    public function roleTypes(): JsonResponse
    {
        $rows = DB::table('pt_role_types')->orderBy('sort')->orderBy('id')->get()->map(fn ($r) => $this->shapeRoleType($r));

        return Api::ok(['items' => $rows]);
    }

    public function roleType(int $id): JsonResponse
    {
        $r = DB::table('pt_role_types')->where('id', $id)->first() ?? throw PartnerException::notFound('角色类型不存在');

        return Api::ok($this->shapeRoleType($r) + [
            'live_memberships' => DB::table('pt_memberships')->where('role_type_id', $id)->whereNotNull('live_key')->count(),
        ]);
    }

    public function createRoleType(Request $request): JsonResponse
    {
        $data = $this->validateRoleType($request, true);
        if (DB::table('pt_role_types')->where('code', $data['code'])->exists()) {
            throw PartnerException::duplicate('角色类型编码已存在');
        }
        $id = DB::transaction(function () use ($data) {
            $id = DB::table('pt_role_types')->insertGetId($this->roleTypeRow($data) + ['code' => $data['code'], 'status' => 'DRAFT', 'version' => 1, 'published_version' => 0, 'created_at' => now(), 'updated_at' => now()]);
            $this->writeCaps($id, 1, $data['capabilities']);

            return $id;
        });
        $this->audit->log($request, 'role_type.create', 'role_type', $id, null, $data);

        return Api::ok($this->shapeRoleType(DB::table('pt_role_types')->where('id', $id)->first()), 'ok', 201);
    }

    public function updateRoleType(Request $request, int $id): JsonResponse
    {
        $r = DB::table('pt_role_types')->where('id', $id)->first() ?? throw PartnerException::notFound('角色类型不存在');
        $data = $this->validateRoleType($request, false);
        $before = $this->shapeRoleType($r);
        DB::transaction(function () use ($r, $id, $data) {
            DB::table('pt_role_types')->where('id', $id)->update($this->roleTypeRow($data, $r) + ['updated_at' => now()]);
            if (array_key_exists('capabilities', $data)) {
                $version = (int) $r->version;
                if ((int) $r->published_version >= $version) {
                    $version++; // 当前版本已发布：能力集改动进新草稿版本
                    DB::table('pt_role_types')->where('id', $id)->update(['version' => $version]);
                }
                $this->writeCaps($id, $version, $data['capabilities']);
            }
        });
        $after = $this->shapeRoleType(DB::table('pt_role_types')->where('id', $id)->first());
        $this->audit->log($request, 'role_type.update', 'role_type', $id, $before, $after);

        return Api::ok($after);
    }

    /** 发布：body.force=true 表示减少的能力立即对存量生效（合规强制），走双人审核 */
    public function publishRoleType(Request $request, int $id): JsonResponse
    {
        $r = DB::table('pt_role_types')->where('id', $id)->first() ?? throw PartnerException::notFound('角色类型不存在');
        // J 前端传 removal_mode=IMMEDIATE 等同 force=true
        if ($request->boolean('force') || $request->input('removal_mode') === 'IMMEDIATE') {
            $reqId = $this->review->request($request, 'ROLE_FORCE_CAPS', 'role_type', (string) $id, ['role_type_id' => $id], (string) $request->input('reason', ''));

            return Api::ok(['admin_request_id' => $reqId, 'status' => 'PENDING_REVIEW', 'review' => DualReview::shape($reqId)], 'ok', 202);
        }
        $result = self::publish($id, false);
        $this->audit->log($request, 'role_type.publish', 'role_type', $id, ['status' => $r->status, 'published_version' => $r->published_version], $result);

        return Api::ok($result);
    }

    /** 发布影响预估：草稿版本相对已发布版本增减的能力，以及受影响的存量身份数 */
    public function publishImpact(int $id): JsonResponse
    {
        $r = DB::table('pt_role_types')->where('id', $id)->first() ?? throw PartnerException::notFound('角色类型不存在');
        $new = DB::table('pt_role_type_capabilities')->where('role_type_id', $id)->where('version', $r->version)->pluck('capability_code')->all();
        $old = (int) $r->published_version > 0 ? DB::table('pt_role_type_capabilities')->where('role_type_id', $id)->where('version', $r->published_version)->pluck('capability_code')->all() : [];

        return Api::ok([
            'version' => (int) $r->version, 'published_version' => (int) $r->published_version,
            'added' => array_values(array_diff($new, $old)), 'removed' => array_values(array_diff($old, $new)),
            'affected_memberships' => DB::table('pt_memberships')->where('role_type_id', $id)->whereNotNull('live_key')->count(),
        ]);
    }

    /** 发布执行（也是 ROLE_FORCE_CAPS 双人审核的执行器）@return array<string, mixed> */
    public static function publish(int $id, bool $force): array
    {
        return DB::transaction(function () use ($id, $force) {
            $r = DB::table('pt_role_types')->where('id', $id)->lockForUpdate()->first();
            $new = (int) $r->version;
            $old = (int) $r->published_version;
            $newCaps = DB::table('pt_role_type_capabilities')->where('role_type_id', $id)->where('version', $new)->pluck('capability_code')->all();
            if ($newCaps === []) {
                throw PartnerException::validation(['capabilities' => ['至少要勾选一项能力']]);
            }
            $oldCaps = $old > 0 ? DB::table('pt_role_type_capabilities')->where('role_type_id', $id)->where('version', $old)->pluck('capability_code')->all() : [];
            $removed = array_values(array_diff($oldCaps, $newCaps));
            DB::table('pt_role_types')->where('id', $id)->update(['status' => 'PUBLISHED', 'published_version' => $new, 'updated_at' => now()]);
            $moved = 0;
            if ($new !== $old && ($removed === [] || $force)) {
                $moved = DB::table('pt_memberships')->where('role_type_id', $id)->whereNotNull('live_key')->where('role_type_version', '<', $new)->update(['role_type_version' => $new, 'updated_at' => now()]);
                if ($moved > 0) {
                    \App\Modules\Core\Events\PartnerEvents::emit('membership.capabilities_changed', ['role_type_id' => $id, 'role_type_code' => $r->code, 'version' => $new, 'removed' => $removed, 'added' => array_values(array_diff($newCaps, $oldCaps))], 'membership.capabilities_changed:'.$id.':'.$new);
                }
            }

            return ['version' => $new, 'removed' => $removed, 'memberships_moved' => $moved, 'deferred_to_renewal' => $removed !== [] && ! $force];
        });
    }

    public function offlineRoleType(Request $request, int $id): JsonResponse
    {
        $r = DB::table('pt_role_types')->where('id', $id)->first() ?? throw PartnerException::notFound('角色类型不存在');
        DB::table('pt_role_types')->where('id', $id)->update(['status' => 'OFFLINE', 'updated_at' => now()]);
        $this->audit->log($request, 'role_type.offline', 'role_type', $id, ['status' => $r->status], ['status' => 'OFFLINE'], reason: (string) $request->input('reason', ''));

        return Api::ok(null);
    }

    public function relations(Request $request, int $id): JsonResponse
    {
        DB::table('pt_role_types')->where('id', $id)->exists() || throw PartnerException::notFound('角色类型不存在');
        $data = $request->validate(['items' => 'present|array', 'items.*.other_role_type_id' => 'required|integer|min:1', 'items.*.relation' => 'required|string|in:EXCLUSIVE,REQUIRES,UPGRADE_FROM']);
        $before = DB::table('pt_role_type_relations')->where('role_type_id', $id)->get();
        DB::transaction(function () use ($id, $data) {
            DB::table('pt_role_type_relations')->where('role_type_id', $id)->delete();
            foreach ($data['items'] as $it) {
                if ((int) $it['other_role_type_id'] === $id) {
                    throw PartnerException::validation(['items' => ['不能和自己建立关系']]);
                }
                DB::table('pt_role_type_relations')->insertOrIgnore(['role_type_id' => $id, 'other_role_type_id' => (int) $it['other_role_type_id'], 'relation' => $it['relation'], 'created_at' => now(), 'updated_at' => now()]);
            }
        });
        $this->audit->log($request, 'role_type.relations', 'role_type', $id, $before, $data['items']);

        return Api::ok(['items' => DB::table('pt_role_type_relations')->where('role_type_id', $id)->get()]);
    }

    // ---------------------------------------------------------------- 套餐

    public function plansIndex(Request $request): JsonResponse
    {
        $q = DB::table('pt_plans')->orderBy('role_type_id')->orderBy('tier_rank')->orderBy('version');
        if (! $request->boolean('all_versions')) {
            $q->where('is_latest', true);
        }
        if ($request->filled('role_type_id')) {
            $q->where('role_type_id', (int) $request->query('role_type_id'));
        }

        return Api::ok(['items' => $q->get()->map(fn ($p) => $this->shapePlan($p))]);
    }

    public function plan(int $id): JsonResponse
    {
        $p = DB::table('pt_plans')->where('id', $id)->first() ?? throw PartnerException::notFound('套餐不存在');

        return Api::ok($this->shapePlan($p) + ['live_memberships' => DB::table('pt_memberships')->where('plan_id', $id)->whereNotNull('live_key')->count()]);
    }

    public function createPlan(Request $request): JsonResponse
    {
        $data = $this->validatePlan($request, true);
        if (DB::table('pt_plans')->where('role_type_id', $data['role_type_id'])->where('code', $data['code'])->exists() || DB::table('pt_plans')->where('code', $data['code'])->exists()) {
            throw PartnerException::duplicate('套餐编码已存在');
        }
        $id = DB::transaction(fn () => $this->insertPlanVersion($data, 1, 'DRAFT'));
        $this->audit->log($request, 'plan.create', 'plan', $id, null, $data);

        return Api::ok($this->shapePlan(DB::table('pt_plans')->where('id', $id)->first()), 'ok', 201);
    }

    /** 草稿直接改；已发布 → 生成新版本（新版本直接生效：新申请与续费用它，存量当期不变） */
    public function updatePlan(Request $request, int $id): JsonResponse
    {
        $p = DB::table('pt_plans')->where('id', $id)->first() ?? throw PartnerException::notFound('套餐不存在');
        if (! $p->is_latest) {
            throw PartnerException::stateConflict('OLD_VERSION', [], '只能改最新版本');
        }
        $data = $this->validatePlan($request, false) + ['role_type_id' => (int) $p->role_type_id, 'code' => $p->code];
        $merged = array_merge($this->shapePlan($p), $data);
        $before = $this->shapePlan($p);
        $newId = DB::transaction(function () use ($p, $id, $merged) {
            if ($p->status === 'DRAFT') {
                DB::table('pt_plans')->where('id', $id)->update($this->planRow($merged) + ['updated_at' => now()]);
                $this->writePlanChildren($id, $merged);

                return $id;
            }
            DB::table('pt_plans')->where('code', $p->code)->update(['is_latest' => false]);

            return $this->insertPlanVersion($merged, (int) $p->version + 1, (string) $p->status);
        });
        $after = $this->shapePlan(DB::table('pt_plans')->where('id', $newId)->first());
        $this->audit->log($request, 'plan.update', 'plan', $newId, $before, $after);

        return Api::ok($after);
    }

    public function publishPlan(Request $request, int $id): JsonResponse
    {
        $p = DB::table('pt_plans')->where('id', $id)->first() ?? throw PartnerException::notFound('套餐不存在');
        $rt = DB::table('pt_role_types')->where('id', $p->role_type_id)->first();
        if ($rt === null || $rt->status === 'DRAFT') {
            throw PartnerException::stateConflict((string) ($rt->status ?? 'NONE'), ['PUBLISHED'], '先发布角色类型');
        }
        DB::table('pt_plans')->where('id', $id)->update(['status' => 'PUBLISHED', 'updated_at' => now()]);
        $this->audit->log($request, 'plan.publish', 'plan', $id, ['status' => $p->status], ['status' => 'PUBLISHED']);

        return Api::ok(null);
    }

    public function offlinePlan(Request $request, int $id): JsonResponse
    {
        $p = DB::table('pt_plans')->where('id', $id)->first() ?? throw PartnerException::notFound('套餐不存在');
        $successor = $request->input('successor_plan_code');
        DB::table('pt_plans')->where('code', $p->code)->where('is_latest', true)->update(['status' => 'OFFLINE', 'successor_plan_code' => $successor, 'updated_at' => now()]);
        $this->audit->log($request, 'plan.offline', 'plan', $id, ['status' => $p->status], ['status' => 'OFFLINE', 'successor_plan_code' => $successor], reason: (string) $request->input('reason', ''));

        return Api::ok(null);
    }

    // ---------------------------------------------------------------- 礼包

    public function giftBundles(): JsonResponse
    {
        $rows = DB::table('pt_gift_bundles')->orderBy('id')->get()->map(fn ($b) => (array) $b + ['items' => DB::table('pt_gift_bundle_items')->where('bundle_id', $b->id)->orderBy('id')->get()]);

        return Api::ok(['items' => $rows]);
    }

    public function saveGiftBundle(Request $request, ?int $id = null): JsonResponse
    {
        $data = $request->validate([
            'code' => ($id === null ? 'required' : 'nullable').'|string|max:32',
            'name' => 'required|string|max:64',
            'items' => 'present|array',
            'items.*.item_code' => 'required|string|max:32',
            'items.*.item_type' => 'required|string|in:METER_PACK,GIFT_CASH,TYPED_WALLET_GIFT,EDITION_MONTHS',
            'items.*.meter_key' => 'nullable|string|max:48',
            'items.*.edition_code' => 'nullable|string|max:24',
            'items.*.wallet_code' => 'nullable|string|max:24',
            'items.*.amount' => 'required|integer|min:1',
            'items.*.validity_days' => 'nullable|integer|min:1|max:3650',
            'items.*.release_timing' => 'nullable|string|in:ON_ACTIVATE,AFTER_DAYS,ON_FIRST_RENEW',
            'items.*.release_after_days' => 'nullable|integer|min:1|max:3650',
            'items.*.clawback' => 'nullable|string|in:UNUSED,NONE',
        ]);
        foreach ($data['items'] as $it) {
            $need = ['METER_PACK' => 'meter_key', 'EDITION_MONTHS' => 'edition_code', 'TYPED_WALLET_GIFT' => 'wallet_code'][$it['item_type']] ?? null;
            if ($need !== null && empty($it[$need])) {
                throw PartnerException::validation(['items' => [$it['item_code'].' 缺少 '.$need]]);
            }
        }
        $before = $id ? DB::table('pt_gift_bundle_items')->where('bundle_id', $id)->get() : null;
        $id = DB::transaction(function () use ($id, $data) {
            if ($id === null) {
                if (DB::table('pt_gift_bundles')->where('code', $data['code'])->exists()) {
                    throw PartnerException::duplicate('礼包编码已存在');
                }
                $id = DB::table('pt_gift_bundles')->insertGetId(['code' => $data['code'], 'name' => $data['name'], 'created_at' => now(), 'updated_at' => now()]);
            } else {
                DB::table('pt_gift_bundles')->where('id', $id)->exists() || throw PartnerException::notFound('礼包不存在');
                DB::table('pt_gift_bundles')->where('id', $id)->update(['name' => $data['name'], 'updated_at' => now()]);
                DB::table('pt_gift_bundle_items')->where('bundle_id', $id)->delete();
            }
            foreach ($data['items'] as $it) {
                DB::table('pt_gift_bundle_items')->insert(['bundle_id' => $id, 'item_code' => $it['item_code'], 'item_type' => $it['item_type'], 'meter_key' => $it['meter_key'] ?? null, 'edition_code' => $it['edition_code'] ?? null, 'wallet_code' => $it['wallet_code'] ?? null, 'amount' => (int) $it['amount'], 'validity_days' => $it['validity_days'] ?? null, 'release_timing' => $it['release_timing'] ?? 'ON_ACTIVATE', 'release_after_days' => $it['release_after_days'] ?? null, 'clawback' => $it['clawback'] ?? 'UNUSED']);
            }

            return $id;
        });
        $this->audit->log($request, 'gift_bundle.save', 'gift_bundle', $id, $before, $data);

        return Api::ok(['id' => $id]);
    }

    // ---------------------------------------------------------------- 通知模板

    public function notifyTemplates(): JsonResponse
    {
        return Api::ok(['items' => DB::table('pt_notify_templates')->orderBy('event')->get()]);
    }

    /** 平台可改文案、开关和默认通道，不能改变量（变量由代码给） */
    public function updateNotifyTemplate(Request $request, string $event): JsonResponse
    {
        $row = DB::table('pt_notify_templates')->where('event', $event)->first() ?? throw PartnerException::notFound('模板不存在');
        $data = $request->validate(['title' => 'sometimes|string|max:255', 'content' => 'sometimes|nullable|string|max:2000', 'enabled' => 'sometimes|boolean', 'sms_template' => 'sometimes|nullable|string|max:64']);
        DB::table('pt_notify_templates')->where('event', $event)->update($data + ['updated_at' => now()]);
        $this->audit->log($request, 'notify_template.update', 'notify_template', $event, (array) $row, $data);

        return Api::ok(DB::table('pt_notify_templates')->where('event', $event)->first());
    }

    // ---------------------------------------------------------------- 内部

    private function validateRoleType(Request $request, bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';
        $data = $request->validate([
            'code' => ($create ? 'required' : 'prohibited').'|string|max:32|regex:/^[A-Z][A-Z0-9_]*$/',
            'name' => $req.'|string|max:64',
            'icon' => 'sometimes|nullable|string|max:64',
            'description' => 'sometimes|nullable|string|max:1000',
            'subject_types' => $req.'|array|min:1',
            'subject_types.*' => 'string|in:'.implode(',', Rules::SUBJECT_TYPES),
            'qualifications' => 'sometimes|nullable|array',
            'self_apply' => 'sometimes|boolean',
            'sort' => 'sometimes|integer|min:0|max:9999',
            'default_threshold_code' => 'sometimes|nullable|string|max:48',
            'default_onboarding_flow_code' => 'sometimes|nullable|string|max:48',
            'default_renew_flow_code' => 'sometimes|nullable|string|max:48',
            'default_upgrade_flow_code' => 'sometimes|nullable|string|max:48',
            'default_exit_flow_code' => 'sometimes|nullable|string|max:48',
            'capabilities' => $req.'|array',
            'capabilities.*.code' => 'required|string|max:48',
            'capabilities.*.params' => 'nullable|array',
        ]);
        if (isset($data['capabilities'])) {
            $this->checkCapabilities($data['capabilities'], $data['subject_types'] ?? null);
        }

        return $data;
    }

    /** 能力必须存在、已启用；CAP_CONSOLE 必选；系统前置（system_requires.any_of）要满足；自然人主体能力约束见 Rules（运行时过滤） */
    private function checkCapabilities(array $caps, ?array $subjectTypes): void
    {
        $codes = array_values(array_unique(array_map(fn ($c) => (string) $c['code'], $caps)));
        $defs = DB::table('pt_capabilities')->whereIn('code', $codes)->get()->keyBy('code');
        $errors = [];
        foreach ($codes as $c) {
            $d = $defs[$c] ?? null;
            if ($d === null) {
                $errors[] = '没有这项能力：'.$c;

                continue;
            }
            if (! $d->enabled) {
                $errors[] = '「'.$d->name.'」暂不可选';
            }
            $req = Clock::decode($d->system_requires);
            if (! empty($req['any_of']) && array_intersect($req['any_of'], $codes) === []) {
                $errors[] = '「'.$d->name.'」需要先勾选：'.implode(' / ', $req['any_of']);
            }
        }
        if (! in_array('CAP_CONSOLE', $codes, true)) {
            $errors[] = '「进入伙伴控台」所有角色都必须勾选';
        }
        if ($errors !== []) {
            throw PartnerException::validation(['capabilities' => $errors]);
        }
    }

    private function roleTypeRow(array $d, ?object $cur = null): array
    {
        $row = [];
        foreach (['name', 'icon', 'description', 'self_apply', 'sort', 'default_threshold_code', 'default_onboarding_flow_code', 'default_renew_flow_code', 'default_upgrade_flow_code', 'default_exit_flow_code'] as $k) {
            if (array_key_exists($k, $d)) {
                $row[$k] = $d[$k];
            }
        }
        if (array_key_exists('subject_types', $d)) {
            $row['subject_types'] = json_encode(array_values($d['subject_types']));
        } elseif ($cur === null) {
            $row['subject_types'] = json_encode(['ENTERPRISE']);
        }
        if (array_key_exists('qualifications', $d)) {
            $row['qualifications'] = json_encode($d['qualifications'], JSON_UNESCAPED_UNICODE);
        }

        return $row;
    }

    private function writeCaps(int $roleTypeId, int $version, array $caps): void
    {
        DB::table('pt_role_type_capabilities')->where('role_type_id', $roleTypeId)->where('version', $version)->delete();
        foreach ($caps as $c) {
            DB::table('pt_role_type_capabilities')->insertOrIgnore(['role_type_id' => $roleTypeId, 'version' => $version, 'capability_code' => $c['code'], 'params' => isset($c['params']) ? json_encode($c['params'], JSON_UNESCAPED_UNICODE) : null]);
        }
    }

    private function shapeRoleType(object $r): array
    {
        $caps = fn (int $v) => DB::table('pt_role_type_capabilities')->where('role_type_id', $r->id)->where('version', $v)->get(['capability_code', 'params'])
            ->map(fn ($c) => ['code' => $c->capability_code, 'params' => Clock::decode($c->params)])->all();

        // 解码字段用 array_merge 放在右边覆盖（`+` 左边优先，见 capabilities 的说明）；原始列 subject_types / qualifications 保持字符串不动，前端读 *_list / *_map
        return array_merge((array) $r, [
            'subject_types_list' => Clock::decode($r->subject_types),
            'qualifications_map' => Clock::decode($r->qualifications),
            'capabilities' => $caps((int) $r->version),
            'published_capabilities' => (int) $r->published_version > 0 ? $caps((int) $r->published_version) : [],
            'relations' => DB::table('pt_role_type_relations')->where('role_type_id', $r->id)->get(['other_role_type_id', 'relation']),
        ]);
    }

    private function validatePlan(Request $request, bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';
        // J 前端的字段别名：threshold_set_code → threshold_code；flows{onboarding|renew|upgrade|exit} → *_flow_code
        if ($request->has('threshold_set_code') && ! $request->has('threshold_code')) {
            $request->merge(['threshold_code' => $request->input('threshold_set_code')]);
        }
        foreach ((array) $request->input('flows', []) as $purpose => $code) {
            if (in_array($purpose, ['onboarding', 'renew', 'upgrade', 'exit'], true) && ! $request->has($purpose.'_flow_code')) {
                $request->merge([$purpose.'_flow_code' => $code !== '' ? $code : null]);
            }
        }

        return $request->validate([
            'role_type_id' => ($create ? 'required' : 'prohibited').'|integer|exists:pt_role_types,id',
            'code' => ($create ? 'required' : 'prohibited').'|string|max:32|regex:/^[A-Z][A-Z0-9_]*$/',
            'name' => $req.'|string|max:64',
            'tier_rank' => $req.'|integer|min:1|max:99',
            'visible' => 'sometimes|boolean',
            'applicable' => 'sometimes|boolean',
            'description' => 'sometimes|nullable|string|max:1000',
            'period_months' => 'sometimes|integer|in:12,24,36',
            'grace_days' => 'sometimes|integer|min:0|max:365',
            'suspend_days' => 'sometimes|integer|min:0|max:365',
            'deactivated_hold_days' => 'sometimes|integer|min:0|max:365',
            'deposit_wallet_code' => 'sometimes|string|max:24',
            'deposit_required_cents' => 'sometimes|integer|min:0',
            'prepay_required_cents' => 'sometimes|integer|min:0',
            'threshold_code' => 'sometimes|nullable|string|max:48',
            'threshold_by_subject' => 'sometimes|nullable|array',
            'onboarding_flow_code' => 'sometimes|nullable|string|max:48',
            'renew_flow_code' => 'sometimes|nullable|string|max:48',
            'upgrade_flow_code' => 'sometimes|nullable|string|max:48',
            'exit_flow_code' => 'sometimes|nullable|string|max:48',
            'gift_bundle_id' => 'sometimes|nullable|integer|exists:pt_gift_bundles,id',
            'exit_fee_refund' => 'sometimes|string|in:NONE,PRORATA',
            'auto_renew_default' => 'sometimes|boolean',
            'successor_plan_code' => 'sometimes|nullable|string|max:32',
            'prices' => $req.'|array|min:1',
            'prices.*.months' => 'required|integer|in:12,24,36',
            'prices.*.price_cents' => 'required|integer|min:0',
            'prices.*.first_price_cents' => 'nullable|integer|min:0',
            'entitlements' => 'sometimes|array',
            'entitlements.*.key' => 'required|string|max:48',
            'entitlements.*.source' => 'required|string|in:BILLING,PARTNER',
            'entitlements.*.value' => 'nullable|integer|min:-1',
            'entitlements.*.value_str' => 'nullable|string|max:64',
            'entitlements.*.combine_mode' => 'nullable|string|in:ADD,MAX,MIN,OVERRIDE,OR',
        ]);
    }

    private function planRow(array $d): array
    {
        $row = [];
        foreach (['name', 'tier_rank', 'visible', 'applicable', 'description', 'period_months', 'grace_days', 'suspend_days', 'deactivated_hold_days', 'deposit_wallet_code', 'deposit_required_cents', 'prepay_required_cents', 'threshold_code', 'threshold_by_subject', 'onboarding_flow_code', 'renew_flow_code', 'upgrade_flow_code', 'exit_flow_code', 'gift_bundle_id', 'exit_fee_refund', 'auto_renew_default', 'successor_plan_code'] as $k) {
            if (array_key_exists($k, $d)) {
                $row[$k] = $d[$k];
            }
        }
        if (isset($row['threshold_by_subject']) && is_array($row['threshold_by_subject'])) {
            $row['threshold_by_subject'] = json_encode($row['threshold_by_subject'], JSON_UNESCAPED_UNICODE);
        }

        return $row;
    }

    private function insertPlanVersion(array $d, int $version, string $status): int
    {
        $id = DB::table('pt_plans')->insertGetId($this->planRow($d) + ['role_type_id' => $d['role_type_id'], 'code' => $d['code'], 'version' => $version, 'is_latest' => true, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        $this->writePlanChildren($id, $d);

        return $id;
    }

    private function writePlanChildren(int $planId, array $d): void
    {
        if (isset($d['prices'])) {
            DB::table('pt_plan_prices')->where('plan_id', $planId)->delete();
            foreach ($d['prices'] as $p) {
                DB::table('pt_plan_prices')->insertOrIgnore(['plan_id' => $planId, 'months' => (int) $p['months'], 'price_cents' => (int) $p['price_cents'], 'first_price_cents' => $p['first_price_cents'] ?? null]);
            }
        }
        if (isset($d['entitlements'])) {
            $known = DB::table('pt_entitlement_keys')->pluck('type', 'key');
            DB::table('pt_plan_entitlements')->where('plan_id', $planId)->delete();
            foreach ($d['entitlements'] as $e) {
                if ($e['source'] === 'PARTNER' && ! isset($known[$e['key']])) {
                    throw PartnerException::validation(['entitlements' => ['未知的伙伴权益：'.$e['key']]]);
                }
                if ($e['source'] === 'BILLING' && str_starts_with((string) $e['key'], 'p_')) {
                    throw PartnerException::validation(['entitlements' => ['p_ 开头的是伙伴权益，source 应为 PARTNER']]);
                }
                DB::table('pt_plan_entitlements')->insertOrIgnore([
                    'plan_id' => $planId, 'key' => $e['key'], 'source' => $e['source'], 'value' => (int) ($e['value'] ?? 0), 'value_str' => $e['value_str'] ?? null,
                    'combine_mode' => $e['source'] === 'BILLING' ? ($e['combine_mode'] ?? 'ADD') : null,
                ]);
            }
        }
    }

    private function shapePlan(object $p): array
    {
        // threshold_by_subject 与原始列同名，必须右边覆盖才能下发解码值
        return array_merge((array) $p, [
            'role_type_code' => DB::table('pt_role_types')->where('id', $p->role_type_id)->value('code'),
            'prices' => $this->plans->prices((int) $p->id),
            'entitlements' => $this->plans->entitlements((int) $p->id),
            // J 前端形状
            'threshold_set_code' => $p->threshold_code,
            'threshold_by_subject' => Clock::decode($p->threshold_by_subject ?? null) ?: null,
            'flows' => ['onboarding' => $p->onboarding_flow_code, 'renew' => $p->renew_flow_code, 'upgrade' => $p->upgrade_flow_code, 'exit' => $p->exit_flow_code],
            'gift_items' => $p->gift_bundle_id ? DB::table('pt_gift_bundle_items')->where('bundle_id', $p->gift_bundle_id)->orderBy('id')->get() : [],
        ]);
    }
}
