<?php

namespace App\Domain\CubeBuild;

use App\Domain\CubeBuild\Models\CubeBinding;
use App\Models\AiGenMessage;
use App\Models\AiGenSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 绑定关系变了要留痕（S11 复测 1）：绑定、解绑都记一条企业侧操作日志（jdy-log-client → 日志中心；包没装时记本地日志）。
 * 别人（只可能是企业超管）解除了某人的绑定时，在那段会话里留一句话，绑定人打开就能看到。
 * 留痕失败不影响业务。
 */
final class CubeAudit
{
    public static function bound(Request $request, CubeBinding $binding): void
    {
        self::record($request, 'cube_bind', $binding);
    }

    public static function unbound(Request $request, CubeBinding $binding, int $by, string $byName): void
    {
        self::record($request, 'cube_unbind', $binding);
        if ((int) $binding->bound_by === $by) {
            return;
        }
        try {
            $session = AiGenSession::withTrashed()->where('company_id', $binding->company_id)->find($binding->session_id);
            if ($session !== null) {
                AiGenMessage::query()->create([
                    'session_id' => $session->id,
                    'stage' => $session->stage->value,
                    'role' => 'system',
                    'is_conversation' => true,
                    'content' => '提醒：这段对话和系统（编号 '.$binding->system_app_id.'）的 AI 搭建绑定，已被'.($byName !== '' ? '「'.$byName.'」' : '企业超级管理员').'在 '.now()->format('Y-m-d H:i').' 解除。这段对话仍然只有你自己能看；这个系统可以再用 AI 搭建（会另开一段新对话）。',
                ]);
            }
        } catch (Throwable $e) {
            Log::warning('ai.cube.unbind_notice_failed', ['binding_id' => $binding->id, 'error' => (new \ReflectionClass($e))->getShortName()]);
        }
    }

    /** 会话被删时连带解除绑定（S11 第三轮）：先停掉还在跑的搭建，再删绑定，留痕 */
    public static function releaseDeletedSession(Request $request, int $companyId, int $sessionId): void
    {
        try {
            $binding = CubeBinding::query()->where('company_id', $companyId)->where('session_id', $sessionId)->first();
        } catch (\Illuminate\Database\QueryException) {
            return; // 还没迁移
        }
        if ($binding === null) {
            return;
        }
        $runs = \App\Domain\CubeBuild\Models\CubeRun::query()->where('company_id', $companyId)->where('session_id', $sessionId)->whereIn('status', \App\Domain\CubeBuild\Models\CubeRun::ACTIVE)->get();
        foreach ($runs as $run) {
            app(RunService::class)->stop($run);
        }
        CubeBinding::query()->whereKey($binding->id)->delete();
        self::record($request, 'cube_unbind_session_deleted', $binding);
    }

    /** 每天的清理里删掉会话已经不在的绑定（S11 第三轮），没有请求可挂，只记本地日志 */
    public static function prunedOrphan(CubeBinding $binding): void
    {
        Log::info('ai.cube.cube_unbind_orphan', ['company_id' => (int) $binding->company_id, 'system_app_id' => (int) $binding->system_app_id, 'session_id' => (int) $binding->session_id, 'bound_by' => (int) $binding->bound_by]);
    }

    private static function record(Request $request, string $action, CubeBinding $binding): void
    {
        $record = [
            'side' => 'tenant', 'module' => 'ai_cube', 'action' => $action, 'level' => 3,
            'target_type' => 'ai_cube_binding', 'target_id' => (string) $binding->session_id,
            'diff' => ['system_app_id' => (int) $binding->system_app_id, 'session_id' => (int) $binding->session_id, 'bound_by' => (int) $binding->bound_by],
        ];
        try {
            if (class_exists(\Jdy2\LogClient\LogClient::class)) {
                \Jdy2\LogClient\LogClient::auditRequest($request, $record);
            }
            Log::info('ai.cube.'.$action, $record['diff'] + [
                'company_id' => (int) $binding->company_id, 'by_user' => (int) $request->headers->get('X-User-Id', 0),
            ]);
        } catch (Throwable) {
            // 留痕失败不影响业务
        }
    }
}
