<?php

namespace App\Http\Controllers;

use App\Acl\CompanyProbe;
use App\Http\Concerns\ResolvesRequestContext;
use App\Insight\InsightService;
use App\Insight\Report\DocxRenderer;
use App\Jobs\RunInsightReportJob;
use App\Models\AiReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * AI 数据报告：建任务、看进度、下载 Word、重新生成。
 * 报告按企业共享（同一企业里有 AI 工作台权限的人都能看到并下载），创建人可删除。
 */
class InsightReportController extends Controller
{
    use ResolvesRequestContext;

    public function __construct(
        private readonly InsightService $insight,
        private readonly DocxRenderer $docx,
        private readonly CompanyProbe $companies,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = AiReport::query()
            ->where('company_id', $this->companyId($request))
            ->orderByDesc('id')
            ->limit(200);
        if (! $this->seesAllReports($request)) {
            $query->where('user_id', $this->userId($request));
        }

        $systemAppId = (int) $request->query('system', 0);
        if ($systemAppId > 0) {
            $query->where('system_app_id', $systemAppId);
        }

        return response()->json(['data' => $query->get()->map(fn (AiReport $r): array => $this->present($r, false))->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'system_app_id' => 'required|integer|min:1',
            'prompt' => 'required|string|min:4|max:4000',
            'title' => 'sometimes|nullable|string|max:120',
            'session_id' => 'sometimes|nullable|integer|min:1',
        ]);

        $companyId = $this->companyId($request);
        if ($this->insight->managedSession($companyId, (int) $validated['system_app_id']) === null) {
            return response()->json(['message' => '这个系统不是 AI 托管的系统，暂不支持生成报告。'], 422);
        }

        $report = AiReport::query()->create([
            'company_id' => $companyId,
            'user_id' => $this->userId($request),
            'system_app_id' => (int) $validated['system_app_id'],
            'session_id' => $validated['session_id'] ?? null,
            'title' => trim((string) ($validated['title'] ?? '')) ?: mb_substr(trim($validated['prompt']), 0, 40),
            'prompt' => trim($validated['prompt']),
            'status' => AiReport::STATUS_QUEUED,
        ]);

        RunInsightReportJob::dispatch((int) $report->id);

        return response()->json(['data' => $this->present($report->refresh(), true)], 201);
    }

    public function show(Request $request, int $report): JsonResponse
    {
        return response()->json(['data' => $this->present($this->requireReport($request, $report), true)]);
    }

    public function destroy(Request $request, int $report): JsonResponse
    {
        $model = $this->requireReport($request, $report);
        if ((int) $model->user_id !== $this->userId($request) && ! in_array($request->attributes->get('ai_role'), ['admin', null], true)) {
            return response()->json(['message' => '只能删除自己创建的报告。'], 403);
        }

        $this->docx->delete($model->docx_path);
        $model->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function regenerate(Request $request, int $report): JsonResponse
    {
        $model = $this->requireReport($request, $report);
        if ($model->status === AiReport::STATUS_RUNNING) {
            return response()->json(['message' => '报告正在生成中。'], 409);
        }

        $prompt = $request->input('prompt');
        $model->update([
            'status' => AiReport::STATUS_QUEUED,
            'prompt' => is_string($prompt) && trim($prompt) !== '' ? mb_substr(trim($prompt), 0, 4000) : $model->prompt,
            'error' => null,
            'started_at' => null,
            'finished_at' => null,
        ]);

        RunInsightReportJob::dispatch((int) $model->id);

        return response()->json(['data' => $this->present($model->refresh(), true)]);
    }

    /**
     * 下载 Word。每次下载都按「报告下载人 / 公司名称 / 下载时间」重新渲染一份（封皮不同），发完即删；
     * 没传下载人时退回生成时落盘的那份（封皮画横线）。
     */
    public function export(Request $request, int $report): BinaryFileResponse|JsonResponse
    {
        $model = $this->requireReport($request, $report);
        if ($model->status !== AiReport::STATUS_DONE || ! is_array($model->structure) || $model->structure === []) {
            return response()->json(['message' => '报告还没有生成完成。'], 409);
        }

        $downloader = mb_substr(trim((string) $request->query('downloader', '')), 0, 50);
        $filename = preg_replace('/[\\\\\/:*?"<>|]+/u', '_', (string) $model->title) ?: 'report';
        $filename .= '_'.$model->created_at?->format('Ymd').'.docx';
        $headers = ['Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'];

        // fresh=1：不填下载人也按当前版式重新渲染（在线编辑用，老报告存档的 docx 可能还是旧版式）
        $fresh = filter_var($request->query('fresh', false), FILTER_VALIDATE_BOOL);

        if ($downloader === '' && ! $fresh) {
            if (! $model->docx_path || ! $this->docx->exists($model->docx_path)) {
                return response()->json(['message' => '报告文件不存在，请重新生成。'], 409);
            }

            return response()->download($this->docx->absolutePath($model->docx_path), $filename, $headers);
        }

        $companyId = $this->companyId($request);
        $companyName = $this->companies->companyName($companyId, $this->userId($request));
        $cover = ['company' => $companyName];
        if ($downloader !== '') {
            $cover['downloader'] = $downloader;
            $cover['downloaded_at'] = now()->format('Y-m-d H:i');
        } else {
            // 在线编辑用：同一内容 + 同一版式 → 同一指纹，WebOffice 据此决定复用还是叠新版本
            $headers['X-Report-Fingerprint'] = DocxRenderer::fingerprint($model->structure, $companyName, (int) $model->id);
        }
        $path = $this->docx->render(
            $model->structure,
            is_array($model->steps) ? $model->steps : [],
            $companyId,
            (int) $model->id,
            $cover,
            $this->docx->downloadPath($companyId, (int) $model->id),
        );

        return response()->download($this->docx->absolutePath($path), $filename, $headers)->deleteFileAfterSend(true);
    }

    private function requireReport(Request $request, int $reportId): AiReport
    {
        $model = AiReport::query()
            ->where('company_id', $this->companyId($request))
            ->where('id', $reportId)
            ->first();

        // 别人的报告一律当作不存在（不泄漏报告是否存在）
        if ($model === null || (! $this->seesAllReports($request) && (int) $model->user_id !== $this->userId($request))) {
            throw new NotFoundHttpException('报告不存在');
        }

        return $model;
    }

    /**
     * 报告内容是按「生成者」的数据范围查出来的；以前按企业共享，只能看本人数据的成员也能打开、导出
     * 管理员生成的全量报告（审计 Z-089）。现在默认只有生成者本人和 AI 管理员能看。
     * AI_REPORT_SHARED_IN_COMPANY=true 可恢复「全企业可见」（明确接受这个风险时才开）。
     */
    private function seesAllReports(Request $request): bool
    {
        if ((bool) config('atomic.report_shared_in_company', false)) {
            return true;
        }

        return \App\Acl\AclService::allows((string) $request->attributes->get('ai_role', ''), 'acl');
    }

    /** @return array<string, mixed> */
    private function present(AiReport $r, bool $full): array
    {
        $data = [
            'id' => $r->id,
            'system_app_id' => $r->system_app_id,
            'session_id' => $r->session_id,
            'title' => $r->title,
            'prompt' => $r->prompt,
            'status' => $r->status,
            'error' => $r->error,
            'created_by' => $r->user_id,
            'created_at' => $r->created_at?->toIso8601String(),
            'started_at' => $r->started_at?->toIso8601String(),
            'finished_at' => $r->finished_at?->toIso8601String(),
            'duration_ms' => $r->duration_ms,
            'has_docx' => $r->status === AiReport::STATUS_DONE && (bool) $r->docx_path,
            'summary' => $r->structure['summary'] ?? null,
        ];

        if ($full) {
            $data['structure'] = $r->structure;
            $data['markdown'] = $r->markdown;
            $data['steps'] = $r->steps ?? [];
            $data['evidence'] = $r->evidence ?? [];
            $data['token_usage'] = $r->token_usage;
        }

        return $data;
    }
}
