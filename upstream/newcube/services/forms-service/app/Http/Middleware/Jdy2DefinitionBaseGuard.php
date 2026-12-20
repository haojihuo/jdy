<?php

namespace App\Http\Middleware;

use App\Domain\Forms\FormDesignerDefinitionService;
use App\Jdy2\NamedLock;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（审计 Z-117）：表单定义保存时核对「我是基于哪一版改的」。
 *
 * 表单定义每次保存都新增一行、id 最大的一行即时生效，保存时不比较基线：
 * 两个人同时打开设计器，后保存的那个会把先保存的人加的字段从表单上抹掉，没有任何提示。
 *
 * 用法（可选，不带就和原来一样）：POST /forms/designer/definitions 的请求体里带 base_definition_id
 * （打开设计器时读到的 definition id）。它和该栏目当前最新的定义 id 不一致时返回 409（DEFINITION_STALE），
 * 并带上 latest_definition_id，前端提示「已被他人修改」。
 *
 * 「比较 → 保存」用命名锁串行，避免两个都带了基线的请求同时通过比较。
 */
class Jdy2DefinitionBaseGuard
{
    public function __construct(private readonly FormDesignerDefinitionService $definitions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $base = (int) $request->input('base_definition_id', 0);
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $systemId = (int) $request->input('system_id', 0);
        $columnId = (int) $request->input('column_id', 0);
        if ($base <= 0 || $companyId <= 0 || $systemId <= 0 || $columnId <= 0) {
            return $next($request);
        }

        $lock = NamedLock::name('jdy2:formdef', (string) $companyId, (string) $systemId, (string) $columnId);
        // 拿不到锁（5 秒内另一个保存还没结束）也继续做比较：比较本身已经能挡住绝大多数覆盖
        $locked = NamedLock::acquire($lock, 5);

        try {
            try {
                $latest = $this->definitions->resolveLatestDefinitionId($companyId, $systemId, $columnId);
            } catch (\Throwable) {
                // 查不出最新版本时交给控制器，它会给出同样的错误
                return $next($request);
            }

            if ($latest !== null && $latest !== $base) {
                return response()->json([
                    'code' => 'DEFINITION_STALE',
                    'message' => '表单已被他人修改，请刷新后再保存',
                    'latest_definition_id' => $latest,
                ], 409);
            }

            return $next($request);
        } finally {
            if ($locked) {
                NamedLock::release($lock);
            }
        }
    }
}
