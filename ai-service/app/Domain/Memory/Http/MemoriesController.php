<?php

namespace App\Domain\Memory\Http;

use App\Domain\Memory\Memory;
use App\Domain\Memory\MemoryService;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Controllers\Controller;
use App\Http\Support\SessionOwner;
use App\Models\AiGenSession;
use Illuminate\Http\Exceptions\HttpResponseException;
use Newcube\Nacos\Api\ApiError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * 记忆库（契约 30 · 2.6）。企业级的写入要 AI 管理员；会话级的写入要能编辑会话（AI 工作台的编辑权限），且会话必须是本企业的。
 * R1：会话级记忆只给会话创建人（读、写、删都是）；企业级记忆全企业共用，改它要「AI 专家库与生成规则维护」（企业超管默认有）。
 */
class MemoriesController extends Controller
{
    use ResolvesRequestContext;

    private const NEED_ADMIN = '整个企业都生效的记忆，只有 AI 管理员可以改。';

    private const NEED_WRITE = '当前账号只有查看权限，不能改记忆。请联系企业管理员开通编辑权限。';

    public function __construct(private readonly MemoryService $memories) {}

    public function index(Request $request): JsonResponse
    {
        $session = $this->session($request, (int) $request->query('session', 0));

        return response()->json(['data' => $this->memories->list($this->companyId($request), $session)
            ->map(static fn (Memory $m): array => $m->toView())->values()->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'scope' => ['required', 'string', 'in:company,session'],
            'session_id' => ['required_if:scope,session', 'nullable', 'integer', 'min:1'],
            'content' => ['required', 'string', 'max:'.MemoryService::MAX_LENGTH],
        ], ['content.max' => '一条记忆最多 '.MemoryService::MAX_LENGTH.' 个字，请写短一些，或分成几条。', 'content.required' => '请写下要记住的内容。']);
        $this->authorizeScope($request, (string) $data['scope']);
        $session = $data['scope'] === Memory::SCOPE_SESSION ? $this->session($request, (int) $data['session_id']) : null;

        return $this->guard(fn () => response()->json(['data' => $this->memories
            ->create($this->companyId($request), (string) $data['scope'], $session, (string) $data['content'], $this->userId($request))->toView()], 201));
    }

    public function update(Request $request, int $memory): JsonResponse
    {
        $model = $this->find($request, $memory);
        if ($model === null) {
            return $this->notFound();
        }
        $this->authorizeScope($request, $model->scope);
        $data = $request->validate([
            'content' => ['sometimes', 'required', 'string', 'max:'.MemoryService::MAX_LENGTH],
            'enabled' => ['sometimes', 'boolean'],
        ], ['content.max' => '一条记忆最多 '.MemoryService::MAX_LENGTH.' 个字，请写短一些，或分成几条。']);

        return $this->guard(fn () => response()->json(['data' => $this->memories->update($model, $data, $this->userId($request))->toView()]));
    }

    public function destroy(Request $request, int $memory): JsonResponse
    {
        $model = $this->find($request, $memory);
        if ($model === null) {
            return $this->notFound();
        }
        $this->authorizeScope($request, $model->scope);
        $this->memories->delete($model);

        return response()->json(['data' => ['deleted' => true]]);
    }

    private function authorizeScope(Request $request, string $scope): void
    {
        $scope === Memory::SCOPE_COMPANY
            ? $this->requireAiCapability($request, 'experts', self::NEED_ADMIN)
            : $this->requireAiCapability($request, 'write', self::NEED_WRITE);
    }

    private function session(Request $request, int $id): ?AiGenSession
    {
        if ($id <= 0) {
            return null;
        }
        // R1：会话只给创建人。别人的会话跟不存在一样（同样的 404）
        if (SessionOwner::othersSession($this->companyId($request), $this->userId($request), $id)) {
            throw new HttpResponseException(ApiError::json('SESSION_NOT_FOUND', 'ai.session_not_found', 404));
        }

        return $this->findSession($request, $id);
    }

    /** 会话级记忆跟着会话走：别人会话里的记忆跟不存在一样（R1 复测 G1）。企业级记忆不受影响 */
    private function find(Request $request, int $id): ?Memory
    {
        $model = Memory::query()->where('company_id', $this->companyId($request))->whereKey($id)->first();
        if ($model !== null && $model->scope === Memory::SCOPE_SESSION
            && ((int) $model->session_id <= 0 || SessionOwner::othersSession($this->companyId($request), $this->userId($request), (int) $model->session_id))) {
            return null;
        }

        return $model;
    }

    /** @param callable(): JsonResponse $fn */
    private function guard(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (InvalidArgumentException $e) {
            return response()->json(['code' => 'AI_MEMORY_INVALID', 'message' => $e->getMessage()], 422);
        }
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['code' => 'NOT_FOUND', 'message' => '没有找到这条记忆，可能已经被删掉了。'], 404);
    }
}
