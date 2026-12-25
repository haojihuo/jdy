<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FindsSurveys;
use App\Models\SurveyFile;
use App\Models\SurveyResponse;
use App\Support\Audit\PlatformAudit;
use App\Survey\Io\ExportFile;
use App\Survey\Io\FileLink;
use App\Survey\Io\IoException;
use App\Survey\Io\ResponseExporter;
use App\Survey\Io\ResponseFilter;
use App\Survey\QuestionType;
use App\Survey\SurveyPresenter;
use App\Survey\VersionBook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class ResponseController extends Controller
{
    use FindsSurveys;

    public function index(Request $request, int $id): JsonResponse
    {
        $survey = $this->findManageable($request, $id);
        $schema = $survey->published_schema ?? $survey->schema;
        $q = ResponseFilter::apply($survey->responses()->orderByDesc('id'), $request, $survey);
        $perPage = max(1, min(100, (int) $request->query('page_size', 20)));
        $p = $q->paginate($perPage);

        $book = new VersionBook($survey, array_values(array_unique(array_map('intval', $p->getCollection()->pluck('version')->all()))));

        return response()->json([
            'data' => $p->getCollection()->map(fn (SurveyResponse $r) => SurveyPresenter::response($r, $book))->values(),
            'meta' => ['total' => $p->total(), 'page' => $p->currentPage(), 'page_size' => $perPage, 'last_page' => $p->lastPage()],
            'questions' => array_values(array_map(
                fn ($qq) => ['id' => $qq['id'], 'type' => $qq['type'], 'title' => $qq['title']],
                array_filter($schema['questions'] ?? [], fn ($qq) => QuestionType::isAnswerable($qq['type']))
            )),
        ]);
    }

    public function show(Request $request, int $id, int $rid): JsonResponse
    {
        $survey = $this->findManageable($request, $id);
        $r = $survey->responses()->find($rid);
        if ($r === null) {
            throw new NotFoundHttpException('答卷不存在');
        }

        return response()->json(['data' => SurveyPresenter::response($r, new VersionBook($survey, [(int) $r->version]))]);
    }

    public function destroy(Request $request, int $id, int $rid): JsonResponse
    {
        $survey = $this->findManageable($request, $id);
        $r = $survey->responses()->find($rid);
        if ($r === null) {
            throw new NotFoundHttpException('答卷不存在');
        }
        // 审计 Z-099：删答卷时把它的附件一起删掉，不留孤儿文件
        $files = SurveyFile::query()->where('survey_id', $survey->id)->where('response_id', $r->id)->get();
        DB::transaction(function () use ($survey, $r, $files): void {
            SurveyFile::query()->whereIn('id', $files->pluck('id'))->delete();
            $r->delete();
            $survey->response_count = max(0, $survey->responses()->count());
            $survey->save();
        });
        // 库里的记录删成功之后再删磁盘文件：删文件失败不影响结果，最多留下一个没人引用的文件
        foreach ($files as $f) {
            Storage::disk(config('survey.disk'))->delete($f->path);
        }

        return response()->json(['data' => ['deleted' => true]]);
    }

    /**
     * 答卷导出（契约 product/68 §6）。只能是 GET：网关会拦没有问卷功能的企业的写请求，套餐到期后也要能把自己的数据导走。
     */
    public function export(Request $request, int $id, ResponseExporter $exporter): BinaryFileResponse
    {
        $survey = $this->findManageable($request, $id);
        $v2 = (bool) config('survey.export_v2_enabled');
        $format = $v2 && $request->query('format') === 'expanded' ? 'expanded' : 'simple';
        $ids = ResponseFilter::ids($request);
        $q = SurveyResponse::query()->where('survey_id', $survey->id)->where('company_id', $survey->company_id);
        $filtered = $ids === null && array_filter($request->only(['keyword', 'from', 'to', 'passed']), fn ($x) => $x !== null && $x !== '') !== [];
        $ids !== null ? $q->whereIn('id', $ids) : ResponseFilter::apply($q, $request, $survey);
        $opt = [
            'format' => $format,
            'single' => ! $v2,
            'stats' => $v2 && $request->boolean('stats', true),
            'links' => $v2 && $request->boolean('links'),
            'meta' => $v2 && $request->boolean('meta'),
            'origin' => FileLink::origin($request->query('origin') === null ? null : (string) $request->query('origin')),
            'range' => $ids !== null ? '选中的答卷' : ($filtered ? '当前筛选结果' : '全部答卷'),
        ];

        $lock = Cache::lock('survey-export:'.$survey->company_id.':'.$this->userId($request), 110);
        if (! $lock->get()) {
            throw new IoException('SURVEY_EXPORT_BUSY', '上一次导出还没完成，请稍等再试', 429);
        }
        $path = ExportFile::path('answers-'.$survey->id);
        try {
            $n = $exporter->write($path, $survey, $q, $opt);
        } catch (Throwable $e) {
            @unlink($path);
            throw $e;
        } finally {
            $lock->release();
        }
        PlatformAudit::record($request, 'survey.responses.export', 'survey', (string) $survey->id,
            ['count' => $n, 'format' => $format, 'range' => $opt['range'], 'with_identity' => $opt['meta'], 'with_file_links' => $opt['links']], null, 3, 'tenant');

        return ExportFile::download($path, $survey->title.'-答卷-'.date('Ymd').'.xlsx');
    }
}
