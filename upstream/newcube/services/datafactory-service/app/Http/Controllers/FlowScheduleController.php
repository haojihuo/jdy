<?php

namespace App\Http\Controllers;

use App\Services\DataFactory\Cron\CronServerSyncException;
use App\Services\DataFactory\FlowScheduleService;
use App\Support\DataFactoryCompany;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * 数据流调度规则：查询与保存（供「更新规则和日志」抽屉）。
 */
class FlowScheduleController extends Controller
{
    public function show(Request $request, int $flowId, FlowScheduleService $scheduleService)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
        ]);
        $appId = (int) $validated['app_id'];
        $companyId = DataFactoryCompany::idFromRequest($request);

        try {
            $data = $scheduleService->getForFlow($appId, $flowId, $companyId);
        } catch (ModelNotFoundException) {
            return response()->json([
                'ok' => false,
                'message' => '数据流不存在或不属于当前应用',
            ], 404);
        }

        return response()->json([
            'ok' => true,
            'data' => $data,
        ]);
    }

    public function store(Request $request, int $flowId, FlowScheduleService $scheduleService)
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
            'is_enabled' => ['required', 'boolean'],
            'preset_key' => ['nullable', 'string', 'max:64'],
            'cron_expression' => ['nullable', 'string', 'max:128'],
            'max_retry' => ['nullable', 'integer', 'min:0', 'max:20'],
            'retry_on_fail' => ['nullable', 'boolean'],
            'log_retention_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
        ]);

        $appId = (int) $validated['app_id'];
        $companyId = DataFactoryCompany::idFromRequest($request);
        $operatorId = (int) ($request->user()?->getAuthIdentifier() ?? $request->header('X-Operator-Id', 0));
        $authorization = trim((string) $request->header('Authorization', ''));

        try {
            $data = $scheduleService->save(
                $appId,
                $flowId,
                $companyId,
                $operatorId > 0 ? $operatorId : null,
                $validated,
                $request->ip(),
                $authorization,
            );
        } catch (ModelNotFoundException) {
            return response()->json([
                'ok' => false,
                'message' => '数据流不存在或不属于当前应用',
            ], 404);
        } catch (ValidationException $e) {
            $first = collect($e->errors())->flatten()->first();

            return response()->json([
                'ok' => false,
                'message' => is_string($first) && $first !== '' ? $first : $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        } catch (CronServerSyncException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 502);
        }

        return response()->json([
            'ok' => true,
            'message' => "\u{5b9a}\u{65f6}\u{4efb}\u{52a1}\u{5df2}\u{4fdd}\u{5b58}",
            'data' => $data,
        ]);
    }
}
