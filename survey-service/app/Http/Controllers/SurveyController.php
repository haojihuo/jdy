<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FindsSurveys;
use App\Models\Survey;
use App\Survey\CodeGenerator;
use App\Survey\ExamScorer;
use App\Survey\SchemaNormalizer;
use App\Survey\Io\IoException;
use App\Survey\SurveyPresenter;
use App\Survey\SurveyRev;
use App\Survey\VersionBook;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

class SurveyController extends Controller
{
    use FindsSurveys;

    public function __construct(
        private readonly SchemaNormalizer $normalizer,
        private readonly CodeGenerator $codes,
    ) {}

    /** 我是谁：等级、能否管全部 */
    public function me(Request $request): JsonResponse
    {
        return response()->json(['data' => [
            'user_id' => $this->userId($request),
            'user_name' => $request->attributes->get('user_name'),
            'level' => $request->attributes->get('level'),
            'can_manage_all' => $this->isAdmin($request),
            // R1：能不能进「问卷管理」（管理员权限配置 → AI 应用权限 → 问卷管理）
            'can_manage' => app(\App\Survey\PlatformProbe::class)->canManageSurveys((int) $request->attributes->get('company_id', 0), $this->userId($request)),
            'public_base' => config('survey.public_base'),
            'max_file_mb' => config('survey.max_file_mb'),
            'features' => ['import' => (bool) config('survey.import_enabled'), 'export_v2' => (bool) config('survey.export_v2_enabled')],
        ]]);
    }

    public function index(Request $request): JsonResponse
    {
        $q = Survey::query()->where('company_id', $this->companyId($request));
        if (! $this->isAdmin($request) || $request->query('scope') === 'mine') {
            $q->where('owner_id', $this->userId($request));
        }
        $status = (string) $request->query('status', '');
        if (in_array($status, Survey::STATUSES, true)) {
            $q->where('status', $status);
        }
        $kw = trim((string) $request->query('keyword', ''));
        if ($kw !== '') {
            $q->where('title', 'like', '%'.addcslashes($kw, '%_\\').'%');
        }
        $perPage = max(1, min(100, (int) $request->query('page_size', 20)));
        $p = $q->orderByDesc('updated_at')->paginate($perPage);

        return response()->json([
            'data' => $p->getCollection()->map(fn (Survey $s) => SurveyPresenter::brief($s, $this->canManage($request, $s)))->values(),
            'meta' => ['total' => $p->total(), 'page' => $p->currentPage(), 'page_size' => $perPage, 'last_page' => $p->lastPage()],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:200'],
            'schema' => ['nullable', 'array'],
            'settings' => ['nullable', 'array'],
        ]);
        $schema = is_array($data['schema'] ?? null)
            ? $this->normalizer->normalizeSchema($data['schema'] + ['title' => $data['title'] ?? ($data['schema']['title'] ?? '')])
            : $this->normalizer->blankSchema(trim((string) ($data['title'] ?? '')) ?: '未命名问卷');
        $settings = $this->normalizer->normalizeSettings(is_array($data['settings'] ?? null) ? $data['settings'] : []);
        // 套餐的问卷数（max_surveys）：不够回 billing 原文 402
        app(\App\Survey\Billing\SurveyBilling::class)->assertCanCreate($this->companyId($request), $this->userId($request));

        $survey = Survey::query()->create([
            'company_id' => $this->companyId($request),
            'code' => $this->codes->generate(),
            'title' => $schema['title'],
            'status' => Survey::STATUS_DRAFT,
            'schema' => $schema,
            'settings' => $settings,
            'owner_id' => $this->userId($request),
            'owner_name' => $request->attributes->get('user_name'),
        ]);

        return response()->json(['data' => SurveyPresenter::full($survey, true)], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $survey = $this->findManageable($request, $id);

        return response()->json(['data' => SurveyPresenter::full($survey, true) + ['last_import' => SurveyIoController::lastImport($survey)]]);
    }

    /** 保存草稿（schema）和 / 或 行为设置（settings）；settings 即时生效，schema 要发布才对外 */
    public function update(Request $request, int $id): JsonResponse
    {
        $survey = $this->findManageable($request, $id);
        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:200'],
            'schema' => ['nullable', 'array'],
            'settings' => ['nullable', 'array'],
            'base_rev' => ['nullable', 'string', 'max:64'],
        ]);
        $survey = DB::transaction(fn () => $this->saveDraft($this->lockSurvey($survey), $data));

        return response()->json(['data' => SurveyPresenter::full($survey, true)]);
    }

    /** @param  array<string, mixed>  $data */
    private function saveDraft(Survey $survey, array $data): Survey
    {
        $rev = SurveyRev::of($survey);
        if (is_array($data['schema'] ?? null)) {
            $schema = $this->normalizer->normalizeSchema($data['schema']);
            $survey->schema = $schema;
            $survey->title = $schema['title'];
        } elseif (isset($data['title']) && trim($data['title']) !== '') {
            $schema = $survey->schema;
            $schema['title'] = mb_substr(trim($data['title']), 0, 200);
            $survey->schema = $schema;
            $survey->title = $schema['title'];
        }
        if (is_array($data['settings'] ?? null)) {
            $survey->settings = $this->normalizer->normalizeSettings($data['settings']);
        }
        // 带了版本号就核对：编辑页会自动保存整份题目，不核对的话两个窗口会互相盖掉。
        // 内容和现在一模一样的放行：多半是上次存成功了、但浏览器没收到回话又存一遍
        if (isset($data['base_rev']) && $data['base_rev'] !== $rev && SurveyRev::of($survey) !== $rev) {
            throw new IoException('SURVEY_EDIT_CONFLICT', '这份问卷在别处改过了，请刷新后再改', 409, ['rev' => $rev]);
        }
        $survey->save();

        return $survey;
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $survey = $this->findManageable($request, $id);
        $survey->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function copy(Request $request, int $id): JsonResponse
    {
        $src = $this->findManageable($request, $id);
        $schema = $src->schema;
        $schema['title'] = mb_substr($schema['title'].'（副本）', 0, 200);
        app(\App\Survey\Billing\SurveyBilling::class)->assertCanCreate((int) $src->company_id, $this->userId($request));
        $copy = Survey::query()->create([
            'company_id' => $src->company_id,
            'code' => $this->codes->generate(),
            'title' => $schema['title'],
            'status' => Survey::STATUS_DRAFT,
            'schema' => $schema,
            'settings' => $src->settings,
            'owner_id' => $this->userId($request),
            'owner_name' => $request->attributes->get('user_name'),
        ]);

        return response()->json(['data' => SurveyPresenter::full($copy, true)], 201);
    }

    /** 发布：草稿快照为发布版，版本 +1，状态 published */
    public function publish(Request $request, int $id): JsonResponse
    {
        $survey = $this->findManageable($request, $id);
        $answerable = array_filter($survey->schema['questions'] ?? [], fn ($q) => ! in_array($q['type'], ['section', 'pagebreak'], true));
        if ($answerable === []) {
            throw new HttpException(422, '至少添加一道题目再发布');
        }
        $survey = DB::transaction(function () use ($survey, $request): Survey {
            $survey = $this->lockSurvey($survey);
            VersionBook::keep($survey, null);   // 上一版还没留底的先补上，不然这里一覆盖就没了
            $survey->published_schema = $survey->schema;
            $survey->published_version = $survey->published_version + 1;
            $survey->status = Survey::STATUS_PUBLISHED;
            $survey->published_at = now();
            $survey->save();
            VersionBook::keep($survey, $this->userId($request));

            return $survey;
        });

        return response()->json(['data' => SurveyPresenter::full($survey, true), 'warnings' => self::publishWarnings($survey)]);
    }

    /**
     * 发布时的提示（不阻止发布）。审计 Z-054：考试是否强制登录还没定，先把「这样设置成绩不可靠」如实告诉发布人。
     *
     * @return list<array{code: string, message: string}>
     */
    public static function publishWarnings(Survey $survey): array
    {
        $schema = $survey->published_schema ?? [];
        if (! ExamScorer::enabled($schema)) {
            return [];
        }
        $out = [];
        $reliable = $survey->requiresLogin() && (string) ($survey->settings['limit_per'] ?? 'none') === 'user';
        if (! $reliable) {
            $out[] = ['code' => 'EXAM_NOT_LOGIN_LIMITED', 'message' => '这场考试没有同时设置「需登录」和「每个用户限填一次」：匿名或不限次的考试无法可靠限制重考和限时，成绩仅供参考'];
            if ((string) ($schema['exam']['reveal'] ?? 'score') === 'answers') {
                $out[] = ['code' => 'EXAM_ANSWERS_HIDDEN', 'message' => '「交卷后显示答案解析」在这种设置下不会生效（只显示分数），否则考生看完答案可以换设备重考'];
            }
        }

        return $out;
    }

    public function pause(Request $request, int $id): JsonResponse
    {
        return $this->transition($request, $id, Survey::STATUS_PAUSED, [Survey::STATUS_PUBLISHED]);
    }

    public function resume(Request $request, int $id): JsonResponse
    {
        return $this->transition($request, $id, Survey::STATUS_PUBLISHED, [Survey::STATUS_PAUSED, Survey::STATUS_ENDED]);
    }

    public function end(Request $request, int $id): JsonResponse
    {
        return $this->transition($request, $id, Survey::STATUS_ENDED, [Survey::STATUS_PUBLISHED, Survey::STATUS_PAUSED]);
    }

    /** 分享二维码 PNG（内容 = 短链） */
    public function qrcode(Request $request, int $id): Response
    {
        $survey = $this->findManageable($request, $id);
        $size = max(120, min(1024, (int) $request->query('size', 360)));
        $options = new QROptions([
            'version' => QRCode::VERSION_AUTO,
            'eccLevel' => EccLevel::M,
            'outputType' => QROutputInterface::GDIMAGE_PNG,
            'outputBase64' => false,
            'scale' => max(2, (int) floor($size / 33)),
            'addQuietzone' => true,
            'quietzoneSize' => 2,
            'imageTransparent' => false,
        ]);
        $png = (new QRCode($options))->render($survey->shareUrl());

        return response($png, 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, max-age=300',
            'Content-Disposition' => 'inline; filename="survey-'.$survey->code.'.png"',
        ]);
    }

    /** @param  list<string>  $from */
    private function transition(Request $request, int $id, string $to, array $from): JsonResponse
    {
        $survey = $this->findManageable($request, $id);
        if (! in_array($survey->status, $from, true)) {
            throw new HttpException(422, '当前状态不允许该操作');
        }
        if ($to === Survey::STATUS_PUBLISHED && $survey->published_schema === null) {
            throw new HttpException(422, '问卷还没有发布过');
        }
        $survey->status = $to;
        $survey->save();

        return response()->json(['data' => SurveyPresenter::full($survey, true)]);
    }
}
