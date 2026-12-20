<?php

namespace App\Http\Controllers;

use App\Domain\Expert\ExpertService;
use App\Domain\Expert\KnowledgeCompiler;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Presenters\ExpertPresenter;
use App\Jobs\CompileKnowledgeJob;
use App\Models\AiExpert;
use App\Models\AiExpertKnowledge;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Newcube\Nacos\Api\ApiError;

/**
 * 专家知识库：投喂、编译、重编、删除。
 *
 * 文件解析全在浏览器里做完（docx / pdf / xlsx 都有成熟的前端库），这里只收纯文本。
 * 服务端不引入任何文档解析包 —— 那类包依赖重、CVE 多，而且解析结果本来就要人
 * 过一眼，在浏览器里解析完让用户先看见正文反而更好。
 */
class ExpertKnowledgeController extends Controller
{
    use ResolvesRequestContext;

    public function __construct(
        private readonly ExpertService $experts,
        private readonly KnowledgeCompiler $compiler,
        private readonly ExpertPresenter $presenter,
    ) {}

    public function index(Request $request, int $expert): JsonResponse
    {
        $model = $this->experts->find($this->companyId($request), $expert);

        $items = $model->knowledge()->orderByDesc('id')->get();

        return response()->json([
            'data' => $items->map(fn ($k): array => $this->presenter->knowledge($k))->all(),
        ]);
    }

    public function show(Request $request, int $expert, int $knowledge): JsonResponse
    {
        $model = $this->experts->find($this->companyId($request), $expert);

        return response()->json([
            'data' => $this->presenter->knowledgeDetail($this->experts->findKnowledge($model, $knowledge)),
        ]);
    }

    public function store(Request $request, int $expert): JsonResponse
    {
        $this->requireAiCapability($request, 'experts', '只有 AI 管理员可以编辑专家库。');
        $model = $this->writable($request, $expert);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'source_type' => ['sometimes', 'string', 'in:paste,file'],
            // 几十万字的规范是常态，上限给得宽；再大的资料该拆开喂
            'raw_text' => ['required', 'string', 'min:20', 'max:2000000'],
            'file_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'oss_file_id' => ['sometimes', 'nullable', 'integer'],
            // 默认存下就编译：分两步会让人以为投喂完了，实际知识包没变
            'compile' => ['sometimes', 'boolean'],
        ]);

        $record = $this->experts->addKnowledge($model, $this->userId($request), $data);

        if ($data['compile'] ?? true) {
            $this->dispatchCompile($record);
        }

        \App\Domain\PlatformContent\ContentAudit::builtinExpert($request, $model, 'ai.expert.knowledge_add', ['after' => ['knowledge_id' => $record->id, 'chars' => mb_strlen((string) $data['raw_text'])]]); // X4 审计

        return response()->json(['data' => $this->presenter->knowledge($record->refresh())], 201);
    }

    /** 重新编译：改了正文、或者上一次只成功了一部分 */
    public function compile(Request $request, int $expert, int $knowledge): JsonResponse
    {
        $this->requireAiCapability($request, 'experts', '只有 AI 管理员可以编辑专家库。');
        $model = $this->writable($request, $expert);
        $record = $this->experts->findKnowledge($model, $knowledge);

        if ($record->status === AiExpertKnowledge::STATUS_COMPILING) {
            return ApiError::json('EXPERT_KNOWLEDGE_BUSY', 'ai.expert_knowledge_busy', 409);
        }

        if (trim((string) $record->raw_text) === '') {
            return ApiError::json('EXPERT_KNOWLEDGE_EMPTY', 'ai.expert_knowledge_empty', 422);
        }

        $this->dispatchCompile($record);
        \App\Domain\PlatformContent\ContentAudit::builtinExpert($request, $model, 'ai.expert.knowledge_compile', ['after' => ['knowledge_id' => $record->id]]); // X4 审计

        return response()->json(['data' => $this->presenter->knowledge($record->refresh())]);
    }

    public function update(Request $request, int $expert, int $knowledge): JsonResponse
    {
        $this->requireAiCapability($request, 'experts', '只有 AI 管理员可以编辑专家库。');
        $model = $this->writable($request, $expert);
        $record = $this->experts->findKnowledge($model, $knowledge);

        $data = $request->validate([
            'title' => ['sometimes', 'string', 'max:255'],
            'raw_text' => ['sometimes', 'string', 'min:20', 'max:2000000'],
            'compile' => ['sometimes', 'boolean'],
        ]);

        $record->update(array_filter([
            'title' => $data['title'] ?? null,
            'raw_text' => $data['raw_text'] ?? null,
        ], static fn ($v): bool => $v !== null));

        // 正文改了不重编，知识包还是旧的，等于没改
        if (isset($data['raw_text']) && ($data['compile'] ?? true)) {
            $this->dispatchCompile($record);
        }
        \App\Domain\PlatformContent\ContentAudit::builtinExpert($request, $model, 'ai.expert.knowledge_update', ['after' => ['knowledge_id' => $record->id, 'raw_text_changed' => isset($data['raw_text'])]]); // X4 审计

        return response()->json(['data' => $this->presenter->knowledge($record->refresh())]);
    }

    public function destroy(Request $request, int $expert, int $knowledge): JsonResponse
    {
        $this->requireAiCapability($request, 'experts', '只有 AI 管理员可以编辑专家库。');
        $model = $this->writable($request, $expert);
        $record = $this->experts->findKnowledge($model, $knowledge);
        $record->delete();

        // 删了资料，它带进来的模块必须跟着从知识包里消失，所以整体重合一版
        $this->compiler->rebuildPack($model, $this->userId($request));
        \App\Domain\PlatformContent\ContentAudit::builtinExpert($request, $model, 'ai.expert.knowledge_delete', ['before' => ['knowledge_id' => $knowledge]]); // X4 审计

        return response()->json(['data' => ['id' => $knowledge, 'deleted' => true]]);
    }

    private function writable(Request $request, int $expert): AiExpert
    {
        $model = $this->experts->find($this->companyId($request), $expert);
        $this->experts->assertWritable($model, $this->isPlatformCompany($request));

        return $model;
    }

    /**
     * 先把状态推到 compiling，再派任务。
     *
     * 顺序是刻意的：前端拿到的响应里就该是 compiling，否则它第一次轮询看到
     * 还是 pending，会以为任务没派出去。
     */
    private function dispatchCompile(AiExpertKnowledge $record): void
    {
        $record->update([
            'status' => AiExpertKnowledge::STATUS_COMPILING,
            'compile_error' => null,
        ]);

        CompileKnowledgeJob::dispatch($record->id)->afterResponse();
    }
}
