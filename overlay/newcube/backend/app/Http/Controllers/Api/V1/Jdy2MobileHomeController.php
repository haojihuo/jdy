<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Jdy2\MobileHomePlan;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * jdy2 overlay 新增文件：手机端产品首页（契约 product/79）。
 *
 * 栏目和权限（company-service）拿不到就整个失败，手机端回到老页面；
 * 「我填过什么」（forms-service）、「从哪来」（docgen-service）拿不到时少显示对应的一块并写进 partial，不猜。
 */
class Jdy2MobileHomeController extends Controller
{
    /** 数据工厂的应用号，和电脑端 VITE_DF_APP_ID 的缺省值一致 */
    private const DF_APP_ID = 1;

    public function state(Request $request): JsonResponse
    {
        if ($deny = $this->context($request, $companyId, $userId)) {
            return $deny;
        }
        try {
            $r = $this->company($companyId, $userId)->get($this->companyUrl('/mobile-home/state'));
            if ($r->successful() && is_array($r->json())) {
                return response()->json(['enabled' => (bool) $r->json('enabled'), 'all' => (bool) $r->json('all'), 'systems' => (object) (array) $r->json('systems')]);
            }
        } catch (\Throwable) {
            // 落到下面按关处理
        }

        return response()->json(['enabled' => false, 'all' => false, 'systems' => (object) []]);
    }

    public function show(Request $request, int $systemAppId): JsonResponse
    {
        if ($deny = $this->context($request, $companyId, $userId)) {
            return $deny;
        }
        try {
            $r = $this->company($companyId, $userId)->get($this->companyUrl('/system-apps/'.$systemAppId.'/mobile-home'));
        } catch (\Throwable) {
            return $this->busy();
        }
        if (! $r->successful()) {
            return $r->status() >= 500 ? $this->busy() : response()->json($r->json() ?? ['message' => '打不开这个系统'], $r->status());
        }
        if ($r->json('enabled') !== true || ! is_array($r->json('columns'))) {
            return response()->json(['enabled' => false]);
        }

        $partial = [];
        $mine = $this->optional('forms', $partial, fn (): Response => Http::timeout(5)->acceptJson()
            ->withHeaders(['X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId, 'X-System-Id' => (string) $systemAppId])
            ->get(rtrim((string) config('atomic.forms_url'), '/').'/api/v1/forms/mobile-home', ['system_id' => $systemAppId]));
        $recent = array_values(array_filter((array) ($mine['recent'] ?? []), 'is_array'));
        $origins = $this->optional('docgen', $partial, fn (): Response => Http::timeout(5)->acceptJson()->asJson()
            ->withHeaders(['X-Docgen-Gateway-Token' => self::docgenToken(), 'X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId])
            ->post(rtrim((string) config('atomic.docgen_url'), '/').'/api/v1/docgen/rules/origins', ['system_id' => $systemAppId, 'record_ids' => array_column($recent, 'record_id')]));

        $plan = MobileHomePlan::build(
            $r->json('columns'),
            array_map('intval', (array) ($mine['usage'] ?? [])),
            (array) ($origins['targets'] ?? []),
            array_map('intval', (array) ($origins['feeds'] ?? [])),
        );

        // 程序生成的单子也算在上报人名下，不能当成「我填的」。哪些是生成的问不到时，锁住的表一定是生成的，先去掉
        $kinds = array_column($plan['columns'], 'kind', 'id');
        $generated = array_flip((array) ($origins['generated'] ?? []));
        $keep = static fn (array $row): bool => isset($kinds[(int) $row['column_id']])
            && $kinds[(int) $row['column_id']] !== 'auto' && ! isset($generated[strtolower((string) $row['record_id'])]);

        return response()->json([
            'enabled' => true,
            'is_super_admin' => $r->json('is_super_admin') === true,
            'intro' => '',
            'configured' => false,
            'actions' => $plan['actions'],
            'columns' => $plan['columns'],
            'recent' => array_values(array_filter($recent, $keep)),
            'drafts' => array_values(array_filter((array) ($mine['drafts'] ?? []), static fn ($d): bool => is_array($d) && ($kinds[(int) ($d['column_id'] ?? 0)] ?? '') === 'fill')),
            'partial' => $partial,
        ]);
    }

    /** 统计页的数从哪几张表来。他看不到的来源不给名字，只回 source_hidden */
    public function sources(Request $request, int $systemAppId, int $columnId): JsonResponse
    {
        if ($deny = $this->context($request, $companyId, $userId)) {
            return $deny;
        }
        $none = ['sources' => [], 'source_hidden' => false];
        try {
            $pub = $this->company($companyId, $userId)->get($this->companyUrl('/system-apps/'.$systemAppId.'/columns/'.$columnId.'/aggregate/published'));
            if (! $pub->successful()) {
                return response()->json($pub->json() ?? ['message' => '打不开'], $pub->status() >= 500 ? 502 : $pub->status());
            }
            $flowId = (int) $pub->json('schema.source.flowId');
            if ($flowId <= 0) {
                return response()->json($none);
            }
            $info = Http::timeout(10)->acceptJson()->withHeaders(['X-Company-Id' => (string) $companyId])
                ->get(rtrim((string) config('atomic.data_factory_url'), '/').'/api/v1/internal/data-factory/dashboard-query/flows/'.$flowId.'/fields', ['app_id' => self::DF_APP_ID]);
            $forms = $info->successful() ? $info->json('source_forms') : null;
            if (! is_array($forms)) {
                return response()->json($none);
            }
            $out = $none;
            $names = [];
            foreach (array_slice($forms, 0, 20) as $f) {
                $sys = (int) ($f['system_id'] ?? 0);
                $col = (int) ($f['column_id'] ?? 0);
                $names[$sys] ??= $sys > 0 ? $this->visibleNames($companyId, $userId, $sys) : [];
                if (isset($names[$sys][$col])) {
                    $out['sources'][] = ['system_id' => $sys, 'column_id' => $col] + $names[$sys][$col];
                } else {
                    $out['source_hidden'] = true;
                }
            }

            return response()->json($out);
        } catch (\Throwable) {
            return response()->json($none);
        }
    }

    /** @return array<int, array{name: string, node_type: string}> */
    private function visibleNames(int $companyId, int $userId, int $systemId): array
    {
        $r = $this->company($companyId, $userId)->get($this->companyUrl('/system-apps/'.$systemId.'/columns/visible-tree'));
        $out = [];
        $walk = static function (array $nodes) use (&$walk, &$out): void {
            foreach ($nodes as $n) {
                if (is_array($n)) {
                    if (($n['node_type'] ?? '') !== 'group') {
                        $out[(int) ($n['id'] ?? 0)] = ['name' => (string) ($n['name'] ?? ''), 'node_type' => (string) ($n['node_type'] ?? '')];
                    }
                    $walk((array) ($n['children'] ?? []));
                }
            }
        };
        $r->successful() && is_array($r->json()) && $walk($r->json());

        return $out;
    }

    /** @param  callable(): Response  $call */
    private function optional(string $part, array &$partial, callable $call): array
    {
        try {
            $r = $call();
            if ($r->successful() && is_array($r->json())) {
                return $r->json();
            }
            $why = 'http '.$r->status();
        } catch (\Throwable $e) {
            $why = $e::class;
        }
        Log::warning('jdy2.mobile_home.partial', ['part' => $part, 'why' => $why]);
        $partial[] = $part;

        return [];
    }

    private function context(Request $request, ?int &$companyId, ?int &$userId): ?JsonResponse
    {
        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);

        return $companyId > 0 && $userId > 0 ? null : response()->json(['message' => '缺少登录信息'], 401);
    }

    /** 服务间口令由 Jdy2GatewayGuardServiceProvider 统一带 */
    private function company(int $companyId, int $userId): PendingRequest
    {
        return Http::timeout((int) config('atomic.company_timeout', 15))->acceptJson()
            ->withHeaders(['X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId]);
    }

    private function companyUrl(string $path): string
    {
        return rtrim((string) config('atomic.company_url'), '/').'/api/v1'.$path;
    }

    /** 和 DocgenBridgeController 取法一样 */
    private static function docgenToken(): string
    {
        return (string) config('jdy2_guard.docgen_gateway_token', '') ?: (string) config('atomic.docgen_internal_token');
    }

    private function busy(): JsonResponse
    {
        return response()->json(['message' => '服务暂时不可用，请稍后重试'], 502);
    }
}
