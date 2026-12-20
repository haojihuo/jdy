<?php

namespace App\Modules\Coop\Http\Controllers;

use App\Modules\Coop\Services\CoopService;
use App\Modules\Coop\Services\DirectoryService;
use App\Modules\Coop\Services\NewLeadService;
use App\Modules\Coop\Services\OutreachService;
use App\Modules\Coop\Services\PoolService;
use App\Modules\Coop\Services\ProfileService;
use App\Modules\Coop\Services\ReportService;
use App\Modules\Coop\Support\CoopException;
use App\Modules\Coop\Support\Ctx;
use App\Modules\Coop\Support\Resp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** 伙伴端：主页维护、名录状态、合作与客户、公海池、新客线索、搜索企业、意向邀约 */
final class PartnerController
{
    public function __construct()
    {
        // 路由缓存（route:cache）时 routes/modules/coop.php 不再执行，在这里兜底注册本模块的绑定
        \App\Modules\Coop\CoopServiceProvider::ensureRegistered();
    }

    public function profile(Request $r, ProfileService $svc): JsonResponse
    {
        $ctx = Ctx::from($r);
        $sid = $ctx->subjectId();

        return Resp::ok($svc->view($sid) + ['can_edit' => $this->canEditProfile($ctx)]);
    }

    private function canEditProfile(Ctx $ctx): bool
    {
        try {
            $ctx->requirePartnerAdmin();

            return true;
        } catch (CoopException) {
            return false;
        }
    }

    public function saveFree(Request $r, ProfileService $svc): JsonResponse
    {
        $ctx = Ctx::from($r);
        $sid = $ctx->requirePartnerAdmin();
        $ctx->membershipFor('CAP_HOMEPAGE');

        return Resp::ok($svc->saveFree($sid, $r->all()));
    }

    public function saveDraft(Request $r, ProfileService $svc): JsonResponse
    {
        $ctx = Ctx::from($r);
        $sid = $ctx->requirePartnerAdmin();
        $ctx->membershipFor('CAP_HOMEPAGE');

        return Resp::ok($svc->saveDraft($sid, $r->all(), $ctx->userId));
    }

    public function submit(Request $r, ProfileService $svc): JsonResponse
    {
        $ctx = Ctx::from($r);
        $sid = $ctx->requirePartnerAdmin();
        $ctx->membershipFor('CAP_HOMEPAGE');

        return Resp::ok($svc->submit($sid, $ctx->userId));
    }

    public function verifyEmail(Request $r, ProfileService $svc): JsonResponse
    {
        $ctx = Ctx::from($r);
        $sid = $ctx->requirePartnerAdmin();
        $svc->sendVerifyEmail('pd_profiles', 'subject_id', $sid, $ctx->companyId, $ctx->userId);

        return Resp::ok(['sent' => true]);
    }

    public function listingStatus(Request $r, DirectoryService $dir): JsonResponse
    {
        $ctx = Ctx::from($r);

        return Resp::ok($dir->status($ctx->subjectId()));
    }

    /** 预览自己的名录详情（不在名录也能看） */
    public function preview(Request $r, DirectoryService $dir): JsonResponse
    {
        $ctx = Ctx::from($r);
        $sid = $ctx->subjectId();
        if (! DB::table('pd_listings')->where('subject_id', $sid)->exists()) {
            $dir->recompute($sid);
        }

        return Resp::ok($dir->detail($sid, $ctx->companyId, $ctx->platformAdmin));
    }

    public function cooperations(Request $r, CoopService $svc): JsonResponse
    {
        $ctx = Ctx::from($r);

        return Resp::ok($svc->listFor('partner', $ctx->requirePartnerCoop(), $r->query()));
    }

    public function cooperation(Request $r, CoopService $svc, int $id): JsonResponse
    {
        $ctx = Ctx::from($r);

        return Resp::ok($svc->detailFor('partner', $ctx->requirePartnerCoop(), $id));
    }

    public function act(Request $r, CoopService $svc, int $id, string $action): JsonResponse
    {
        $ctx = Ctx::from($r);

        return Resp::ok(match ($action) {
            'accept' => $svc->partnerRespond($ctx, $id, 'accept', $r->all()),
            'reject' => $svc->partnerRespond($ctx, $id, 'reject', $r->all()),
            'need-info' => $svc->partnerRespond($ctx, $id, 'need_info', $r->all()),
            'withdraw' => $svc->withdraw($ctx, 'partner', $id),
            'end' => $svc->end($ctx, 'partner', $id, $r->all()),
            'dispute' => $svc->dispute($ctx, 'partner', $id, $r->all()),
            'contracts' => $svc->addContract($ctx, 'partner', $id, $r->all()),
            default => throw CoopException::notFound('不支持的操作'),
        });
    }

    public function confirmContract(Request $r, CoopService $svc, int $id): JsonResponse
    {
        $ctx = Ctx::from($r);
        $ctx->requirePartnerCoop();

        return Resp::ok($svc->confirmContract($ctx, 'partner', $id));
    }

    public function poolLeads(Request $r, PoolService $svc): JsonResponse
    {
        return Resp::ok($svc->listFor(Ctx::from($r), $r->query()));
    }

    public function poolClaims(Request $r, PoolService $svc): JsonResponse
    {
        return Resp::ok($svc->myClaims(Ctx::from($r)));
    }

    public function claim(Request $r, PoolService $svc, int $id): JsonResponse
    {
        return Resp::ok($svc->claim(Ctx::from($r), $id));
    }

    public function release(Request $r, PoolService $svc, int $id): JsonResponse
    {
        return Resp::ok($svc->release(Ctx::from($r), $id));
    }

    public function searchCompanies(Request $r, PoolService $svc): JsonResponse
    {
        return Resp::ok($svc->searchCompanies(Ctx::from($r), $r->query()));
    }

    public function outreaches(Request $r, OutreachService $svc): JsonResponse
    {
        return Resp::ok($svc->listForPartner(Ctx::from($r), $r->query()));
    }

    public function sendOutreach(Request $r, OutreachService $svc): JsonResponse
    {
        return Resp::ok($svc->send(Ctx::from($r), $r->all()));
    }

    public function apply(Request $r, OutreachService $svc, int $id): JsonResponse
    {
        return Resp::ok($svc->apply(Ctx::from($r), $id, $r->all()));
    }

    public function ncLeads(Request $r, NewLeadService $svc): JsonResponse
    {
        return Resp::ok($svc->listForPartner(Ctx::from($r)));
    }

    public function ncFollowup(Request $r, NewLeadService $svc, int $id): JsonResponse
    {
        $ctx = Ctx::from($r);
        $sid = $ctx->requirePartnerCoop();

        return Resp::ok($svc->followup($id, 'partner', $ctx->userId, $sid, (string) $r->input('kind', 'note'), (string) $r->input('content', '')));
    }

    public function blocks(Request $r, ReportService $svc): JsonResponse
    {
        return Resp::ok($svc->blocksFor(Ctx::from($r), 'partner'));
    }

    /** 伙伴拉黑企业：只能拉黑有过往来的企业（按会话 id 指定，不暴露企业 id） */
    public function block(Request $r, ReportService $svc): JsonResponse
    {
        $ctx = Ctx::from($r);
        $sid = $ctx->requirePartnerCoop();
        $conv = DB::table('pd_conversations')->where('id', (int) $r->input('conversation_id'))->where('subject_id', $sid)->first();
        if (! $conv) {
            throw CoopException::notFound();
        }

        return Resp::ok($svc->block($ctx, 'partner', (int) $conv->company_id, $sid));
    }

    public function unblock(Request $r, ReportService $svc, int $id): JsonResponse
    {
        $ctx = Ctx::from($r);
        $sid = $ctx->requirePartnerCoop();
        $b = DB::table('pd_blocks')->where('id', $id)->where('subject_id', $sid)->where('blocker_side', 'partner')->first();
        if (! $b) {
            throw CoopException::notFound();
        }

        return Resp::ok($svc->unblock($ctx, 'partner', (int) $b->company_id, $sid));
    }

    public function report(Request $r, ReportService $svc): JsonResponse
    {
        return Resp::ok($svc->file(Ctx::from($r), $r->all()));
    }
}
