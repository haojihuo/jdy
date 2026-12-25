<?php

namespace App\Http\Controllers;

use App\Billing\AuditLogger;
use App\Billing\Support\Api;
use App\Billing\Support\BillingException;
use App\Billing\TryRun\TryRunSandboxes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TryRunSandboxController extends Controller
{
    public function __construct(private readonly TryRunSandboxes $sandboxes, private readonly AuditLogger $audit) {}

    public function put(Request $request, int $id): JsonResponse
    {
        if (! config('billing_tryrun.enabled')) {
            throw new BillingException('FEATURE_DISABLED', '试用间登记没有开启', 403);
        }
        [$r, $created] = $this->sandboxes->register($id, $this->delegation($request));
        if ($created) {
            $this->audit->log($request, 'internal.tryrun_sandbox.put', 'company', $id, null, $r, 0, $id);
        }

        return Api::ok($r);
    }

    public function delete(Request $request, int $id): JsonResponse
    {
        [$r, $changed] = $this->sandboxes->void($id, $this->delegation($request));
        if ($changed) {
            $this->audit->log($request, 'internal.tryrun_sandbox.void', 'company', $id, null, $r, 0, $id);
        }

        return Api::ok($r);
    }

    /** 只收委托号。套餐、付款企业由计费自己定，带了就明确回错，不能忽略以后回成功 */
    private function delegation(Request $request): int
    {
        $extra = array_diff(array_keys($request->all()), ['delegation_id']);
        if ($extra !== []) {
            throw BillingException::invalid('TRYRUN_FIELD_NOT_ALLOWED', '只收 delegation_id，套餐和付款企业不能指定', ['fields' => array_values($extra)]);
        }

        return (int) $request->validate(['delegation_id' => 'required|integer|min:1'])['delegation_id'];
    }
}
