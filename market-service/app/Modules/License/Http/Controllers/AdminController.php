<?php

namespace App\Modules\License\Http\Controllers;

use App\Modules\Core\Services\DualReview;
use App\Modules\Core\Services\InstallerClient;
use App\Modules\License\Services\Installations;
use App\Modules\License\Services\InstallRecovery;
use App\Support\Api;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/** 平台端授权（M3 §9.2）：查询；补发 / 撤销走双人（§7.7）；installer 任务监控代理 */
final class AdminController extends Controller
{
    public function __construct(private readonly DualReview $dual, private readonly InstallerClient $installer) {}

    public function index(Request $r): JsonResponse
    {
        $q = DB::table('lic_licenses')->orderByDesc('id');
        foreach (['company_id', 'product_id', 'state', 'type', 'source'] as $f) {
            if ($r->filled($f)) {
                $q->where($f, $r->query($f));
            }
        }
        if ($r->filled('license_no')) {
            $q->where('license_no', $r->query('license_no'));
        }

        return Api::ok(Api::page($q, $r));
    }

    public function show(int $id): JsonResponse
    {
        $l = DB::table('lic_licenses')->where('id', $id)->first() ?? throw MarketException::licenseNotFound();

        return Api::ok(['license' => $l, 'events' => DB::table('lic_events')->where('license_id', $id)->orderByDesc('id')->limit(200)->get(),
            'installations' => DB::table('lic_installations')->where('license_id', $id)->get(), 'tasks' => DB::table('lic_tasks')->where('license_id', $id)->orderByDesc('id')->limit(50)->get()]);
    }

    /** 补发：{company_id, product_id, sku_id?, type, mode, expires_at?, seats?, reason} → 双人 */
    public function grant(Request $r): JsonResponse
    {
        $b = $r->validate(['company_id' => 'required|integer|min:1', 'product_id' => 'required|integer|min:1', 'sku_id' => 'nullable|integer',
            'type' => 'required|in:FREE,PERPETUAL,SUBSCRIPTION,GIFT', 'mode' => 'required|in:COPY,MANAGED', 'expires_at' => 'nullable|date', 'seats' => 'nullable|integer|min:1',
            'reason' => 'required|string|max:500']);
        if (in_array($b['type'], ['FREE', 'PERPETUAL', 'GIFT'], true) && $b['mode'] !== 'COPY') {
            throw MarketException::validation(['mode' => ['免费 / 永久 / 赠送只能是副本（C4）']]);
        }
        if ($b['type'] === 'SUBSCRIPTION' && $b['mode'] !== 'MANAGED') {
            throw MarketException::validation(['mode' => ['订阅只能是托管（C4）']]);
        }
        $id = $this->dual->request($r, 'LICENSE_GRANT', 'company', (string) $b['company_id'].':'.$b['product_id'], $b, $b['reason']);

        return Api::ok(['review_id' => $id, 'status' => 'PENDING']);
    }

    public function revoke(Request $r, int $id): JsonResponse
    {
        $b = $r->validate(['reason' => 'required|string|max:500']);
        $l = DB::table('lic_licenses')->where('id', $id)->first() ?? throw MarketException::licenseNotFound();
        if (in_array($l->state, ['REVOKED', 'REFUNDED'], true)) {
            throw MarketException::stateConflict((string) $l->state, [], '授权已经收回');
        }
        $rid = $this->dual->request($r, 'LICENSE_REVOKE', 'license', (string) $id, ['license_id' => $id], $b['reason']);

        return Api::ok(['review_id' => $rid, 'status' => 'PENDING']);
    }

    public function installerTasks(Request $r): JsonResponse
    {
        return Api::ok($this->installer->tasks($r->query()));
    }

    /** people（因为冻结没放回去的人名）不在这里给：能打开这个清单的平台管理员不一定有处理权限。名字只写在客户超级管理员收到的通知里 */
    public function residuals(Request $r): JsonResponse
    {
        $d = $this->installer->residuals($r->query());
        isset($d['items']) && $d['items'] = array_map(static fn ($x) => array_diff_key((array) $x, ['people' => 1]), (array) $d['items']);

        return Api::ok($d);
    }

    /** 残留清理：重试 / 忽略（MI residuals/{id}/retry|dismiss），留审计 */
    public function residualAct(Request $r, int $id, string $act): JsonResponse
    {
        $res = $act === 'retry' ? $this->installer->residualRetry($id) : $this->installer->residualDismiss($id);
        app(\App\Support\AuditLogger::class)->log($r, 'installer.residual.'.$act, 'residual', $id, null, $res, (int) $r->attributes->get('user_id', 0));

        return Api::ok($res);
    }

    /** installer 侧实例（对账用）：?company_id 必填、license_id 可选 */
    public function installerInstallations(Request $r): JsonResponse
    {
        $q = $r->validate(['company_id' => 'required|integer|min:1', 'license_id' => 'nullable|integer|min:1']);

        return Api::ok($this->installer->installations((int) $q['company_id'], isset($q['license_id']) ? (int) $q['license_id'] : null));
    }

    public function retryTask(string $taskId): JsonResponse
    {
        // 订单上的安装任务：走统一入口，订单行和任务号一起更新（原来只转发给 installer，订单那边不知道）
        $line = DB::table('mkt_order_lines')->where('task_id', $taskId)->whereIn('status', ['INSTALL_FAILED', 'INSTALLING'])->first();
        if ($line !== null) {
            return Api::ok(app(InstallRecovery::class)->retryLine($line, (int) request()->attributes->get('user_id', 0), '平台重试安装'));
        }
        $res = $this->installer->retry($taskId);
        $old = DB::table('lic_tasks')->where('task_id', $taskId)->first();
        if ($old !== null && ! empty($res['task_id'])) {
            app(Installations::class)->endTask($taskId, 'FAILED');
            app(Installations::class)->registerTask((string) $res['task_id'], (string) ($res['task_type'] ?? $old->task_type), (int) $old->company_id, (int) $old->license_id,
                'retry:'.$taskId.':'.$res['task_id'], (int) request()->attributes->get('user_id', 0), $old->installation_id);
        }

        return Api::ok($res);
    }
}
