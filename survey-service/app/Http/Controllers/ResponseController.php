<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FindsSurveys;
use App\Models\SurveyFile;
use App\Models\SurveyResponse;
use App\Survey\AnswerFormatter;
use App\Survey\ExamScorer;
use App\Survey\QuestionType;
use App\Survey\SurveyPresenter;
use App\Survey\XlsxWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ResponseController extends Controller
{
    use FindsSurveys;

    public function index(Request $request, int $id): JsonResponse
    {
        $survey = $this->findManageable($request, $id);
        $schema = $survey->published_schema ?? $survey->schema;
        $q = $survey->responses()->orderByDesc('id');
        $kw = trim((string) $request->query('keyword', ''));
        if ($kw !== '') {
            $like = '%'.addcslashes($kw, '%_\\').'%';
            $q->where(fn ($w) => $w->where('user_name', 'like', $like)->orWhere('ip', 'like', $like)->orWhere('search_text', 'like', $like));
        }
        $perPage = max(1, min(100, (int) $request->query('page_size', 20)));
        $p = $q->paginate($perPage);

        return response()->json([
            'data' => $p->getCollection()->map(fn (SurveyResponse $r) => SurveyPresenter::response($r, $schema))->values(),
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

        return response()->json(['data' => SurveyPresenter::response($r, $survey->published_schema ?? $survey->schema)]);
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

    /** Excel 导出（全部答卷） */
    public function export(Request $request, int $id): BinaryFileResponse
    {
        $survey = $this->findManageable($request, $id);
        $schema = $survey->published_schema ?? $survey->schema;
        $questions = array_values(array_filter($schema['questions'] ?? [], fn ($q) => QuestionType::isAnswerable($q['type'])));

        $isExam = ExamScorer::enabled($schema);
        $header = ['序号', '提交时间', '填写用时(秒)', '填写人', 'IP', '设备标识'];
        if ($isExam) {
            array_push($header, '得分（满分 '.ExamScorer::totalScore($schema).'）', '是否及格', '超时交卷');
        }
        $n = 0;
        foreach ($questions as $q) {
            $n++;
            $header[] = "{$n}. ".mb_substr($q['title'], 0, 80);
        }
        $passScore = (float) ($schema['exam']['passScore'] ?? 0);

        $rows = (function () use ($survey, $questions, $isExam, $passScore) {
            $i = 0;
            foreach ($survey->responses()->orderBy('id')->lazy(500) as $r) {
                /** @var SurveyResponse $r */
                $i++;
                $row = [
                    $i,
                    $r->submitted_at->format('Y-m-d H:i:s'),
                    $r->duration_sec,
                    $r->user_name ?? ($r->user_id ? "用户#{$r->user_id}" : '匿名'),
                    $r->ip ?? '',
                    $r->device_id ? substr($r->device_id, 0, 12) : '',
                ];
                if ($isExam) {
                    array_push($row, $r->score ?? '', $r->score === null ? '' : ($r->score >= $passScore ? '及格' : '不及格'), $r->timed_out ? '是' : '');
                }
                foreach ($questions as $q) {
                    $row[] = AnswerFormatter::toText($q, $r->answers[$q['id']] ?? null, $r->others[$q['id']] ?? []);
                }
                yield $row;
            }
        })();

        $dir = storage_path('app/private/exports');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $path = $dir.'/survey-'.$survey->id.'-'.date('YmdHis').'-'.bin2hex(random_bytes(3)).'.xlsx';
        XlsxWriter::write($path, '答卷', $header, $rows);

        $name = preg_replace('/[\\\\\/:*?"<>|]/', '_', $survey->title).'-答卷-'.date('Ymd').'.xlsx';

        return response()->download($path, $name, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }
}
