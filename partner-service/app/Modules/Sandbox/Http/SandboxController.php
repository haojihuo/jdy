<?php

namespace App\Modules\Sandbox\Http;

use App\Modules\Delegation\Services\DelegationService;
use App\Modules\Sandbox\Services\SandboxService;
use App\Modules\Sandbox\Support\Access;
use App\Support\Api;
use App\Support\AuditLogger;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 企业端 / 伙伴端 /api/v1/partner/sandbox/**（前端 views/service-provider/delegation-review 用）。
 * 发布与回滚改委托单状态，所以**经 F 的 DelegationService**（它走状态机后回调本模块的 SandboxGateway）；
 * 逐字段覆盖与冲突处理 F 不透传，先暂存在 sbx_reviews，F 回调 publish() 时合并。
 */
class SandboxController
{
    public function __construct(private readonly SandboxService $svc, private readonly AuditLogger $audit) {}

    public function status(Request $r, int $id): JsonResponse
    {
        Access::view($r, Access::delegation($id));

        return Api::ok($this->svc->statusShape($id));
    }

    public function review(Request $r, int $id, int $sid): JsonResponse
    {
        Access::view($r, $d = Access::delegation($id));
        $this->submission($d, $sid);

        return Api::ok($this->svc->review($id, $sid));
    }

    public function refresh(Request $r, int $id, int $sid): JsonResponse
    {
        Access::view($r, $d = Access::delegation($id));
        $this->submission($d, $sid);

        return Api::ok($this->svc->refreshReview($id, $sid));
    }

    public function precheck(Request $r, int $id, int $sid): JsonResponse
    {
        Access::manage($r, $d = Access::delegation($id));
        $this->submission($d, $sid);

        return Api::ok($this->svc->precheckPublish($id, $sid));
    }

    public function publish(Request $r, int $id, int $sid): JsonResponse
    {
        if (! (bool) config('partner.sandbox_enabled', false)) {
            throw PartnerException::featureDisabled('sandbox');
        }
        Access::manage($r, $d = Access::delegation($id));
        $this->submission($d, $sid);
        $in = $r->validate([
            'hidden_fields_mode' => ['required', 'in:hide,remove'],
            'gray_release' => ['required', 'boolean'],
            'field_overrides' => ['sometimes', 'array'],
            'field_overrides.*' => ['in:hide,remove'],
            'conflict_resolutions' => ['sometimes', 'array'],
            'conflict_resolutions.*' => ['in:overwrite,skip'],
        ]);
        $uid = (int) $r->attributes->get('user_id');
        $this->svc->stashPublishOptions($id, $sid, $in, $uid);
        $this->svc->actingAs($uid);
        $this->delegations()->publish($this->delegations()->find($id), $uid, $in);
        $pub = $this->svc->latestPublish($id);
        $this->audit->log($r, 'sandbox.publish', 'delegation', $id, null, ['submission_id' => $sid, 'publish_id' => $pub['id'] ?? null, 'options' => $in], $uid, (int) $r->attributes->get('company_id'));

        return Api::ok(['task_id' => $pub['task']['id'] ?? null, 'publish_id' => $pub['id'] ?? null]);
    }

    public function latestPublish(Request $r, int $id): JsonResponse
    {
        Access::view($r, Access::delegation($id));

        return Api::ok($this->svc->latestPublish($id));
    }

    public function rollback(Request $r, int $id): JsonResponse
    {
        Access::manage($r, $d = Access::delegation($id));
        $uid = (int) $r->attributes->get('user_id');
        $this->svc->actingAs($uid);
        $this->delegations()->rollbackPublish($this->delegations()->find($id), $uid);
        $pub = $this->svc->latestPublish($id);
        $this->audit->log($r, 'sandbox.rollback', 'delegation', $id, null, ['publish_id' => $pub['id'] ?? null], $uid, (int) $r->attributes->get('company_id'));

        return Api::ok(['task_id' => $pub['rollback_task']['id'] ?? null, 'publish_id' => $pub['id'] ?? null]);
    }

    public function task(Request $r, int $taskId): JsonResponse
    {
        $dlg = $this->svc->delegationOfTask($taskId) ?? throw new PartnerException('NOT_FOUND', '任务不存在', 404);
        Access::view($r, Access::delegation($dlg));

        return Api::ok($this->svc->taskProgress($taskId, (int) $r->query('after_seq', 0)));
    }

    private function submission(object $d, int $sid): void
    {
        if (DB::getSchemaBuilder()->hasTable('dlg_submissions') && ! DB::table('dlg_submissions')->where('id', $sid)->where('delegation_id', $d->id)->exists()) {
            throw new PartnerException('NOT_FOUND', '提交不存在', 404);
        }
    }

    private function delegations(): DelegationService
    {
        if (! class_exists(DelegationService::class)) {
            throw PartnerException::upstream('delegation', '委托模块没有部署');
        }

        return app(DelegationService::class);
    }
}
