<?php

namespace App\Modules\Flow\Http;

use App\Modules\Eligibility\Services\ThresholdService;
use App\Modules\Flow\Runtime\Engine;
use App\Modules\Flow\Services\InstancePresenter;
use App\Modules\Flow\Support\Api;
use App\Modules\Flow\Support\FlowException;
use App\Modules\Flow\Support\Idempotency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** 服务间 /api/v1/internal/partner/flows/*（P2 §7.3；中间件 partner.internal，网关不对外转发） */
class InternalController extends FlowController
{
    /** POST start {company_id, role_type_code, purpose, plan_code?, membership_id?, change_id?, flow_code?, by: system|platform, operator_id?, reason?} */
    public function start(Request $r, Engine $engine, InstancePresenter $view): JsonResponse
    {
        $in = $r->validate([
            'company_id' => 'required|integer|min:0', 'role_type_code' => 'required|string|max:32', 'purpose' => 'required|string|max:16',
            'plan_code' => 'nullable|string|max:32', 'membership_id' => 'nullable|integer', 'change_id' => 'nullable|integer', 'subject_id' => 'nullable|integer',
            'flow_code' => 'nullable|string|max:48', 'by' => 'nullable|in:system,platform', 'operator_id' => 'nullable|integer', 'reason' => 'nullable|string|max:255',
        ]);
        $by = $in['by'] ?? 'system';

        return Idempotency::run($r->header('Idempotency-Key'), 'flow.internal.start', (int) $in['company_id'], function () use ($in, $by, $engine, $view) {
            $i = $engine->start($in + ['by' => $by, 'threshold' => 'skip'], ['type' => $by === 'platform' ? 'platform' : 'system', 'id' => $in['operator_id'] ?? null]);

            return Api::ok($view->brief($i), 'ok', 201);
        });
    }

    /** GET eligibility?company_id=&role_type_code=&plan_code=&purpose=&force=0 */
    public function eligibility(Request $r, ThresholdService $th): JsonResponse
    {
        $in = $r->validate(['company_id' => 'required|integer|min:0', 'role_type_code' => 'required|string|max:32', 'plan_code' => 'nullable|string|max:32', 'purpose' => 'nullable|string|max:16', 'force' => 'nullable|boolean']);

        return Api::ok($th->evaluateFor((int) $in['company_id'], $in['role_type_code'], $in['plan_code'] ?? null, $in['purpose'] ?? 'onboard', (bool) ($in['force'] ?? false)));
    }

    public function instance(string $no, InstancePresenter $view): JsonResponse
    {
        $i = DB::table('pf_instances')->where('instance_no', $no)->first() ?? throw FlowException::notFound('申请不存在');

        return Api::ok($view->brief($i));
    }
}
