<?php

namespace App\Modules\License\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Modules\Catalog\Services\Catalog;
use App\Modules\License\Services\AutoRenew;
use App\Modules\License\Services\Gifts;
use App\Modules\License\Services\Installations;
use App\Modules\License\Services\Licenses;
use App\Modules\License\Services\Renewals;
use App\Modules\Trade\Services\Checkout;
use App\Support\Api;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/**
 * 企业端「我的应用」（M1 §4，M3 §9.2）：只看本企业的授权；金额字段仅财务可见。
 *   安装、升级与运维：超管（安装也允许管理员，installer 预检再核「该系统可设计」）
 *   续费 / 升档 / 加席位 / 更新服务 / 试用：财务
 */
final class LicenseController extends Controller
{
    public function __construct(
        private readonly Licenses $licenses,
        private readonly Installations $installations,
        private readonly Renewals $renewals,
        private readonly Gifts $gifts,
        private readonly Catalog $catalog,
        private readonly Checkout $checkout,
    ) {}

    public function myLicenses(Request $r): JsonResponse
    {
        $cid = Ctx::companyId($r);
        $q = DB::table('lic_licenses')->where('company_id', $cid)->whereNull('parent_license_id')->orderByDesc('id');
        if ($r->filled('state')) {
            $q->whereIn('state', explode(',', (string) $r->query('state')));
        }
        $fin = Ctx::isFinance($r);

        return Api::ok(Api::page($q, $r, fn ($l) => $this->shape($l, $fin)));
    }

    public function myInstallations(Request $r): JsonResponse
    {
        $q = DB::table('lic_installations')->where('company_id', Ctx::companyId($r))->orderByDesc('id');
        $page = Api::page($q, $r, fn ($i) => ['id' => (int) $i->id, 'installation_id' => $i->installation_id, 'license_id' => (int) $i->license_id,
            'product_id' => (int) $i->product_id, 'version_id' => $i->version_id ? (int) $i->version_id : null, 'state' => $i->state,
            'system_ids' => Clock::decode($i->system_ids), 'tool_ids' => Clock::decode($i->tool_ids), 'mode' => $i->mode, 'installed_at' => $i->installed_at]);
        // MKI：绑定回显、最近升级时间、可回滚截止只在 installer 实例上（MI 是事实源），按企业一次取回再按 installation_id 合并；
        // installer 不可用时这三项为 null / []，列表照常返回（页面只是不显示回滚按钮）
        $extra = [];
        if ($page['items'] !== []) {
            try {
                foreach ((array) (app(\App\Modules\Core\Services\InstallerClient::class)->installations(Ctx::companyId($r))['items'] ?? []) as $x) {
                    $extra[(string) ($x['installation_id'] ?? '')] = $x;
                }
            } catch (\Throwable) {
                $extra = [];
            }
        }
        $page['items'] = array_map(fn ($i) => $i + ['bindings' => (array) ($extra[$i['installation_id']]['bindings'] ?? []),
            'upgraded_at' => $extra[$i['installation_id']]['upgraded_at'] ?? null, 'rollback_until' => $extra[$i['installation_id']]['rollback_until'] ?? null,
            'todo' => (array) ($extra[$i['installation_id']]['todo'] ?? [])], $page['items']);

        return Api::ok($page);
    }

    public function show(Request $r, int $id): JsonResponse
    {
        $l = $this->own($r, $id);
        $fin = Ctx::isFinance($r);
        $out = $this->shape($l, $fin);
        $out['children'] = DB::table('lic_licenses')->where('parent_license_id', $l->id)->get()->map(fn ($c) => $this->shape($c, $fin))->all();
        $out['seats_assigned'] = DB::table('lic_seats')->where('license_id', $l->id)->pluck('user_id')->map(fn ($v) => (int) $v)->all();
        $out['installations'] = DB::table('lic_installations')->where('license_id', $l->id)->get(['installation_id', 'state', 'system_ids', 'version_id', 'installed_at'])->all();
        $out['events'] = DB::table('lic_events')->where('license_id', $l->id)->orderByDesc('id')->limit(50)->get(['type', 'from_state', 'to_state', 'reason', 'created_at'])->all();

        return Api::ok($out);
    }

    public function install(Request $r, int $id): JsonResponse
    {
        Ctx::requireAdmin($r);
        $body = $r->validate(['target' => 'required|array', 'target.kind' => 'required|string|max:32', 'bindings' => 'nullable|array', 'field_map' => 'nullable|array',
            'option_overrides' => 'nullable|array', 'name' => 'nullable|string|max:100']);
        if (Ctx::role($r) !== 'super_admin' && ($body['target']['kind'] ?? '') === 'new_system') {
            throw MarketException::staffForbidden('只有超管能新建系统；管理员只能安装到自己可设计的系统');
        }

        return Api::ok($this->installations->install($this->own($r, $id), Ctx::userId($r), $body));
    }

    public function seats(Request $r, int $id): JsonResponse
    {
        Ctx::requireSuper($r);
        $b = $r->validate(['user_ids' => 'present|array|max:5000', 'user_ids.*' => 'integer|min:1']);

        return Api::ok($this->licenses->assignSeats((int) $this->own($r, $id)->id, Ctx::companyId($r), $b['user_ids'], Ctx::userId($r)));
    }

    public function renew(Request $r, int $id): JsonResponse
    {
        Ctx::requireFinance($r);
        $b = $r->validate(['sku_id' => 'nullable|integer', 'qty' => 'nullable|integer|min:1|max:10']);

        return Api::ok($this->withToken($r, $this->renewals->renew($this->own($r, $id), Ctx::userId($r), $b['sku_id'] ?? null, (int) ($b['qty'] ?? 1))));
    }

    public function autoRenewShow(Request $r, int $id, AutoRenew $svc): JsonResponse
    {
        return Api::ok($svc->info($this->own($r, $id), Ctx::isFinance($r)));
    }

    /** 开启要财务权限 + 明确勾选同意 + 页面上看到的上限和现在一致；关闭只要管理员或财务，开关关了也能关 */
    public function autoRenewSet(Request $r, int $id, AutoRenew $svc): JsonResponse
    {
        $l = $this->own($r, $id);
        $b = $r->validate(['on' => 'required|boolean', 'agree' => 'nullable|boolean', 'max_cents' => 'nullable|integer|min:0']);
        if ($b['on']) {
            Ctx::requireFinance($r);
            if (empty($b['agree']) || ! isset($b['max_cents'])) {
                throw MarketException::validation(['agree' => ['请先阅读并同意自动续费说明']]);
            }
            $svc->enable($l, Ctx::userId($r), (int) $b['max_cents'], $r->ip());
        } else {
            Ctx::isFinance($r) || Ctx::requireAdmin($r);
            $svc->disable($l, Ctx::userId($r));
        }

        return Api::ok($svc->info($this->own($r, $id), Ctx::isFinance($r)));
    }

    public function change(Request $r, int $id): JsonResponse
    {
        Ctx::requireFinance($r);
        $b = $r->validate(['sku_id' => 'nullable|integer', 'seats' => 'nullable|integer|min:1']);

        return Api::ok($this->withToken($r, $this->renewals->change($this->own($r, $id), Ctx::userId($r), $b['sku_id'] ?? null, $b['seats'] ?? null)));
    }

    public function updateService(Request $r, int $id): JsonResponse
    {
        Ctx::requireFinance($r);
        $b = $r->validate(['sku_id' => 'required|integer']);

        return Api::ok($this->withToken($r, $this->renewals->updateService($this->own($r, $id), Ctx::userId($r), (int) $b['sku_id'])));
    }

    public function trial(Request $r, string $code): JsonResponse
    {
        Ctx::requireFinance($r);
        $b = $r->validate(['sku_id' => 'nullable|integer']);
        $id = $this->gifts->startTrial(Ctx::companyId($r), Ctx::userId($r), $code, $b['sku_id'] ?? null);

        return Api::ok($this->shape(DB::table('lic_licenses')->where('id', $id)->first(), true));
    }

    public function operate(Request $r, string $iid, string $op): JsonResponse
    {
        Ctx::requireSuper($r);
        $inst = DB::table('lic_installations')->where('installation_id', $iid)->where('company_id', Ctx::companyId($r))->first() ?? throw MarketException::notFound('安装实例不存在');
        $l = $this->own($r, (int) $inst->license_id);

        return Api::ok($this->installations->operate($inst, $l, Ctx::userId($r), $op, $r->all()));
    }

    public function confirm(Request $r, string $iid): JsonResponse
    {
        Ctx::requireAdmin($r);
        $inst = DB::table('lic_installations')->where('installation_id', $iid)->where('company_id', Ctx::companyId($r))->first() ?? throw MarketException::notFound('安装实例不存在');
        $this->installations->confirm($inst);

        return Api::ok(['confirmed' => true]);
    }

    public function task(Request $r, string $taskId): JsonResponse
    {
        $t = $this->installations->task(Ctx::companyId($r), $taskId, (int) $r->query('after_seq', 0));
        // 有的提示带员工名字，只给点这次操作的人看；别人看到的是不带名字的那句
        $own = $t['result']['operator_only'] ?? null;
        unset($t['result']['operator_only']);
        if (is_array($own) && (int) ($own['user_id'] ?? 0) > 0 && (int) $own['user_id'] === Ctx::userId($r)) {
            $t['result']['message'] = (string) ($own['message'] ?? '');
        }

        return Api::ok($t);
    }

    /** 卸载「导出保留 30 天」的导出包下载：只给本企业超管，任务必须是本企业的；过期 410 EXPORT_EXPIRED */
    public function exportDownload(Request $r, string $taskId): \Symfony\Component\HttpFoundation\Response
    {
        Ctx::requireSuper($r);
        $t = DB::table('lic_tasks')->where('task_id', $taskId)->first();
        if ($t === null || (int) $t->company_id !== Ctx::companyId($r)) {
            throw MarketException::notFound('任务不存在');
        }
        [$bytes, $name] = app(\App\Modules\Core\Services\InstallerClient::class)->exportDownload($taskId, Ctx::companyId($r));

        return response($bytes, 200, ['Content-Type' => 'application/zip', 'Content-Disposition' => 'attachment; filename="'.str_replace('"', '', $name).'"', 'Cache-Control' => 'no-store']);
    }

    /** 续费 / 升档的确认单：下发一次性 submit_token，前端再调 POST /market/orders {submit_token} */
    private function withToken(Request $r, array $quote): array
    {
        $token = $quote['can_submit'] ? $this->checkout->issueToken(Ctx::companyId($r), Ctx::userId($r), $quote) : null;

        return array_diff_key($quote, ['replay_lines' => 1]) + ['submit_token' => $token];
    }

    private function own(Request $r, int $id): object
    {
        return DB::table('lic_licenses')->where('id', $id)->where('company_id', Ctx::companyId($r))->first() ?? throw MarketException::licenseNotFound();
    }

    private function shape(object $l, bool $finance): array
    {
        $p = $this->catalog->product((int) $l->product_id);
        $out = ['id' => (int) $l->id, 'license_no' => $l->license_no, 'product_id' => (int) $l->product_id, 'product_code' => $p['code'] ?? null, 'product_title' => $p['title'] ?? null,
            'product_type' => $p['product_type'] ?? null, 'sku_id' => $l->sku_id ? (int) $l->sku_id : null, 'type' => $l->type, 'mode' => $l->mode, 'state' => $l->state,
            'source' => $l->source, 'starts_at' => $l->starts_at, 'expires_at' => $l->expires_at, 'update_until' => $l->update_until, 'seats' => $l->seats !== null ? (int) $l->seats : null,
            'max_instances' => (int) $l->max_instances, 'parent_license_id' => $l->parent_license_id ? (int) $l->parent_license_id : null, 'locked' => ($p['status'] ?? null) === 'LOCKED',
            'copy_convert_at' => $l->copy_convert_at, 'auto_renew' => (bool) $l->auto_renew];
        if ($finance) {
            $out['source_order_no'] = $l->source_order_no;
        }

        return $out;
    }
}
