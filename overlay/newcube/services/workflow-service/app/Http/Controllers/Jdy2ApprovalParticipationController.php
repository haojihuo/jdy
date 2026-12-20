<?php

namespace App\Http\Controllers;

use App\Domain\Workflow\Runtime\ApprovalRuntimeSchema;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * jdy2 overlay 新增文件（FD8 修复 E03 P0-1）：只读内部入口——当前用户是不是某个栏目上审批流程的参与人。
 *
 *   GET /api/v1/internal/jdy2/approval/participation?system_id=&column_id=
 *     Header X-Company-Id / X-User-Id（网关按登录态填）、X-Internal-Service-Token（Jdy2InternalCallerGuard）
 *     200 {participant: bool}
 *
 * 网关 Jdy2RuntimeDefinitionRead 用它判断「审批人 / 抄送人 / 发起人」能不能只读这张表单的结构（审批详情要按结构渲染）。
 * 参与 = 这个栏目上有我发起的实例，或有分给我的任务（审批、抄送、转交、加签都是任务行）。
 * 审批引擎一行不改，不建表：表不在（这个系统没发起过流程）就是 false。
 */
class Jdy2ApprovalParticipationController extends Controller
{
    public function __construct(private readonly TenantConnectionManager $connections) {}

    public function show(Request $request): JsonResponse
    {
        if (! config('tenant.enabled')) {
            return response()->json(['participant' => false]);
        }
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $userId = (int) $request->headers->get('X-User-Id', 0);
        $systemId = (int) $request->query('system_id', 0);
        $columnId = (int) $request->query('column_id', 0);
        if ($companyId <= 0 || $userId <= 0 || $systemId <= 0 || $columnId <= 0) {
            return response()->json(['code' => 'INVALID', 'message' => 'company, user, system_id and column_id are required'], 422);
        }

        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        try {
            $this->connections->configureMysql($companyId);
            $instances = ApprovalRuntimeSchema::instancesTable($systemId);
            $tasks = ApprovalRuntimeSchema::tasksTable($systemId);
            if (! Schema::connection($conn)->hasTable($instances)) {
                return response()->json(['participant' => false]);
            }
            $hit = DB::connection($conn)->table($instances)
                ->where('column_id', $columnId)->where('initiator_id', $userId)->exists();
            if (! $hit && Schema::connection($conn)->hasTable($tasks)) {
                $hit = DB::connection($conn)->table($tasks.' as t')
                    ->join($instances.' as i', 'i.id', '=', 't.instance_id')
                    ->where('t.assignee_id', $userId)->where('i.column_id', $columnId)->exists();
            }
        } catch (Throwable $e) {
            Log::warning('jdy2.approval_participation.failed', ['company_id' => $companyId, 'system_id' => $systemId, 'error' => $e->getMessage()]);

            return response()->json(['participant' => false]);
        } finally {
            DB::purge($conn);
        }

        return response()->json(['participant' => $hit]);
    }
}
