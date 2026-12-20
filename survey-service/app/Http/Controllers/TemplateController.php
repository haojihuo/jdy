<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FindsSurveys;
use App\Models\Survey;
use App\Models\SurveyTemplate;
use App\Survey\CodeGenerator;
use App\Survey\QuestionType;
use App\Survey\SchemaNormalizer;
use App\Survey\SurveyPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class TemplateController extends Controller
{
    use FindsSurveys;

    public function __construct(
        private readonly SchemaNormalizer $normalizer,
        private readonly CodeGenerator $codes,
    ) {}

    /** 内置模板 + 平台模板（平台后台 X5：is_platform）+ 本企业模板 */
    public function index(Request $request): JsonResponse
    {
        $items = SurveyTemplate::query()
            ->where(fn ($q) => $q->where('company_id', 0)->orWhere('company_id', $this->companyId($request))->orWhere('is_platform', true))
            ->orderBy('company_id')->orderByDesc('use_count')->orderBy('id')
            ->get()
            ->map(fn (SurveyTemplate $t) => $this->brief($t, $request));

        return response()->json(['data' => $items->values()]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $t = $this->find($request, $id);

        return response()->json(['data' => $this->brief($t, $request) + ['schema' => $t->schema, 'settings' => $t->settings]]);
    }

    /** 用模板建问卷 */
    public function use(Request $request, int $id): JsonResponse
    {
        $t = $this->find($request, $id);
        $title = trim((string) $request->input('title', ''));
        $schema = $t->schema;
        if ($title !== '') {
            $schema['title'] = mb_substr($title, 0, 200);
        }
        $schema = $this->normalizer->normalizeSchema($schema);
        app(\App\Survey\Billing\SurveyBilling::class)->assertCanCreate($this->companyId($request), $this->userId($request));
        $survey = Survey::query()->create([
            'company_id' => $this->companyId($request),
            'code' => $this->codes->generate(),
            'title' => $schema['title'],
            'status' => Survey::STATUS_DRAFT,
            'schema' => $schema,
            'settings' => $this->normalizer->normalizeSettings($t->settings),
            'owner_id' => $this->userId($request),
            'owner_name' => $request->attributes->get('user_name'),
        ]);
        $t->increment('use_count');

        return response()->json(['data' => SurveyPresenter::full($survey, true)], 201);
    }

    /** 把问卷另存为本企业模板 */
    public function saveFromSurvey(Request $request, int $id): JsonResponse
    {
        $survey = $this->findManageable($request, $id);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:500'],
            'category' => ['nullable', 'string', 'max:40'],
        ]);
        $count = SurveyTemplate::query()->where('company_id', $survey->company_id)->count();
        if ($count >= 200) {
            throw new HttpException(422, '企业模板最多 200 个');
        }
        $t = SurveyTemplate::query()->create([
            'company_id' => $survey->company_id,
            'name' => $data['name'],
            'category' => $data['category'] ?? 'custom',
            'description' => $data['description'] ?? null,
            'color' => $survey->schema['theme']['color'] ?? '#4f6bff',
            'schema' => $survey->schema,
            'settings' => $survey->settings,
            'question_count' => count(array_filter($survey->schema['questions'] ?? [], fn ($q) => QuestionType::isAnswerable($q['type']))),
            'creator_id' => $this->userId($request),
        ]);

        return response()->json(['data' => $this->brief($t, $request)], 201);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $t = $this->find($request, $id);
        if ($t->isSharedFor($this->companyId($request))) {
            throw new HttpException(403, '内置模板不能删除');
        }
        if ($t->is_platform) {
            throw new HttpException(409, '这个模板已发布为平台模板，先在平台后台下架再删');
        }
        if (! $this->isAdmin($request) && $t->creator_id !== $this->userId($request)) {
            throw new HttpException(403, '只能删除自己创建的模板');
        }
        $t->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    private function find(Request $request, int $id): SurveyTemplate
    {
        $t = SurveyTemplate::query()
            ->where(fn ($q) => $q->where('company_id', 0)->orWhere('company_id', $this->companyId($request))->orWhere('is_platform', true))
            ->find($id);
        if ($t === null) {
            throw new NotFoundHttpException('模板不存在');
        }

        return $t;
    }

    /** @return array<string, mixed> */
    private function brief(SurveyTemplate $t, Request $request): array
    {
        return [
            'id' => $t->id,
            'name' => $t->name,
            'category' => $t->category,
            'description' => $t->description,
            'color' => $t->color,
            // 别的企业看平台模板和内置模板一样：只读（前端按 builtin 显示，不用改）
            'builtin' => $t->isSharedFor($this->companyId($request)),
            'platform' => (bool) $t->is_platform,
            'question_count' => $t->question_count,
            'use_count' => $t->use_count,
            'can_delete' => ! $t->isSharedFor($this->companyId($request)) && ! $t->is_platform && ($this->isAdmin($request) || $t->creator_id === $this->userId($request)),
            'created_at' => $t->created_at?->toDateTimeString(),
        ];
    }
}
