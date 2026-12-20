<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 审计修复 Z-146 / Z-086（overlay 新增文件，由 Jdy2PrintGuardServiceProvider 挂到 api 组）。
 *
 * Z-146：上游更新模板时把请求体里的 data 整个放进 Mongo 的 $set，键名不过滤——
 *        带一个 system_id / created_by 就能改掉文档的元数据，带 $ 开头或含点的键会让请求 503。
 *        这里在进控制器之前把这类键去掉。已知的版式键（cells、merges 等）原样保留。
 * Z-086：导出 / 保存的请求体先按大小挡一道；结构上的规模上限在渲染阶段判（Jdy2PrintLimits）。
 */
class Jdy2PrintServiceGuard
{
    /** 前端 PrintTemplateData 的全部顶层键（vueweb form-print/service/print-template-types.ts） */
    private const KNOWN_KEYS = [
        'cells', 'rowHeights', 'colWidths', 'merges', 'printOptions', 'paper',
        'referenceBackground', 'subformRegions', 'repeatRows',
    ];

    /** 文档元数据：只能由服务端写 */
    private const RESERVED_KEYS = [
        '_id', 'id', 'system_id', 'column_id', 'company_id', 'created_by', 'updated_by',
        'created_at', 'updated_at', 'deleted_at', 'mongo_object_id', 'is_default',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $uri = (string) ($request->route()?->uri() ?? '');
        if (! str_starts_with($uri, 'api/v1/print-templates')) {
            return $next($request);
        }

        if (in_array($request->method(), ['POST', 'PUT', 'PATCH'], true)) {
            $maxKb = (int) config('jdy2_print.max_body_kb', 20480);
            $length = (int) $request->headers->get('Content-Length', 0);
            if ($length <= 0) {
                $length = strlen((string) $request->getContent());
            }
            if ($length > $maxKb * 1024) {
                return response()->json(['message' => '请求内容过大，请精简模板或减少导出的数据量'], 413);
            }
        }

        // 保存：POST /print-templates、PUT /print-templates/{id}
        $isSave = ($uri === 'api/v1/print-templates' && $request->isMethod('POST'))
            || ($uri === 'api/v1/print-templates/{id}' && $request->isMethod('PUT'));
        if ($isSave && is_array($data = $request->input('data'))) {
            $request->merge(['data' => $this->sanitizeTemplateData($data)]);
        }

        return $next($request);
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private function sanitizeTemplateData(array $data): array
    {
        $strict = (bool) config('jdy2_print.strict_keys', false);
        $dropped = [];
        $unknown = [];
        foreach (array_keys($data) as $key) {
            $name = (string) $key;
            $illegal = $name === '' || $name[0] === '$' || str_contains($name, '.') || str_contains($name, "\0");
            if ($illegal || in_array($name, self::RESERVED_KEYS, true)) {
                $dropped[] = mb_substr($name, 0, 64);
                unset($data[$key]);

                continue;
            }
            if (! in_array($name, self::KNOWN_KEYS, true)) {
                $unknown[] = mb_substr($name, 0, 64);
                if ($strict) {
                    unset($data[$key]);
                }
            }
        }
        if ($dropped !== [] || $unknown !== []) {
            Log::warning('jdy2.print.template_keys_filtered', [
                'dropped' => $dropped,
                'unknown' => $unknown,
                'strict' => $strict,
            ]);
        }

        return $data;
    }
}
