<?php

namespace App\Modules\Core\Http\Controllers;

use App\Modules\Core\Services\DualReview;
use App\Modules\Core\Services\LaunchService;
use App\Support\Api;
use App\Support\AuditLogger;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 上线准备（product/32 C1）：发信邮箱、第二个审核人、演练用测试企业。只有网关 /api/v1/ops/launch 会调到（不在 /partner/* 下） */
final class LaunchController
{
    public function __construct(
        private readonly LaunchService $launch,
        private readonly AuditLogger $audit,
    ) {}

    public function index(): JsonResponse
    {
        return Api::ok(['items' => [$this->launch->present('MAIL'), $this->launch->reviewers(), $this->launch->agreements(), $this->launch->present(LaunchService::TEST_COMPANY)], 'admins' => $this->launch->platformAdmins()]);
    }

    public function save(Request $request, string $item): JsonResponse
    {
        $this->assertSuper($request);
        $before = $this->launch->auditView($item);
        $out = $this->launch->save($item, $this->version($request), (array) $request->input('values', []), DualReview::realUser($request), $this->name($request));
        $this->audit->log($request, 'launch.save', 'launch', $item, $before, $this->launch->auditView($item));

        return Api::ok($out);
    }

    public function act(Request $request, string $item, string $action): JsonResponse
    {
        $this->assertSuper($request);
        $out = $action === 'test'
            ? $this->launch->test($item, $this->version($request), (string) $request->headers->get('X-Operator-Email', ''))
            : $this->launch->disable($item, $this->version($request), DualReview::realUser($request), $this->name($request));
        $this->audit->log($request, 'launch.'.$action, 'launch', $item, null, ['state' => $out['state'], 'code' => $out['code']] + $this->launch->auditView($item));

        return Api::ok($out);
    }

    public function reviewer(Request $request): JsonResponse
    {
        $this->assertSuper($request);
        $uid = $request->input('user_id');
        if (! is_int($uid) || $uid <= 0) {
            throw PartnerException::validation(['user_id' => ['请选择一位平台管理员']]);
        }
        $before = $this->launch->reviewers()['members'];
        $out = $request->isMethod('DELETE') ? $this->launch->removeReviewer($uid) : $this->launch->addReviewer($uid);
        $this->audit->log($request, $request->isMethod('DELETE') ? 'launch.reviewer_remove' : 'launch.reviewer_add', 'launch', 'REVIEWER', array_column($before, 'user_id'), array_column($out['members'], 'user_id'));

        return Api::ok($out);
    }

    private function assertSuper(Request $request): void
    {
        if ($request->attributes->get('role') !== 'super_admin' || ! $request->attributes->get('platform_admin') || $request->attributes->get('delegate_id')) {
            throw new PartnerException('SUPER_ADMIN_REQUIRED', '只有平台的超级管理员可以修改', 403);
        }
    }

    private function version(Request $request): int
    {
        $v = $request->input('version');
        if (! is_int($v) || $v < 0) {
            throw new PartnerException('VERSION_REQUIRED', '请刷新页面后再操作', 422);
        }

        return $v;
    }

    private function name(Request $request): string
    {
        return mb_substr(trim(rawurldecode((string) $request->headers->get('X-Operator-Name', ''))), 0, 64);
    }
}
