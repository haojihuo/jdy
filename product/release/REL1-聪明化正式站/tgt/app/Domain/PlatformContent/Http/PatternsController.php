<?php

namespace App\Domain\PlatformContent\Http;

use App\Domain\PlatformContent\ContentAudit;
use App\Domain\PlatformContent\ContentException;
use App\Domain\PlatformContent\PatternAdminService;
use App\Http\Controllers\Controller;
use App\Models\AiPattern;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 平台后台 X4：sys-ai-patterns（审批流 / 打印骨架模式库）。前缀 /api/v1/ai/platform-content/patterns。
 * 影响全体企业的在线修改（A4 §2.4 C 类 L2）：写操作必须带 reason，记审计。
 */
class PatternsController extends Controller
{
    use PlatformAdminGate;

    public function __construct(private readonly PatternAdminService $patterns) {}

    public function index(Request $request): JsonResponse
    {
        return $this->guard($request, function () use ($request) {
            $kind = $request->query('kind');

            return $this->patterns->listing(is_string($kind) ? $kind : null);
        });
    }

    /** 只校验不保存（页面「校验」按钮） */
    public function validateOnly(Request $request): JsonResponse
    {
        return $this->guard($request, function () use ($request) {
            $errors = $this->patterns->validate($request->all());

            return ['ok' => $errors === [], 'errors' => $errors];
        });
    }

    public function store(Request $request): JsonResponse
    {
        return $this->guard($request, function () use ($request) {
            $reason = $this->reason($request);
            $p = $this->patterns->create($this->body($request));
            ContentAudit::record($request, 'ai.pattern.create', $this->target($p) + ['reason' => $reason, 'diff' => ['after' => $this->digest($p->toArray())]]);

            return $this->patterns->present($p);
        }, 201);
    }

    public function update(Request $request, int $pattern): JsonResponse
    {
        return $this->guard($request, function () use ($request, $pattern) {
            $reason = $this->reason($request);
            [$p, $before] = $this->patterns->update($this->patterns->find($pattern), $this->body($request));
            ContentAudit::record($request, 'ai.pattern.update', $this->target($p) + ['reason' => $reason, 'diff' => ['before' => $this->digest($before), 'after' => $this->digest($p->toArray())]]);

            return $this->patterns->present($p);
        });
    }

    public function destroy(Request $request, int $pattern): JsonResponse
    {
        return $this->guard($request, function () use ($request, $pattern) {
            $reason = $this->reason($request);
            $p = $this->patterns->find($pattern);
            $before = $this->digest($p->toArray());
            $this->patterns->delete($p);
            ContentAudit::record($request, 'ai.pattern.delete', $this->target($p) + ['reason' => $reason, 'diff' => ['before' => $before]]);

            return ['deleted' => true];
        });
    }

    public function resetBuiltin(Request $request, int $pattern): JsonResponse
    {
        return $this->guard($request, function () use ($request, $pattern) {
            $reason = $this->reason($request);
            $p = $this->patterns->find($pattern);
            $before = $this->digest($p->toArray());
            $p = $this->patterns->resetBuiltin($p);
            ContentAudit::record($request, 'ai.pattern.reset_builtin', $this->target($p) + ['reason' => $reason, 'diff' => ['before' => $before, 'after' => $this->digest($p->toArray())]]);

            return $this->patterns->present($p);
        });
    }

    /** @return array<string, mixed> */
    private function body(Request $request): array
    {
        return $request->only(['kind', 'code', 'name', 'category', 'description', 'skeleton_json', 'param_schema', 'keywords', 'sort_order', 'is_active']);
    }

    private function reason(Request $request): string
    {
        $reason = trim((string) $request->input('reason', ''));
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new ContentException(422, 'REASON_REQUIRED', '模式库对所有企业生效，修改必须写明原因（不超过 500 字）。');
        }

        return mb_substr($reason, 0, 200);
    }

    /** @return array<string, mixed> */
    private function target(AiPattern $p): array
    {
        return ['target_type' => 'ai_pattern', 'target_id' => $p->kind.':'.$p->code, 'target_name' => mb_substr((string) $p->name, 0, 100)];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function digest(array $row): array
    {
        $skeleton = $row['skeleton_json'] ?? null;

        return [
            'name' => $row['name'] ?? null,
            'category' => $row['category'] ?? null,
            'is_active' => $row['is_active'] ?? null,
            'sort_order' => $row['sort_order'] ?? null,
            'skeleton_sha1' => substr(sha1((string) json_encode($skeleton, JSON_UNESCAPED_UNICODE)), 0, 12),
        ];
    }

    /** @param callable(): mixed $fn */
    private function guard(Request $request, callable $fn, int $status = 200): JsonResponse
    {
        try {
            $this->assertPlatformAdmin($request);

            return response()->json(['data' => $fn()], $status);
        } catch (ContentException $e) {
            return $e->toResponse();
        }
    }
}
