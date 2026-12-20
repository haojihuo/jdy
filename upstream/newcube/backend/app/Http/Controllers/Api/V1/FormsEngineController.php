<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\LowCode\FormsEngine\FormSchemaService;
use App\Services\SystemApps\DesignableSystemAuthorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * 表单引擎网关控制器。
 *
 * 设计器 / 实例接口依赖 {@see \App\Http\Middleware\AuthenticateWithUsersServiceToken} 解析登录 Token（users-service /auth/me），
 * 再经 {@see \App\Http\Middleware\EnsureTenantDatabaseReady} 保证租户库就绪后转发 forms-service。
 */
class FormsEngineController extends Controller
{
    public function __construct(
        private readonly FormSchemaService $forms,
        private readonly DesignableSystemAuthorizer $designable,
    ) {}

    public function show(string $key)
    {
        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)->get(config('atomic.forms_url').'/api/v1/forms/schemas/'.$key);

            return response()->json($r->json(), $r->status());
        }

        $schema = $this->forms->getSchema($key);

        if ($schema === null) {
            return response()->json(['message' => "\u{8868}\u{5355}\u{7ed3}\u{6784}\u{4e0d}\u{5b58}\u{5728}"], 404);
        }

        return response()->json($schema);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'key' => 'required|string',
            'fields' => 'required|array',
        ]);

        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)->post(config('atomic.forms_url').'/api/v1/forms/schemas', $data);

            return response()->json($r->json(), $r->status());
        }

        return response()->json($this->forms->saveSchema($data['key'], $data));
    }

    public function showFormDesignerMaintainAccess(Request $request)
    {
        if (($ctx = $this->ensureFormsContext($request)) !== null) {
            return $ctx;
        }

        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);
        $r = Http::timeout((int) config('atomic.company_timeout', 15))
            ->acceptJson()
            ->withHeaders([
                'X-Company-Id' => (string) $companyId,
                'X-User-Id' => (string) $userId,
            ])
            ->get(rtrim((string) config('atomic.company_url'), '/').'/api/v1/form-designer/maintain-access');

        return response()->json($r->json(), $r->status());
    }

    public function storeDesignerDefinition(Request $request)
    {
        if (($ctx = $this->ensureFormsContext($request)) !== null) {
            return $ctx;
        }

        if (($denied = $this->denyUnlessFormDesignerMaintain($request)) !== null) {
            return $denied;
        }

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
            'column_id' => 'required|integer|min:1',
            'schema' => 'required',
            'form_key' => 'sometimes|nullable|string|max:64',
            'base_definition_id' => 'sometimes|nullable|integer|min:1', // jdy2-audit: Z-117 base definition (rule)
        ]);

        $schema = $validated['schema'];
        if (is_string($schema)) {
            $decoded = json_decode($schema, true);
            if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
                return response()->json(['message' => "schema \u{5fc5}\u{987b}\u{662f}\u{5408}\u{6cd5}\u{7684} JSON \u{5bf9}\u{8c61}"], 422);
            }
            $schema = $decoded;
        }
        if (! is_array($schema)) {
            return response()->json(['message' => "schema \u{5fc5}\u{987b}\u{662f}\u{5bf9}\u{8c61}\u{6216} JSON \u{5b57}\u{7b26}\u{4e32}"], 422);
        }
        if (! isset($schema['formSchema']) || ! is_array($schema['formSchema'])) {
            return response()->json(['message' => "\u{7f3a}\u{5c11} schema.formSchema"], 422);
        }
        if (! isset($schema['fieldSchema']) || ! is_array($schema['fieldSchema'])) {
            return response()->json(['message' => "schema.fieldSchema \u{5fc5}\u{987b}\u{662f}\u{6570}\u{7ec4}"], 422);
        }

        $payload = [
            'system_id' => (int) $validated['system_id'],
            'column_id' => (int) $validated['column_id'],
            'schema' => $schema,
        ];
        if (array_key_exists('form_key', $validated)) {
            $payload['form_key'] = $validated['form_key'];
        }
        // jdy2-audit: Z-117 base definition (forward)
        if (! empty($validated['base_definition_id'])) {
            $payload['base_definition_id'] = (int) $validated['base_definition_id'];
        }

        $r = $this->formsClient($request)
            ->post(config('atomic.forms_url').'/api/v1/forms/designer/definitions', $payload);

        return response()->json($r->json(), $r->status());
    }

    public function showDesignerDefinition(Request $request)
    {
        if (($ctx = $this->ensureFormsContext($request)) !== null) {
            return $ctx;
        }

        $definitionId = filter_var($request->query('definition_id'), FILTER_VALIDATE_INT);
        $mongoObjectId = $request->query('mongo_object_id');
        $systemId = filter_var($request->query('system_id'), FILTER_VALIDATE_INT);
        $columnId = filter_var($request->query('column_id'), FILTER_VALIDATE_INT);

        $hasDef = $definitionId !== false && $definitionId > 0;
        $hasMongo = is_string($mongoObjectId) && strlen(trim($mongoObjectId)) === 24;
        $hasSystem = $systemId !== false && $systemId > 0;
        $hasColumn = $columnId !== false && $columnId > 0;
        $hasPair = $hasSystem && $hasColumn;
        $hasPartial = ($hasSystem xor $hasColumn);

        if ($hasPartial) {
            return response()->json(['message' => "system_id \u{4e0e} column_id \u{5fc5}\u{987b}\u{540c}\u{65f6}\u{63d0}\u{4f9b}"], 422);
        }

        $modeCount = ($hasDef ? 1 : 0) + ($hasMongo ? 1 : 0) + ($hasPair ? 1 : 0);
        if ($modeCount !== 1) {
            return response()->json([
                'message' => "\u{5fc5}\u{987b}\u{4e14}\u{53ea}\u{80fd}\u{63d0}\u{4f9b} definition_id\u{3001}mongo_object_id \u{6216} system_id+column_id \u{5176}\u{4e2d}\u{4e00}\u{7ec4}",
            ], 422);
        }

        $query = [];
        if ($hasDef) {
            $query['definition_id'] = $definitionId;
        }
        if ($hasMongo) {
            $query['mongo_object_id'] = trim($mongoObjectId);
        }
        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);
        if ($hasPair) {
            $query['system_id'] = $systemId;
            $query['column_id'] = $columnId;
            if (($denied = $this->designable->authorize($companyId, $userId, (int) $systemId)) !== null) {
                return $denied;
            }
        }

        $r = $this->formsClient($request)
            ->get(config('atomic.forms_url').'/api/v1/forms/designer/definitions', $query);

        if (! $r->successful() || $hasPair) {
            return response()->json($r->json(), $r->status());
        }

        $body = $r->json();
        $ownerSystemId = is_array($body) ? (int) ($body['definition']['system_id'] ?? 0) : 0;
        if (($denied = $this->designable->authorize($companyId, $userId, $ownerSystemId)) !== null) {
            return $denied;
        }

        return response()->json(is_array($body) ? $body : $r->json(), $r->status());
    }

    /**
     * 选择数据组件：当前系统下表单类型栏目列表（含 definition 摘要）。
     */
    public function listDesignerDataSources(Request $request)
    {
        if (($ctx = $this->ensureFormsContext($request)) !== null) {
            return $ctx;
        }

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
            'category' => 'sometimes|string|in:form',
            'q' => 'sometimes|nullable|string|max:100',
            'exclude_column_id' => 'sometimes|nullable|integer|min:1',
        ]);

        $r = $this->formsClient($request)
            ->get(config('atomic.forms_url').'/api/v1/forms/designer/data-sources', $validated);

        return response()->json($r->json(), $r->status());
    }

    /**
     * 选择数据组件：数据源表单的显示字段列表（含子表字段层级）。
     */
    public function listDesignerDisplayFields(Request $request)
    {
        if (($ctx = $this->ensureFormsContext($request)) !== null) {
            return $ctx;
        }

        $validated = $request->validate([
            'definition_id' => 'sometimes|integer|min:1',
            'system_id' => 'sometimes|integer|min:1',
            'column_id' => 'sometimes|integer|min:1',
            'require_active_column' => 'sometimes|boolean',
        ]);

        $r = $this->formsClient($request)
            ->get(config('atomic.forms_url').'/api/v1/forms/designer/data-sources/display-fields', $validated);

        return response()->json($r->json(), $r->status());
    }

    public function storeInstance(Request $request)
    {
        if (($ctx = $this->ensureFormsContext($request)) !== null) {
            return $ctx;
        }

        $validated = $request->validate([
            'definition_id' => 'required|integer|min:1',
            'submit_mode' => 'required|string|in:draft,submit',
            // 表单只有子表时主表没有字段，root_values 为空对象，必须传但允许为空
            'root_values' => 'present|array',
            'subform_values' => 'sometimes|array',
            'system_id' => 'sometimes|integer|min:1',
            'column_id' => 'sometimes|integer|min:1',
        ]);

        $accessHeaders = $this->resolvePublishAccessHeaders($request, $validated);
        if ($accessHeaders instanceof JsonResponse) {
            return $accessHeaders;
        }

        $r = $this->formsClient($request, $accessHeaders)
            ->post(config('atomic.forms_url').'/api/v1/forms/instances', $validated);

        return response()->json($r->json(), $r->status());
    }

    public function listInstances(Request $request)
    {
        if (($ctx = $this->ensureFormsContext($request)) !== null) {
            return $ctx;
        }

        $validated = $request->validate([
            'definition_id' => 'required|integer|min:1',
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:100',
            'system_id' => 'sometimes|integer|min:1',
            'column_id' => 'sometimes|integer|min:1',
        ]);

        $accessHeaders = $this->resolvePublishAccessHeaders($request, $validated);
        if ($accessHeaders instanceof JsonResponse) {
            return $accessHeaders;
        }

        $r = $this->formsClient($request, $accessHeaders)
            ->get(config('atomic.forms_url').'/api/v1/forms/instances', $validated);

        return response()->json($r->json(), $r->status());
    }

    /**
     * 按表单字段查询实例：筛选/关键词/排序/分页下推到 forms-service 的 Mongo 查询。
     *
     * 与 listInstances 的分工：那条服务数据管理列表（MySQL 索引表分页、按 created_at 排序）；
     * 本接口供需要按字段条件取数的场景使用。数据可见范围保持一致，同样下发 X-Form-* 权限头。
     *
     * 与旧接口不同，system_id + column_id 在这里是必填：缺了就解析不出发布数据权限，
     * 等于不设限地放行，新接口不保留这种兼容。
     */
    public function queryInstances(Request $request)
    {
        if (($ctx = $this->ensureFormsContext($request)) !== null) {
            return $ctx;
        }

        $validated = $request->validate([
            'definition_id' => 'required|integer|min:1',
            'system_id' => 'required|integer|min:1',
            'column_id' => 'required|integer|min:1',
            'field_ids' => 'sometimes|array',
            'field_ids.*' => 'required|string|max:128',
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:200',
            'status' => 'sometimes|nullable|string|max:32',
            'sort_field' => 'sometimes|nullable|string|max:128',
            'sort_order' => 'sometimes|nullable|string|in:asc,desc',
            'with_subform_counts' => 'sometimes|boolean',
            'with_status_counts' => 'sometimes|boolean',
            'filter_match_mode' => 'sometimes|nullable|string|in:all,any',
            'filters' => 'sometimes|array',
            'filters.*.fieldId' => 'required_with:filters|string|max:128',
            'filters.*.operator' => 'required_with:filters|string|max:32',
            'filters.*.match_target' => 'sometimes|string|in:raw,display',
            'filters.*.value' => 'sometimes|nullable',
            'keyword' => 'sometimes|nullable|string|max:128',
            'keyword_field_ids' => 'sometimes|array',
            'keyword_field_ids.*' => 'required|string|max:128',
            'field_types' => 'sometimes|array',
            'field_types.*' => 'string|max:64',
            'subform_specs' => 'sometimes|array',
            'subform_specs.*.container_code' => 'required_with:subform_specs|string|max:128',
            'subform_specs.*.container_field_id' => 'required_with:subform_specs|string|max:128',
            'subform_specs.*.value_keys' => 'required_with:subform_specs|array|min:1',
            'subform_specs.*.value_keys.*' => 'required|string|max:128',
        ]);

        $accessHeaders = $this->resolvePublishAccessHeaders($request, $validated);
        if ($accessHeaders instanceof JsonResponse) {
            return $accessHeaders;
        }

        $r = $this->formsClient($request, $accessHeaders)
            ->post(config('atomic.forms_url').'/api/v1/forms/instances/query', $validated);

        return response()->json($r->json(), $r->status());
    }

    public function listInstanceSubformLines(Request $request)
    {
        if (($ctx = $this->ensureFormsContext($request)) !== null) {
            return $ctx;
        }

        $validated = $request->validate([
            'definition_id' => 'required|integer|min:1',
            'mongo_instance_id' => 'required|string|size:24',
            'subform_field_id' => 'required|string|min:1|max:128',
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:500',
            'system_id' => 'sometimes|integer|min:1',
            'column_id' => 'sometimes|integer|min:1',
        ]);

        $accessHeaders = $this->resolvePublishAccessHeaders($request, $validated);
        if ($accessHeaders instanceof JsonResponse) {
            return $accessHeaders;
        }

        $r = $this->formsClient($request, $accessHeaders)
            ->get(config('atomic.forms_url').'/api/v1/forms/instances/subform-lines', $validated);

        return response()->json($r->json(), $r->status());
    }

    public function showInstanceDetail(Request $request)
    {
        if (($ctx = $this->ensureFormsContext($request)) !== null) {
            return $ctx;
        }

        $validated = $request->validate([
            'definition_id' => 'required|integer|min:1',
            'mongo_instance_id' => 'required|string|size:24',
            'system_id' => 'sometimes|integer|min:1',
            'column_id' => 'sometimes|integer|min:1',
        ]);

        $accessHeaders = $this->resolvePublishAccessHeaders($request, $validated);
        if ($accessHeaders instanceof JsonResponse) {
            return $accessHeaders;
        }

        $r = $this->formsClient($request, $accessHeaders)
            ->get(config('atomic.forms_url').'/api/v1/forms/instances/detail', $validated);

        return response()->json($r->json(), $r->status());
    }

    public function updateInstance(Request $request)
    {
        if (($ctx = $this->ensureFormsContext($request)) !== null) {
            return $ctx;
        }

        $validated = $request->validate([
            'definition_id' => 'required|integer|min:1',
            'mongo_instance_id' => 'required|string|size:24',
            'root_values' => 'sometimes|array',
            'subform_values' => 'sometimes|array',
            'submit_mode' => 'sometimes|string|in:draft,submit',
            'expected_updated_at' => 'sometimes|nullable|string|max:64',
            'system_id' => 'sometimes|integer|min:1',
            'column_id' => 'sometimes|integer|min:1',
        ]);

        $accessHeaders = $this->resolvePublishAccessHeaders($request, $validated);
        if ($accessHeaders instanceof JsonResponse) {
            return $accessHeaders;
        }

        $r = $this->formsClient($request, $accessHeaders)
            ->patch(config('atomic.forms_url').'/api/v1/forms/instances', $validated);

        return response()->json($r->json(), $r->status());
    }

    public function destroyInstance(Request $request)
    {
        if (($ctx = $this->ensureFormsContext($request)) !== null) {
            return $ctx;
        }

        $validated = $request->validate([
            'definition_id' => 'required|integer|min:1',
            'mongo_instance_id' => 'required|string|size:24',
            'system_id' => 'sometimes|integer|min:1',
            'column_id' => 'sometimes|integer|min:1',
        ]);

        $accessHeaders = $this->resolvePublishAccessHeaders($request, $validated);
        if ($accessHeaders instanceof JsonResponse) {
            return $accessHeaders;
        }

        $r = $this->formsClient($request, $accessHeaders)
            ->delete(config('atomic.forms_url').'/api/v1/forms/instances', $validated);

        return response()->json($r->json(), $r->status());
    }

    public function storeInstanceSubformLine(Request $request)
    {
        if (($ctx = $this->ensureFormsContext($request)) !== null) {
            return $ctx;
        }

        $validated = $request->validate([
            'definition_id' => 'required|integer|min:1',
            'mongo_instance_id' => 'required|string|size:24',
            'subform_field_id' => 'required|string|min:1|max:128',
            'values' => 'required|array',
            'system_id' => 'sometimes|integer|min:1',
            'column_id' => 'sometimes|integer|min:1',
        ]);

        $accessHeaders = $this->resolvePublishAccessHeaders($request, $validated);
        if ($accessHeaders instanceof JsonResponse) {
            return $accessHeaders;
        }

        $r = $this->formsClient($request, $accessHeaders)
            ->post(config('atomic.forms_url').'/api/v1/forms/instances/subform-lines', $validated);

        return response()->json($r->json(), $r->status());
    }

    public function updateInstanceSubformLine(Request $request)
    {
        if (($ctx = $this->ensureFormsContext($request)) !== null) {
            return $ctx;
        }

        $validated = $request->validate([
            'definition_id' => 'required|integer|min:1',
            'mongo_instance_id' => 'required|string|size:24',
            'mongo_line_id' => 'required|string|size:24',
            'values' => 'required|array',
            'system_id' => 'sometimes|integer|min:1',
            'column_id' => 'sometimes|integer|min:1',
        ]);

        $accessHeaders = $this->resolvePublishAccessHeaders($request, $validated);
        if ($accessHeaders instanceof JsonResponse) {
            return $accessHeaders;
        }

        $r = $this->formsClient($request, $accessHeaders)
            ->patch(config('atomic.forms_url').'/api/v1/forms/instances/subform-lines', $validated);

        return response()->json($r->json(), $r->status());
    }

    public function destroyInstanceSubformLine(Request $request)
    {
        if (($ctx = $this->ensureFormsContext($request)) !== null) {
            return $ctx;
        }

        $validated = $request->validate([
            'definition_id' => 'required|integer|min:1',
            'mongo_instance_id' => 'required|string|size:24',
            'mongo_line_id' => 'required|string|size:24',
            'system_id' => 'sometimes|integer|min:1',
            'column_id' => 'sometimes|integer|min:1',
        ]);

        $accessHeaders = $this->resolvePublishAccessHeaders($request, $validated);
        if ($accessHeaders instanceof JsonResponse) {
            return $accessHeaders;
        }

        $r = $this->formsClient($request, $accessHeaders)
            ->delete(config('atomic.forms_url').'/api/v1/forms/instances/subform-lines', $validated);

        return response()->json($r->json(), $r->status());
    }

    /**
     * 校验 remote 模式与登录会话上下文（与 SystemColumnsEngineController 一致）。
     */
    private function denyUnlessFormDesignerMaintain(Request $request): ?JsonResponse
    {
        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);
        $r = Http::timeout((int) config('atomic.company_timeout', 15))
            ->acceptJson()
            ->withHeaders([
                'X-Company-Id' => (string) $companyId,
                'X-User-Id' => (string) $userId,
            ])
            ->get(rtrim((string) config('atomic.company_url'), '/').'/api/v1/form-designer/maintain-access');

        $access = $r->successful() ? (string) ($r->json('access') ?? '') : '';
        if ($access === 'edit') {
            return null;
        }

        return response()->json([
            'message' => "\u{6CA1}\u{6709}\u{8868}\u{5355}\u{8BBE}\u{8BA1}\u{5668}\u{7EF4}\u{62A4}\u{6743}\u{9650}",
        ], 403);
    }

    private function ensureFormsContext(Request $request): ?JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => "\u{8868}\u{5355}\u{8bbe}\u{8ba1}\u{5668}/\u{5b9e}\u{4f8b}\u{63a5}\u{53e3}\u{4ec5}\u{5728}\u{8fdc}\u{7a0b}\u{6a21}\u{5f0f}\u{4e0b}\u{53ef}\u{7528}",
            ], 501);
        }

        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            return response()->json(['message' => "\u{7f3a}\u{5c11}\u{767b}\u{5f55}\u{4fe1}\u{606f}"], 401);
        }

        return null;
    }

    /**
     * 解析栏目发布有效 data_scope，并转为 forms-service 强制头。
     * 未带 system_id+column_id 时不强制（兼容旧调用）。
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, string>|JsonResponse|null
     */
    private function resolvePublishAccessHeaders(Request $request, array $validated): array|JsonResponse|null
    {
        $systemId = (int) ($validated['system_id'] ?? $request->headers->get('X-System-Id', 0));
        $columnId = (int) ($validated['column_id'] ?? 0);
        if ($systemId <= 0 || $columnId <= 0) {
            return null;
        }

        $path = '/api/v1/system-apps/'.$systemId.'/columns/'.$columnId.'/publish/effective-access';
        $r = Http::timeout(15)->withHeaders([
            'X-Company-Id' => (string) (int) $request->attributes->get('company_id', 0),
            'X-User-Id' => (string) (int) $request->attributes->get('user_id', 0),
        ])->get(rtrim((string) config('atomic.company_url'), '/').$path);

        if ($r->status() === 403) {
            return response()->json($r->json() ?: ['message' => "\u{65e0}\u{6743}\u{8bbf}\u{95ee}\u{8be5}\u{5e94}\u{7528}"], 403);
        }
        if ($r->status() === 404) {
            return response()->json($r->json() ?: ['message' => "\u{672a}\u{627e}\u{5230}"], 404);
        }
        if ($r->failed()) {
            return response()->json([
                'message' => "\u{65e0}\u{6cd5}\u{89e3}\u{6790}\u{8868}\u{5355}\u{53d1}\u{5e03}\u{6743}\u{9650}",
                'upstream_status' => $r->status(),
                'upstream' => $r->json(),
            ], 502);
        }

        $data = $r->json();
        if (! is_array($data)) {
            return response()->json(['message' => "\u{8868}\u{5355}\u{53d1}\u{5e03}\u{6743}\u{9650}\u{8fd4}\u{56de}\u{5f02}\u{5e38}"], 502);
        }

        $canCreate = ! empty($data['can_create']);
        $canRead = ! empty($data['can_read']);
        $canMutate = ! empty($data['can_mutate']);
        // 流程表单已提交数据仅超管可删，forms-service 要按身份判定，data_scope 区分不出来
        $isSuperAdmin = ! empty($data['is_super_admin']);
        $dataScope = isset($data['data_scope']) && is_string($data['data_scope']) ? $data['data_scope'] : '';

        $createdByHeader = '*';
        if (array_key_exists('created_by_user_ids', $data)) {
            $ids = $data['created_by_user_ids'];
            if ($ids === null) {
                $createdByHeader = '*';
            } elseif (is_array($ids)) {
                $normalized = array_values(array_unique(array_filter(
                    array_map(static fn ($id) => (int) $id, $ids),
                    static fn (int $id) => $id > 0
                )));
                $createdByHeader = $normalized === [] ? '' : implode(',', $normalized);
            } else {
                $createdByHeader = '';
            }
        }

        return [
            'X-Form-Access-Enforce' => '1',
            'X-Form-Data-Scope' => $dataScope,
            'X-Form-Created-By-In' => $createdByHeader,
            'X-Form-Can-Create' => $canCreate ? '1' : '0',
            'X-Form-Can-Read' => $canRead ? '1' : '0',
            'X-Form-Can-Mutate' => $canMutate ? '1' : '0',
            'X-Form-Is-Super-Admin' => $isSuperAdmin ? '1' : '0',
        ];
    }

    /**
     * @param  array<string, string>|null  $extraHeaders
     */
    private function formsClient(Request $request, ?array $extraHeaders = null): \Illuminate\Http\Client\PendingRequest
    {
        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);

        $headers = [
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
        ];

        // 表单保存后异步调消息推送引擎需要登录 Bearer；不改写已有业务头。
        $authorization = trim((string) $request->header('Authorization', ''));
        if ($authorization !== '') {
            $headers['Authorization'] = $authorization;
        }

        // 方案 B1：透传应用隔离标识（前端在设计器/数据管理上下文携带 X-System-Id）。
        // 开关关闭或未携带时不下发，forms-service 回退旧单表/集合，行为不变。
        $systemId = (int) $request->headers->get('X-System-Id', 0);
        if ($systemId > 0) {
            $headers['X-System-Id'] = (string) $systemId;
        }

        if (is_array($extraHeaders)) {
            foreach ($extraHeaders as $k => $v) {
                $headers[$k] = (string) $v;
            }
        }

        return Http::timeout(30)->withHeaders($headers);
    }
}
