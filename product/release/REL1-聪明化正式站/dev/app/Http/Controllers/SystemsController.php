<?php

namespace App\Http\Controllers;

use App\Acl\CompanyProbe;
use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\SystemCardSummary;
use App\Http\Concerns\ResolvesRequestContext;
use App\Models\AiGenImportRun;
use App\Models\AiGenSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 「AI 系统设置」页的数据源：AI 生成中 / AI 托管的系统，以及托管系统的渲染态可见成员。
 *
 *  GET /systems                                 两个清单
 *  GET /systems/{app}/access-members            该系统在 CUBE 里对哪些成员可见（company-service 既有接口）
 *  PUT /systems/{app}/access-members            {iam_user_ids: []} 整体替换
 *  GET /systems/{app}/columns                   该系统的栏目树（配表单权限用）
 *  GET /systems/{app}/columns/{col}/publish     某栏目的发布权限（权限类型 + 权限成员）
 *  PUT /systems/{app}/columns/{col}/publish     整份替换某栏目的发布权限
 *  PUT /sessions/{session}/product              卡片上的产品信息（名称 / 简介 / 封面）
 *  GET /internal/managed-system-ids             （内部）本企业所有 AI 托管的 system_app_id，网关据此把它们从手工配置页隐藏
 */
class SystemsController extends Controller
{
    use ResolvesRequestContext;

    /** 封面图存成 data URL 随 JSON 走（网关只透传 JSON），所以要卡大小：300KB 原图 ≈ 400KB base64 */
    private const COVER_MAX_BYTES = 420_000;

    public function __construct(
        private readonly CompanyProbe $probe,
        private readonly SystemCardSummary $summary,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $companyId = $this->companyId($request);

        $sessions = AiGenSession::query()
            ->where('company_id', $companyId)
            // R1：AI 系统设置页只列自己发起的会话（会话只给创建人，见 SessionOwner）
            ->where('user_id', max(0, $this->userId($request)))
            ->where('mode', 'studio')
            // 正在搭手建系统的对话不是「生成中的系统」（契约 37）
            ->whereNotExists(static fn ($q) => $q->selectRaw('1')->from('ai_cube_bindings')->whereColumn('ai_cube_bindings.session_id', 'ai_gen_sessions.id'))
            ->whereNotIn('status', [SessionStatus::Abandoned->value])
            ->orderByDesc('updated_at')
            ->limit(500)
            ->get();

        $latestRuns = AiGenImportRun::query()
            ->where('company_id', $companyId)
            ->whereIn('session_id', $sessions->pluck('id')->all())
            ->whereIn('kind', AiGenImportRun::STRUCTURAL_KINDS)
            ->orderByDesc('id')
            ->get()
            ->unique('session_id')
            ->keyBy('session_id');

        $generating = [];
        $managed = [];

        foreach ($sessions as $s) {
            /** @var AiGenImportRun|null $run */
            $run = $latestRuns->get($s->id);
            $phase = $s->phaseOrDerived();
            $overview = $this->summary->overview($s);
            $product = is_array($s->product_json) ? $s->product_json : [];
            $item = [
                'session_id' => $s->id,
                'name' => $this->summary->displayName($s),
                'title' => $s->title,
                'intent_text' => $s->intent_text,
                'product' => [
                    'summary' => isset($product['summary']) && is_string($product['summary']) ? $product['summary'] : null,
                    'cover' => isset($product['cover']) && is_string($product['cover']) ? $product['cover'] : null,
                ],
                'overview' => $overview,
                'domain' => $s->domain,
                'status' => $s->status->value,
                'is_busy' => $s->status->isBusy(),
                'phase' => $phase->value,
                'phase_label' => $phase->label(),
                'last_error' => $s->last_error,
                'created_by' => $s->user_id,
                'created_at' => $s->created_at?->toIso8601String(),
                'updated_at' => $s->updated_at?->toIso8601String(),
                'system_app_id' => $s->target_system_app_id,
                'last_run' => $run === null ? null : [
                    'id' => $run->id,
                    'kind' => $run->kind,
                    'status' => $run->status->value,
                    'finished_at' => $run->finished_at?->toIso8601String(),
                    'errors' => $run->error_json ?? [],
                ],
            ];

            if ($s->target_system_app_id !== null && $s->target_system_app_id > 0) {
                $managed[] = $item;
            } else {
                $generating[] = $item;
            }
        }

        return response()->json(['data' => ['generating' => $generating, 'managed' => $managed]]);
    }

    public function accessMembers(Request $request, int $app): JsonResponse
    {
        if (($deny = $this->assertManaged($request, $app)) !== null) {
            return $deny;
        }

        [$status, $body] = $this->probe->forward(
            $this->companyId($request),
            $this->userId($request),
            'GET',
            "/api/v1/system-apps/{$app}/access-members",
        );

        return response()->json($body, $status);
    }

    public function replaceAccessMembers(Request $request, int $app): JsonResponse
    {
        if (($deny = $this->assertManaged($request, $app)) !== null) {
            return $deny;
        }

        $data = $request->validate([
            'iam_user_ids' => ['present', 'array'],
            'iam_user_ids.*' => ['integer', 'min:1'],
        ]);

        [$status, $body] = $this->probe->forward(
            $this->companyId($request),
            $this->userId($request),
            'PUT',
            "/api/v1/system-apps/{$app}/access-members",
            ['iam_user_ids' => array_values($data['iam_user_ids'])],
        );

        return response()->json($body, $status);
    }

    /** 托管系统的栏目树（company-service 既有接口原样返回，含分组 / 表单 / 流程表单 / 聚合页 / 仪表盘） */
    public function columns(Request $request, int $app): JsonResponse
    {
        if (($deny = $this->assertManaged($request, $app)) !== null) {
            return $deny;
        }

        [$status, $body] = $this->probe->forward(
            $this->companyId($request),
            $this->userId($request),
            'GET',
            "/api/v1/system-apps/{$app}/columns/tree",
        );

        return response()->json($body, $status);
    }

    /** 某栏目当前的发布权限；未发布时 company-service 回 200 + scopes=[] */
    public function columnPublish(Request $request, int $app, int $column): JsonResponse
    {
        if (($deny = $this->assertManaged($request, $app)) !== null) {
            return $deny;
        }

        [$status, $body] = $this->probe->forward(
            $this->companyId($request),
            $this->userId($request),
            'GET',
            "/api/v1/system-apps/{$app}/columns/{$column}/publish",
        );

        return response()->json($body, $status);
    }

    /**
     * 整份替换某栏目的发布权限（权限类型 + 权限成员）。
     *
     * 表单：form_key 写栏目 id，不传 definition_id（运行态按栏目取最新定义）。
     * 仪表盘 / 聚合页：运行态只认发布记录钉住的 definition_id，所以先读一遍把当前值带回去，
     * 否则改一次权限页面就变空白。成员是否在系统可见名单内由 company-service 校验。
     */
    public function saveColumnPublish(Request $request, int $app, int $column): JsonResponse
    {
        if (($deny = $this->assertManaged($request, $app)) !== null) {
            return $deny;
        }

        $data = $request->validate([
            'scopes' => ['required', 'array', 'min:1', 'max:4'],
            'scopes.*.data_scope' => ['required', 'string', 'in:add_only,manage_own,manage_dept,manage_all'],
            'scopes.*.member_scope' => ['required', 'string', 'in:all,custom'],
            'scopes.*.iam_user_ids' => ['sometimes', 'array'],
            'scopes.*.iam_user_ids.*' => ['integer', 'min:1'],
            'keep_definition' => ['sometimes', 'boolean'],
        ]);

        $scopes = [];
        foreach (array_values($data['scopes']) as $index => $scope) {
            $row = [
                'data_scope' => $scope['data_scope'],
                'member_scope' => $scope['member_scope'],
                'sort_order' => $index,
            ];
            if ($scope['member_scope'] === 'custom') {
                $row['iam_user_ids'] = array_values(array_unique(array_map('intval', $scope['iam_user_ids'] ?? [])));
            }
            $scopes[] = $row;
        }

        $companyId = $this->companyId($request);
        $userId = $this->userId($request);
        $path = "/api/v1/system-apps/{$app}/columns/{$column}/publish";
        $payload = ['scopes' => $scopes];

        if (! empty($data['keep_definition'])) {
            [$s, $current] = $this->probe->forward($companyId, $userId, 'GET', $path);
            $definitionId = is_array($current) ? (int) ($current['definition_id'] ?? 0) : 0;
            if ($s >= 200 && $s < 300 && $definitionId > 0) {
                $payload['definition_id'] = $definitionId;
            }
        } else {
            $payload['form_key'] = (string) $column;
        }

        [$status, $body] = $this->probe->forward($companyId, $userId, 'PUT', $path, $payload);

        return response()->json($body, $status);
    }

    /**
     * 产品编辑：卡片上的名称 / 一句话简介 / 封面图。
     *
     * 名称写进 system_name（工作台、AI 问数的系统名一并跟着变）；简介和封面进 product_json。
     * 封面传 null 表示删掉、回到自动生成的原型缩略图；不传 cover 键则不动。
     */
    public function updateProduct(Request $request, int $session): JsonResponse
    {
        $model = AiGenSession::query()
            ->where('company_id', $this->companyId($request))
            ->where('id', $session)
            ->first();

        if ($model === null) {
            return response()->json(['code' => 'SESSION_NOT_FOUND', 'message' => '找不到这套系统。'], 404);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:50'],
            'summary' => ['present', 'nullable', 'string', 'max:200'],
            'cover' => ['sometimes', 'nullable', 'string', 'max:'.self::COVER_MAX_BYTES],
        ]);

        $product = is_array($model->product_json) ? $model->product_json : [];
        $product['summary'] = trim((string) ($data['summary'] ?? '')) ?: null;

        if (array_key_exists('cover', $data)) {
            $cover = $data['cover'];
            if ($cover !== null && preg_match('#^data:image/(png|jpeg|webp|gif);base64,[A-Za-z0-9+/=]+$#', $cover) !== 1) {
                return response()->json(['code' => 'COVER_INVALID', 'message' => '封面只支持 PNG / JPG / WebP / GIF 图片。'], 422);
            }
            $product['cover'] = $cover;
        }

        $model->system_name = trim($data['name']);
        $model->product_json = $product;
        $model->save();

        return response()->json(['data' => [
            'session_id' => $model->id,
            'name' => $this->summary->displayName($model),
            'product' => [
                'summary' => $product['summary'],
                'cover' => $product['cover'] ?? null,
            ],
        ]]);
    }

    /** 内部：网关隐藏用 */
    public function managedIds(Request $request): JsonResponse
    {
        $companyId = $this->companyId($request);

        $ids = AiGenSession::query()
            ->where('company_id', $companyId)
            ->whereNotNull('target_system_app_id')
            ->where('target_system_app_id', '>', 0)
            ->pluck('target_system_app_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        return response()->json(['data' => $ids]);
    }

    private function assertManaged(Request $request, int $app): ?JsonResponse
    {
        $exists = AiGenSession::query()
            ->where('company_id', $this->companyId($request))
            ->where('target_system_app_id', $app)
            ->exists();

        if (! $exists) {
            return response()->json(['code' => 'SYSTEM_NOT_AI_MANAGED', 'message' => '该系统不是本企业 AI 托管的系统。'], 404);
        }

        return null;
    }
}
