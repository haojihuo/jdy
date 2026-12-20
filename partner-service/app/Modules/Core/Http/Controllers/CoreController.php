<?php

namespace App\Modules\Core\Http\Controllers;

use App\Http\Middleware\PartnerContext;
use App\Modules\Core\Services\PartnerDirectory;
use App\Support\PartnerException;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** Core 控制器公共方法：取当前主体、校验身份归属（跨企业访问一律 404）、团队角色 */
abstract class CoreController extends Controller
{
    protected function subject(Request $request): array
    {
        return PartnerContext::requireSubject($request);
    }

    protected function staff(Request $request, string ...$roles): void
    {
        PartnerContext::requireStaff($request, ...$roles);
    }

    protected function isPlatform(Request $request): bool
    {
        return (bool) $request->attributes->get('platform_admin');
    }

    /** 身份必须属于当前企业主体（或当前用户的自然人主体），否则 PARTNER_NOT_FOUND */
    protected function ownMembership(Request $request, int $id): array
    {
        $m = app(PartnerDirectory::class)->membership($id);
        $ids = array_filter([
            $request->attributes->get('partner_subject')['id'] ?? null,
            $request->attributes->get('partner_person')['id'] ?? null,
        ]);
        if ($m === null || ! in_array($m['subject_id'], $ids, true)) {
            throw PartnerException::notFound('身份不存在');
        }

        return $m;
    }

    protected function uid(Request $request): int
    {
        return (int) $request->attributes->get('user_id');
    }

    protected function cid(Request $request): int
    {
        return (int) $request->attributes->get('company_id');
    }
}
