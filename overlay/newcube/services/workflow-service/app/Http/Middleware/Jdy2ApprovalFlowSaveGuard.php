<?php

namespace App\Http\Middleware;

use App\Domain\Workflow\ApprovalFlowService;
use App\Jdy2\NamedLock;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（审计 Z-186）：审批流模板保存 / 新增版本的并发保护。
 *
 * 原来的问题：
 *   - 保存直接覆盖设计中版本的流程结构，两个人同时编辑，后保存的静默覆盖先保存的；
 *   - 新版本号取 max(version) + 1，没有锁，并发新建会撞唯一键返回 500。
 *
 * 现在：
 *   - POST /approval-flows 和 POST /approval-flows/versions 按「企业 + 应用 + 栏目」用命名锁串行，版本号不会再撞；
 *   - 保存时可以带 expected_updated_at（打开设计器时读到的该版本 updated_at，可选，不带就和原来一样）。
 *     它和库里当前值不一致时返回 409（APPROVAL_FLOW_STALE），前端提示「已被他人修改」。
 */
class Jdy2ApprovalFlowSaveGuard
{
    public function __construct(private readonly ApprovalFlowService $flows) {}

    public function handle(Request $request, Closure $next): Response
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $systemId = (int) $request->input('system_id', 0);
        $columnId = (int) $request->input('column_id', 0);
        if ($companyId <= 0 || $systemId <= 0 || $columnId <= 0) {
            // 缺参数由控制器自己报 422
            return $next($request);
        }

        $lock = NamedLock::name('jdy2:afsave', (string) $companyId, (string) $systemId, (string) $columnId);
        // 拿不到锁也继续：版本号撞了还是原来的 500（数据不会错），不因为加固让保存不可用
        $locked = NamedLock::acquire($lock, 5);

        try {
            $expected = trim((string) $request->input('expected_updated_at', ''));
            if ($expected !== '' && ($stale = $this->staleResponse($request, $companyId, $systemId, $columnId, $expected)) !== null) {
                return $stale;
            }

            return $next($request);
        } finally {
            if ($locked) {
                NamedLock::release($lock);
            }
        }
    }

    private function staleResponse(Request $request, int $companyId, int $systemId, int $columnId, string $expected): ?Response
    {
        try {
            $expectedTs = Carbon::parse($expected)->getTimestamp();
        } catch (\Throwable) {
            return response()->json(['message' => 'expected_updated_at is not a valid datetime'], 422);
        }

        try {
            // 和 ApprovalFlowService::save 找保存目标的办法一致：指定了 id 就是那个版本；没指定就是该栏目的设计中版本
            $id = (int) $request->input('id', 0);
            $current = null;
            if ($id > 0) {
                $current = $this->flows->getVersion($companyId, $systemId, $id);
            } else {
                foreach ($this->flows->listVersions($companyId, $systemId, $columnId) as $row) {
                    if (($row['status'] ?? '') === ApprovalFlowService::STATUS_DRAFT) {
                        $current = $row; // listVersions 按版本号倒序，第一条设计中版本就是 save 会更新的那条
                        break;
                    }
                }
            }
        } catch (\Throwable) {
            // 查不出来时交给控制器，它会给出同样的错误
            return null;
        }

        if ($current === null || empty($current['updated_at'])) {
            return null;
        }

        try {
            $currentTs = Carbon::parse((string) $current['updated_at'])->getTimestamp();
        } catch (\Throwable) {
            return null;
        }
        if ($currentTs === $expectedTs) {
            return null;
        }

        return response()->json([
            'code' => 'APPROVAL_FLOW_STALE',
            'message' => '流转设置已被他人修改，请刷新后再保存',
            'id' => (int) ($current['id'] ?? 0),
            'updated_at' => $current['updated_at'],
        ], 409);
    }
}
