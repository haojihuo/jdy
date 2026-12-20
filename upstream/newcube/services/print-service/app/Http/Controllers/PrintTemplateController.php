<?php

namespace App\Http\Controllers;

use App\Domain\Forms\FormsDefinitionClient;
use App\Domain\Org\CompanyOrgClient;
use App\Domain\PrintTemplate\PrintTemplateService;
use App\Domain\PrintTemplate\TemplateRenderService;
use App\Infrastructure\Pdf\GotenbergClient;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * 打印模板 REST：取头 + 校验 + 调 Service。
 *
 * 请求头：X-Company-Id（必填）、X-System-Id（必填）、X-User-Id（可选）。
 * 列表 Query / 创建 Body 的 system_id 兼容保留，必须与 X-System-Id 一致。
 */
class PrintTemplateController extends Controller
{
    public function __construct(
        private readonly PrintTemplateService $templates,
        private readonly TemplateRenderService $renderer,
        private readonly FormsDefinitionClient $definitions,
        private readonly CompanyOrgClient $organization,
        private readonly GotenbergClient $gotenberg,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $companyId = $this->requireCompanyId($request);
        $systemId = $this->requireSystemId($request);
        $this->assertSystemIdMatches(
            $request->query('system_id'),
            $systemId,
            'query',
            $request->query->has('system_id')
        );

        $columnId = (int) $request->query('column_id', 0);
        if ($columnId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('PRINT_COLUMN_REQUIRED', 'common.print_column_required', 422);
        }

        $list = $this->templates->list($companyId, $systemId, $columnId);

        return response()->json(['data' => $list]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $companyId = $this->requireCompanyId($request);
        $systemId = $this->requireSystemId($request);

        $result = $this->templates->show($companyId, $id, $systemId);

        return response()->json($result);
    }

    public function store(Request $request): JsonResponse
    {
        $companyId = $this->requireCompanyId($request);
        $systemId = $this->requireSystemId($request);
        $createdBy = (int) $request->headers->get('X-User-Id', 0);

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
            'column_id' => 'required|integer|min:1',
            'name' => 'required|string|max:128',
            'data' => 'required|array',
        ]);

        $this->assertSystemIdMatches($validated['system_id'], $systemId, 'body');

        $result = $this->templates->store(
            $companyId,
            $createdBy,
            $systemId,
            (int) $validated['column_id'],
            $validated['name'],
            $validated['data'],
        );

        return response()->json($result, 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $companyId = $this->requireCompanyId($request);
        $systemId = $this->requireSystemId($request);

        $validated = $request->validate([
            'name' => 'required|string|max:128',
            'data' => 'required|array',
        ]);

        $this->templates->update(
            $companyId,
            $id,
            $systemId,
            $validated['name'],
            $validated['data'],
        );

        return response()->json(['message' => 'ok']);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $companyId = $this->requireCompanyId($request);
        $systemId = $this->requireSystemId($request);

        $this->templates->destroy($companyId, $id, $systemId);

        return response()->json(['message' => 'deleted']);
    }

    public function setDefault(Request $request, int $id): JsonResponse
    {
        $companyId = $this->requireCompanyId($request);
        $systemId = $this->requireSystemId($request);

        $this->templates->setDefault($companyId, $id, $systemId);

        return response()->json(['message' => 'ok']);
    }

    public function export(Request $request, int $id): JsonResponse|Response
    {
        $companyId = $this->requireCompanyId($request);
        $systemId = $this->requireSystemId($request);
        $validated = $request->validate([
            'instance_data' => 'sometimes|array',
            'instance_data.root_values' => 'sometimes|array',
            'instance_data.subform_values' => 'sometimes|array',
            'template_data' => 'sometimes|array',
            'template_name' => 'sometimes|string|max:128',
        ]);

        // 即使携带临时模板数据，也必须先按租户和应用范围确认模板存在。
        $template = $this->templates->show($companyId, $id, $systemId);
        $templateData = array_key_exists('template_data', $validated)
            ? $validated['template_data']
            : $template['data'];
        $templateName = (string) ($validated['template_name'] ?? $template['template']['name'] ?? '打印模板');
        $instance = $validated['instance_data'] ?? [];
        $html = $this->renderTemplate(
            $template,
            $templateData,
            [$instance],
            $companyId,
            $request->header('Authorization'),
        )[0];

        $pdf = $this->gotenberg->convertHtml($html);
        if ($pdf === null) {
            return response()->json([
                'html' => $html,
                'message' => 'Gotenberg not available, returning HTML',
            ]);
        }

        return $this->pdfResponse($pdf, $templateName);
    }

    public function exportBatch(Request $request, int $id): JsonResponse|Response
    {
        $companyId = $this->requireCompanyId($request);
        $systemId = $this->requireSystemId($request);
        $validated = $request->validate([
            'instances' => 'required|array|min:1|max:50',
            'instances.*' => 'array',
            'instances.*.root_values' => 'sometimes|array',
            'instances.*.subform_values' => 'sometimes|array',
        ]);

        $template = $this->templates->show($companyId, $id, $systemId);
        $htmlPages = $this->renderTemplate(
            $template,
            $template['data'],
            $validated['instances'],
            $companyId,
            $request->header('Authorization'),
        );
        $pdf = $this->gotenberg->convertHtml(
            $this->combineHtmlPages($htmlPages),
            60 + count($htmlPages) * 5,
        );

        if ($pdf === null) {
            return response()->json([
                'html_pages' => count($htmlPages),
                'message' => 'PDF 渲染失败或 Gotenberg 服务不可用，请减少数据量后重试',
            ], 504);
        }

        return $this->pdfResponse($pdf, (string) ($template['template']['name'] ?? '批量导出'), '_batch');
    }

    /**
     * @param  array{template: array<string, mixed>, data: array<string, mixed>}  $template
     * @param  array<string, mixed>  $templateData
     * @param  list<array<string, mixed>>  $instances
     * @return list<string>
     */
    private function renderTemplate(
        array $template,
        array $templateData,
        array $instances,
        int $companyId,
        ?string $authorization,
    ): array {
        $templateMeta = $template['template'];
        $fieldDefinitions = $this->definitions->fieldSchema(
            $companyId,
            (int) $templateMeta['system_id'],
            (int) $templateMeta['column_id'],
            $authorization,
        );

        $this->configureOrganizationNameMaps($fieldDefinitions, $instances, $companyId, $authorization);

        return array_map(
            fn (array $instance): string => $this->renderer->render($templateData, $instance, $fieldDefinitions),
            $instances,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $fieldDefinitions
     * @param  list<array<string, mixed>>  $instances
     */
    private function configureOrganizationNameMaps(
        array $fieldDefinitions,
        array $instances,
        int $companyId,
        ?string $authorization,
    ): void {
        $memberIds = $this->collectReferencedIds(
            $fieldDefinitions,
            $instances,
            ['member_picker', 'member_multi'],
        );
        $departmentIds = $this->collectReferencedIds(
            $fieldDefinitions,
            $instances,
            ['department_picker', 'department_multi'],
        );

        $this->renderer->setMemberNameMap(
            $memberIds === [] ? [] : $this->organization->memberNameMap($companyId, $memberIds, $authorization),
        );
        $this->renderer->setDeptNameMap(
            $departmentIds === [] ? [] : $this->organization->departmentNameMap($companyId, $departmentIds, $authorization),
        );
    }

    /**
     * @param  list<array<string, mixed>>  $fieldDefinitions
     * @param  list<array<string, mixed>>  $instances
     * @param  list<string>  $types
     * @return list<string>
     */
    private function collectReferencedIds(array $fieldDefinitions, array $instances, array $types): array
    {
        $codes = [];
        foreach ($fieldDefinitions as $definition) {
            $code = trim((string) ($definition['code'] ?? ''));
            if ($code !== '' && in_array($definition['type'] ?? null, $types, true)) {
                $codes[] = $code;
            }
        }

        $ids = [];
        foreach ($instances as $instance) {
            $rootValues = $instance['root_values'] ?? [];
            if (! is_array($rootValues)) {
                continue;
            }

            foreach ($codes as $code) {
                if (array_key_exists($code, $rootValues)) {
                    $this->appendIds($rootValues[$code], $ids);
                }
            }
        }

        return array_keys($ids);
    }

    /**
     * @param  array<string, true>  $ids
     */
    private function appendIds(mixed $value, array &$ids): void
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                $this->appendIds($item, $ids);
            }

            return;
        }

        foreach (explode(',', trim((string) $value)) as $id) {
            $id = trim($id);
            if ($id !== '') {
                $ids[$id] = true;
            }
        }
    }

    /**
     * 将多个完整 HTML 文档合并为一个有效文档，并在实例之间强制分页。
     *
     * @param  list<string>  $htmlPages
     */
    private function combineHtmlPages(array $htmlPages): string
    {
        $bodies = [];
        foreach ($htmlPages as $html) {
            if (preg_match('/<body[^>]*>(.*)<\\/body>/is', $html, $matches) === 1) {
                $bodies[] = $matches[1];
            } else {
                $bodies[] = $html;
            }
        }

        return '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>'
            .implode('<div style="page-break-after: always;"></div>', $bodies)
            .'</body></html>';
    }

    private function pdfResponse(string $pdf, string $templateName, string $suffix = ''): Response
    {
        $baseName = preg_replace('/[^\\pL\\pN._-]+/u', '_', trim($templateName)) ?: 'print-template';
        $filename = trim($baseName, '._').$suffix.'.pdf';
        $disposition = HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            $filename,
            'print-template'.$suffix.'.pdf',
        );

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition,
        ]);
    }

    private function requireCompanyId(Request $request): int
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($companyId <= 0) {
            throw new HttpResponseException(\Newcube\Nacos\Api\ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 422));
        }

        return $companyId;
    }

    private function requireSystemId(Request $request): int
    {
        $systemId = (int) $request->headers->get('X-System-Id', 0);
        if ($systemId <= 0) {
            throw new HttpResponseException(response()->json([
                'message' => 'system_id is required (header X-System-Id)',
            ], 422));
        }

        return $systemId;
    }

    /**
     * @param  bool  $explicitlyProvided  Query 未传 system_id 时可省略；一旦显式传入（含 0）必须与头一致
     */
    private function assertSystemIdMatches(
        mixed $provided,
        int $headerSystemId,
        string $source,
        bool $explicitlyProvided = true
    ): void {
        if ($source === 'query' && ! $explicitlyProvided) {
            return;
        }

        $providedId = (int) $provided;
        if ($providedId !== $headerSystemId) {
            throw new HttpResponseException(response()->json([
                'message' => "system_id in {$source} must match header X-System-Id",
            ], 422));
        }
    }
}
