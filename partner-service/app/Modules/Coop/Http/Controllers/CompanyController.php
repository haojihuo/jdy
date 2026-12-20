<?php

namespace App\Modules\Coop\Http\Controllers;

use App\Modules\Coop\Services\ChatService;
use App\Modules\Coop\Services\CoopService;
use App\Modules\Coop\Services\DirectoryService;
use App\Modules\Coop\Services\LinkageService;
use App\Modules\Coop\Services\NewLeadService;
use App\Modules\Coop\Services\OutreachService;
use App\Modules\Coop\Services\ProfileService;
use App\Modules\Coop\Services\ReportService;
use App\Modules\Coop\Support\CoopException;
use App\Modules\Coop\Support\Ctx;
use App\Modules\Coop\Support\Resp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** 企业端：名录、需求单、我的合作、收到的邀约、合作偏好、拉黑举报、对话（企业与伙伴共用对话接口，按会话判断是哪一方） */
final class CompanyController
{
    public function __construct()
    {
        // 路由缓存（route:cache）时 routes/modules/coop.php 不再执行，在这里兜底注册本模块的绑定
        \App\Modules\Coop\CoopServiceProvider::ensureRegistered();
    }

    public function dicts(): JsonResponse
    {
        $rows = DB::table('pd_dicts')->where('enabled', 1)->orderBy('kind')->orderBy('sort')->orderBy('id')->get(['kind', 'code', 'name', 'parent_code']);
        $roles = [];
        // 角色类型名称在 A；名录里出现过的角色码给前端做筛选项
        foreach (DB::table('pd_listings')->where('listed', 1)->pluck('role_codes_json') as $j) {
            foreach ((array) json_decode((string) $j, true) as $r) {
                $roles[$r] = $r;
            }
        }
        $out = $rows->groupBy('kind')->map(fn ($g) => $g->map(fn ($r) => ['code' => $r->code, 'name' => $r->name, 'parent_code' => $r->parent_code])->values())->all();
        $out['role'] = array_values(array_map(fn ($r) => ['code' => $r, 'name' => $this->roleName($r)], $roles));

        return Resp::ok($out);
    }

    private function roleName(string $code): string
    {
        if (\Illuminate\Support\Facades\Schema::hasTable('pt_role_types')) {
            try {
                $n = DB::table('pt_role_types')->where('code', $code)->value('name');
                if ($n) {
                    return (string) $n;
                }
            } catch (\Throwable) {
            }
        }

        return $code;
    }

    public function partners(Request $r, DirectoryService $dir): JsonResponse
    {
        $ctx = Ctx::from($r);

        return Resp::ok($dir->search($r->query(), $ctx->companyId));
    }

    public function partner(Request $r, DirectoryService $dir, int $sid): JsonResponse
    {
        $ctx = Ctx::from($r);
        $d = $dir->detail($sid, $ctx->companyId, $ctx->platformAdmin);
        $d['can_initiate'] = $ctx->companyCanManage() && ! $d['is_self'] && $d['listed'] && ! $d['active_cooperation'] && ! $d['blocked'];

        return Resp::ok($d);
    }

    public function createDemand(Request $r, CoopService $svc): JsonResponse
    {
        return Resp::ok($svc->createDemand(Ctx::from($r), $r->all()));
    }

    public function submitDemand(Request $r, CoopService $svc, int $id): JsonResponse
    {
        return Resp::ok($svc->submitDemand(Ctx::from($r), $id, (array) $r->input('partner_subject_ids', [])));
    }

    public function demands(Request $r): JsonResponse
    {
        $ctx = Ctx::from($r);

        return Resp::ok(['items' => DB::table('pd_demands')->where('company_id', $ctx->companyId)->orderByDesc('id')->limit(200)->get()
            ->map(fn ($d) => ['id' => (int) $d->id, 'type_code' => $d->type_code, 'title' => $d->title, 'budget_band' => $d->budget_band, 'visibility' => $d->visibility,
                'status' => $d->status, 'pool_expire_at' => $d->pool_expire_at, 'created_at' => $d->created_at,
                'cooperation_ids' => DB::table('pd_coop_demands')->where('demand_id', $d->id)->pluck('cooperation_id')->all()])->all()]);
    }

    /** 关闭公开需求单（从公海撤下，已领取的作废） */
    public function closeDemand(Request $r, int $id): JsonResponse
    {
        $ctx = Ctx::from($r);
        $ctx->requireCompanyManage();
        $d = DB::table('pd_demands')->where('id', $id)->where('company_id', $ctx->companyId)->first();
        if (! $d) {
            throw CoopException::notFound();
        }
        DB::table('pd_demands')->where('id', $id)->update(['status' => 'closed', 'updated_at' => now()]);
        $lead = DB::table('pd_leads')->where('demand_id', $id)->first();
        if ($lead) {
            app(\App\Modules\Coop\Services\PoolService::class)->closeLead((int) $lead->id, 'demand_closed');
        }

        return Resp::ok(['id' => $id, 'status' => 'closed']);
    }

    public function cooperations(Request $r, CoopService $svc): JsonResponse
    {
        $ctx = Ctx::from($r);

        return Resp::ok($svc->listFor('company', $ctx->companyId, $r->query()));
    }

    public function cooperation(Request $r, CoopService $svc, int $id): JsonResponse
    {
        $ctx = Ctx::from($r);
        $d = $svc->detailFor('company', $ctx->companyId, $id);
        if (! $ctx->companyCanManage()) {
            // 成员只读：附件只给合作管理（P3 §7.1）
            foreach ($d['demands'] as &$dm) {
                $dm['attachments'] = [];
                $dm['contact_mobile'] = null;
            }
            unset($dm);
            $d['contracts'] = array_map(fn ($k) => ['files' => []] + $k, $d['contracts']);
            $d['actions'] = [];
        }

        return Resp::ok($d);
    }

    public function act(Request $r, CoopService $svc, int $id, string $action): JsonResponse
    {
        $ctx = Ctx::from($r);

        return Resp::ok(match ($action) {
            'withdraw' => $svc->withdraw($ctx, 'company', $id),
            'supply-info' => $svc->companySupply($ctx, $id, $r->all()),
            'confirm' => $svc->companyDecide($ctx, $id, true, $r->all()),
            'decline' => $svc->companyDecide($ctx, $id, false, $r->all()),
            'end' => $svc->end($ctx, 'company', $id, $r->all()),
            'dispute' => $svc->dispute($ctx, 'company', $id, $r->all()),
            'contracts' => $svc->addContract($ctx, 'company', $id, $r->all()),
            default => throw CoopException::notFound('不支持的操作'),
        });
    }

    public function confirmContract(Request $r, CoopService $svc, int $id): JsonResponse
    {
        $ctx = Ctx::from($r);
        $ctx->requireCompanyManage();

        return Resp::ok($svc->confirmContract($ctx, 'company', $id));
    }

    public function outreaches(Request $r, OutreachService $svc): JsonResponse
    {
        return Resp::ok($svc->listForCompany(Ctx::from($r), $r->query()));
    }

    public function outreachAct(Request $r, OutreachService $svc, int $id, string $action): JsonResponse
    {
        return Resp::ok($svc->companyDecide(Ctx::from($r), $id, $action));
    }

    public function prefs(Request $r, LinkageService $svc): JsonResponse
    {
        $ctx = Ctx::from($r);

        return Resp::ok($svc->prefs($ctx->companyId) + ['can_edit' => $ctx->role === 'super_admin']);
    }

    public function savePrefs(Request $r, LinkageService $svc): JsonResponse
    {
        return Resp::ok($svc->savePrefs(Ctx::from($r), $r->all()));
    }

    public function verifyPrefsEmail(Request $r, ProfileService $svc): JsonResponse
    {
        $ctx = Ctx::from($r);
        $ctx->requireSuperAdmin();
        $svc->sendVerifyEmail('pd_prefs', 'company_id', $ctx->companyId, $ctx->companyId, $ctx->userId);

        return Resp::ok(['sent' => true]);
    }

    public function confirmEmail(Request $r): JsonResponse
    {
        Ctx::from($r);
        if (! ProfileService::verifyEmailToken((string) $r->input('token', ''))) {
            throw CoopException::invalid(['token' => ['验证链接无效或已使用']]);
        }

        return Resp::ok(['verified' => true]);
    }

    public function blocks(Request $r, ReportService $svc): JsonResponse
    {
        return Resp::ok($svc->blocksFor(Ctx::from($r), 'company'));
    }

    public function block(Request $r, ReportService $svc): JsonResponse
    {
        $ctx = Ctx::from($r);
        $ctx->requireCompanyManage();
        $sid = (int) $r->input('subject_id');
        if (! DB::table('pd_listings')->where('subject_id', $sid)->exists()) {
            throw CoopException::notFound();
        }

        return Resp::ok($svc->block($ctx, 'company', $ctx->companyId, $sid));
    }

    public function unblock(Request $r, ReportService $svc, int $sid): JsonResponse
    {
        $ctx = Ctx::from($r);
        $ctx->requireCompanyManage();

        return Resp::ok($svc->unblock($ctx, 'company', $ctx->companyId, $sid));
    }

    public function report(Request $r, ReportService $svc): JsonResponse
    {
        return Resp::ok($svc->file(Ctx::from($r), $r->all()));
    }

    // ───── 对话（双方共用；side 由会话归属决定，列表用 ?side=） ─────

    public function conversations(Request $r, ChatService $svc): JsonResponse
    {
        $ctx = Ctx::from($r);

        return Resp::ok($svc->listFor($ctx, $r->query('side') === 'partner' ? 'partner' : 'company'));
    }

    public function messages(Request $r, ChatService $svc, int $id): JsonResponse
    {
        return Resp::ok($svc->messages(Ctx::from($r), $id, $r->query()));
    }

    public function send(Request $r, ChatService $svc, int $id): JsonResponse
    {
        return Resp::ok($svc->send(Ctx::from($r), $id, $r->all()));
    }

    public function read(Request $r, ChatService $svc, int $id): JsonResponse
    {
        return Resp::ok($svc->read(Ctx::from($r), $id));
    }

    public function unread(Request $r, ChatService $svc): JsonResponse
    {
        $ctx = Ctx::from($r);

        return Resp::ok(['company' => $svc->unreadCount($ctx, 'company'), 'partner' => $svc->unreadCount($ctx, 'partner')]);
    }

    // ───── 平台客服（平台企业成员，在客服名单里）处理分给自己的新客线索 ─────

    public function staffLeads(Request $r, NewLeadService $svc): JsonResponse
    {
        return Resp::ok($svc->listForStaff(Ctx::from($r)));
    }

    public function staffFollowup(Request $r, NewLeadService $svc, int $id): JsonResponse
    {
        $ctx = Ctx::from($r);
        $svc->assertStaff($ctx);

        return Resp::ok($svc->followup($id, 'platform', $ctx->userId, null, (string) $r->input('kind', 'note'), (string) $r->input('content', '')));
    }

    public function staffConvert(Request $r, NewLeadService $svc, int $id): JsonResponse
    {
        $ctx = Ctx::from($r);
        $svc->assertStaff($ctx);

        return Resp::ok($svc->markConverted($id, 'platform', $ctx->userId, null));
    }
}
