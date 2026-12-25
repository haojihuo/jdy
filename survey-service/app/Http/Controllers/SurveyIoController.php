<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FindsSurveys;
use App\Models\Survey;
use App\Models\SurveyIoJob;
use App\Support\Audit\PlatformAudit;
use App\Survey\Billing\SurveyBilling;
use App\Survey\CodeGenerator;
use App\Survey\Io\ExportFile;
use App\Survey\Io\IoException;
use App\Survey\Io\QuestionImporter;
use App\Survey\Io\QuestionSheet;
use App\Survey\SchemaNormalizer;
use App\Survey\SurveyPresenter;
use App\Survey\SurveyRev;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * 题目导入导出（契约 product/68）。xlsx 在浏览器里解析，这里只收格子文字，从头检查；
 * 导入只写草稿，发布之前不影响正在收集的问卷。
 */
class SurveyIoController extends Controller
{
    use FindsSurveys;

    public function __construct(private readonly QuestionImporter $importer, private readonly SchemaNormalizer $normalizer) {}

    public function template(Request $request): BinaryFileResponse
    {
        $this->assertOn();
        $sample = $request->boolean('sample');
        $path = ExportFile::path('template');
        QuestionSheet::write($path, $sample ? QuestionSheet::sample() : [], $sample
            ? ['问卷标题' => '示例：客户满意度调查', '开头说明' => '大约需要 2 分钟', '结束语' => '感谢您的参与！', '考试模式' => '否'] : []);

        return ExportFile::download($path, $sample ? '问卷题目模板（带示例）.xlsx' : '问卷题目模板.xlsx');
    }

    public function exportQuestions(Request $request, int $id): BinaryFileResponse
    {
        $this->assertOn();
        $survey = $this->findManageable($request, $id);
        $answers = $request->boolean('answers');
        $path = ExportFile::path('questions-'.$survey->id);
        QuestionSheet::write($path, QuestionSheet::rows($survey->schema, $survey->id), QuestionSheet::info($survey->schema), $answers);
        PlatformAudit::record($request, 'survey.questions.export', 'survey', (string) $survey->id,
            ['count' => count($survey->schema['questions'] ?? []), 'with_answers' => $answers], null, 3, 'tenant');

        return ExportFile::download($path, $survey->title.'-题目-'.date('Ymd').'.xlsx');
    }

    /** 只检查，不写库 */
    public function preview(Request $request): JsonResponse
    {
        $this->assertOn();
        $in = $this->input($request);
        $survey = $this->target($request, $in);
        $r = $this->importer->build($in, $survey);

        return response()->json(['data' => $r['preview'] + ['rev' => $survey === null ? null : SurveyRev::of($survey)]]);
    }

    public function commit(Request $request, CodeGenerator $codes): JsonResponse
    {
        $this->assertOn();
        $in = $this->input($request);
        $extra = $request->validate([
            'client_token' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{16,64}$/'],
            'accept_renames' => ['nullable', 'boolean'],
            'base_rev' => [$in['mode'] === 'new' ? 'nullable' : 'required', 'string', 'max:64'],
        ]);
        $companyId = $this->companyId($request);
        $survey = $this->target($request, $in);
        $hash = hash('sha256', $this->userId($request).'|'.SurveyRev::hash($in));
        if (($again = $this->replay($companyId, $extra['client_token'], $hash)) !== null) {
            return $again;
        }
        if ($survey === null) {
            app(SurveyBilling::class)->assertCanCreate($companyId, $this->userId($request));
        }

        try {
            [$survey, $job] = DB::transaction(function () use ($request, $in, $extra, $companyId, $survey, $hash, $codes): array {
                // 先占住 client_token（唯一索引）：连点两次时，后到的等前一个写完再撞唯一键，走重放，不会导两遍
                $job = SurveyIoJob::query()->create([
                    'job_no' => bin2hex(random_bytes(16)), 'company_id' => $companyId, 'survey_id' => $survey?->id, 'mode' => $in['mode'],
                    'client_token' => $extra['client_token'], 'request_hash' => $hash, 'file_name' => mb_substr($in['file_name'], 0, 200),
                    'created_by' => $this->userId($request), 'created_by_name' => mb_substr((string) $request->attributes->get('user_name'), 0, 100),
                ]);
                if ($survey !== null) {
                    $survey = $this->lockSurvey($survey);
                    if (($rev = SurveyRev::of($survey)) !== $extra['base_rev']) {
                        throw new IoException('SURVEY_EDIT_CONFLICT', '检查之后这份问卷又改过了，请重新检查一遍再导入', 409, ['rev' => $rev]);
                    }
                    $mode = QuestionImporter::modes($survey, $survey->responses()->exists())[$in['mode']];
                    if (! $mode['ok']) {
                        throw new IoException('SURVEY_IMPORT_MODE', $mode['reason']);
                    }
                }
                $r = $this->importer->build($in, $survey);
                if ($r['schema'] === null) {
                    throw new IoException('SURVEY_IMPORT_INVALID', '还有 '.count($r['preview']['errors']).' 处错误，改好再导入', 422, $r['preview']);
                }
                if ($r['renames'] !== [] && ! ($extra['accept_renames'] ?? false)) {
                    throw new IoException('SURVEY_IMPORT_RENAME', '已有答卷，这次改了选项的文字，请先确认', 409, ['renames' => $r['renames']]);
                }
                $before = $survey?->schema;
                if ($survey === null) {
                    $survey = Survey::query()->create([
                        'company_id' => $companyId, 'code' => $codes->generate(), 'title' => $r['schema']['title'], 'status' => Survey::STATUS_DRAFT,
                        'schema' => $r['schema'], 'settings' => $this->normalizer->defaultSettings(),
                        'owner_id' => $this->userId($request), 'owner_name' => $request->attributes->get('user_name'),
                    ]);
                } else {
                    $survey->schema = $r['schema'];
                    $survey->title = $r['schema']['title'];
                    $survey->save();
                }
                $job->fill([
                    'survey_id' => $survey->id, 'counts' => ['questions' => $r['count'], 'warnings' => count($r['preview']['warnings'])],
                    'before_schema' => $before, 'after_rev' => SurveyRev::ofSchema($r['schema']),
                ])->save();

                return [$survey, $job];
            });
        } catch (UniqueConstraintViolationException $e) {
            return $this->replay($companyId, $extra['client_token'], $hash) ?? throw $e;
        }
        PlatformAudit::record($request, 'survey.questions.import', 'survey', (string) $survey->id,
            ['mode' => $in['mode'], 'count' => $job->counts['questions'], 'job_no' => $job->job_no], null, 3, 'tenant');

        return $this->done($survey, $job, false, 201);
    }

    /** 撤销最近一次导入：草稿恢复成导入前的样子。已经发布出去的不动 */
    public function undo(Request $request, int $id): JsonResponse
    {
        $this->assertOn();
        $survey = $this->findManageable($request, $id);
        $data = $request->validate(['job_no' => ['required', 'string', 'max:32'], 'force' => ['nullable', 'boolean']]);
        $survey = DB::transaction(function () use ($request, $survey, $data): Survey {
            $survey = $this->lockSurvey($survey);
            $job = $this->lastJob($survey);
            if ($job === null || ! hash_equals($job->job_no, $data['job_no'])) {
                throw new IoException('SURVEY_UNDO_GONE', '没有可以撤销的导入（可能已经撤销过，或后来又导入过）', 404);
            }
            if (! ($data['force'] ?? false)) {
                if (SurveyRev::ofSchema($survey->schema) !== $job->after_rev) {
                    throw new IoException('SURVEY_UNDO_CHANGED', '导入以后又改过题目，撤销会把这些修改一起丢掉', 409, ['reason' => 'edited']);
                }
                if ($survey->published_schema !== null && SurveyRev::ofSchema($survey->published_schema) === $job->after_rev) {
                    throw new IoException('SURVEY_UNDO_CHANGED', '导入的题目已经发布。撤销只恢复草稿，对外的问卷要再发布一次才会变', 409, ['reason' => 'published']);
                }
            }
            $survey->schema = $job->before_schema;
            $survey->title = $job->before_schema['title'];
            $survey->save();
            $job->fill(['undone_at' => now(), 'undone_by' => $this->userId($request)])->save();

            return $survey;
        });
        PlatformAudit::record($request, 'survey.questions.import_undo', 'survey', (string) $survey->id, ['job_no' => $data['job_no']], null, 3, 'tenant');

        return response()->json(['data' => SurveyPresenter::full($survey, true) + ['last_import' => null]]);
    }

    /** 编辑页的撤销提示条用 @return array<string, mixed>|null */
    public static function lastImport(Survey $survey): ?array
    {
        $job = config('survey.import_enabled') ? self::lastJob($survey) : null;

        return $job === null ? null : [
            'job_no' => $job->job_no, 'mode' => $job->mode, 'count' => $job->counts['questions'] ?? 0,
            'at' => $job->created_at?->toDateTimeString(), 'by' => $job->created_by_name, 'changed' => SurveyRev::ofSchema($survey->schema) !== $job->after_rev,
        ];
    }

    // ------------------------------------------------------------------

    /** 最近一次导入；已经撤销过，或它是新建问卷（没有「导入前」），都算没有 */
    private static function lastJob(Survey $survey): ?SurveyIoJob
    {
        $job = SurveyIoJob::query()->where('survey_id', $survey->id)->where('company_id', $survey->company_id)->orderByDesc('id')->first();

        return $job === null || $job->undone_at !== null || $job->before_schema === null ? null : $job;
    }

    /** 关着时像没有这个接口一样 */
    private function assertOn(): void
    {
        if (! config('survey.import_enabled')) {
            throw new NotFoundHttpException('题目导入导出暂未开放');
        }
    }

    /** @return array<string, mixed> 只留认得的字段，也用来算「内容有没有变」 */
    private function input(Request $request): array
    {
        $request->validate([
            'mode' => ['required', 'in:'.implode(',', QuestionImporter::MODES)],
            'survey_id' => ['nullable', 'integer', 'min:1'],
            'file_name' => ['nullable', 'string', 'max:255'],
            'questions' => ['required', 'array'],
            'info' => ['nullable', 'array'],
            'unsupported' => ['nullable', 'array', 'max:'.QuestionImporter::MAX_ROWS],
        ]);

        return ['mode' => $request->input('mode'), 'survey_id' => (int) $request->input('survey_id'), 'file_name' => (string) $request->input('file_name')]
            + $request->only(['questions', 'info', 'unsupported']);
    }

    /** @param  array<string, mixed>  $in */
    private function target(Request $request, array $in): ?Survey
    {
        if ($in['mode'] === 'new') {
            return null;
        }

        return $this->findManageable($request, $in['survey_id']);
    }

    private function replay(int $companyId, string $token, string $hash): ?JsonResponse
    {
        $job = SurveyIoJob::query()->where('company_id', $companyId)->where('client_token', $token)->first();
        if ($job === null) {
            return null;
        }
        $survey = $job->survey_id === null ? null : Survey::query()->where('company_id', $companyId)->find($job->survey_id);
        if (! hash_equals($job->request_hash, $hash) || $survey === null) {
            throw new IoException('SURVEY_IMPORT_TOKEN', '这次导入已经提交过了，请重新选择文件', 409);
        }

        return $this->done($survey, $job, true, 200);
    }

    private function done(Survey $survey, SurveyIoJob $job, bool $replayed, int $status): JsonResponse
    {
        return response()->json(['data' => [
            'survey_id' => $survey->id, 'job_no' => $job->job_no, 'count' => $job->counts['questions'] ?? 0,
            'rev' => SurveyRev::of($survey), 'replayed' => $replayed,
        ]], $status);
    }
}
