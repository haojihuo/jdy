<?php

namespace Tests\Feature;

use App\Http\Middleware\AiAccessControl;
use App\Http\Middleware\PlanGate;
use App\Http\Middleware\RequireGatewayToken;
use App\Http\Middleware\RequireInternalToken;
use App\Http\Support\RouteRel;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\TestCase;

/**
 * 路由覆盖（审计 Z-023 / Z-045）：权限和额度都按「路由定义」判定，所以路由表本身必须自洽——
 *   - 内部形状的路由都在内部分组（只认内部口令），业务路由都不在；
 *   - 每条非 GET 的业务路由，要么在额度清单（COSTLY）里，要么在豁免名单（FREE）里。
 * 新增路由忘了归类时，这里会失败并指出是哪一条。
 */
class RouteCoverageTest extends TestCase
{
    /** @return list<array{rel: string, methods: list<string>, middleware: list<string>}> */
    private function aiRoutes(): array
    {
        $out = [];
        /** @var Route $route */
        foreach (RouteFacade::getRoutes() as $route) {
            $rel = RouteRel::fromUri($route->uri());
            if ($rel === null) {
                continue;
            }
            $out[] = [
                'rel' => $rel,
                'methods' => array_values(array_diff($route->methods(), ['HEAD'])),
                'middleware' => $route->gatherMiddleware(),
            ];
        }

        return $out;
    }

    public function test_there_are_ai_routes_at_all(): void
    {
        $this->assertGreaterThan(100, count($this->aiRoutes()));
    }

    public function test_internal_routes_live_only_in_the_internal_token_group(): void
    {
        $internal = 0;
        foreach ($this->aiRoutes() as $r) {
            $label = implode('|', $r['methods']).' '.$r['rel'];
            if (RouteRel::isInternal($r['rel'])) {
                $internal++;
                $this->assertContains(RequireInternalToken::class, $r['middleware'], "内部接口没挂内部口令中间件：{$label}");
                $this->assertNotContains(AiAccessControl::class, $r['middleware'], "内部接口不该进业务分组：{$label}");
            } else {
                $this->assertNotContains(RequireInternalToken::class, $r['middleware'], "业务接口被放进了内部分组：{$label}");
                $this->assertContains(RequireGatewayToken::class, $r['middleware'], "业务接口没挂网关口令中间件：{$label}");
                $this->assertContains(AiAccessControl::class, $r['middleware'], "业务接口没挂访问控制：{$label}");
                $this->assertContains(PlanGate::class, $r['middleware'], "业务接口没挂额度闸门：{$label}");
            }
        }
        // internal/usage ×2、managed-system-ids、import-runs ×4、sync-runs ×2、demo-runs、demo-data/rows
        // + W3 客户统计 internal/customer-stats ×3（routes/customer_stats.php）
        // + D1（契约 37）AI 搭建凭证 internal/cube/tickets ×2（routes/cube_build.php）
        // + XH（S19 M2）外部 AI 授权只读 internal/tools/consent（page-service 调）
        $this->assertSame(17, $internal);
    }

    public function test_every_write_route_is_either_costly_or_explicitly_free(): void
    {
        $unclassified = [];
        foreach ($this->aiRoutes() as $r) {
            if (RouteRel::isInternal($r['rel'])) {
                continue;
            }
            foreach ($r['methods'] as $method) {
                if (in_array($method, ['GET', 'OPTIONS'], true)) {
                    continue;
                }
                if (PlanGate::costly($r['rel'], $method) === null && ! PlanGate::free($r['rel'])) {
                    $unclassified[] = $method.' '.$r['rel'];
                }
            }
        }

        $this->assertSame([], $unclassified, '这些写路由既不在 PlanGate::COSTLY 也不在 PlanGate::FREE，新增路由必须二选一');
    }

    public function test_model_calling_entries_are_costly(): void
    {
        // 审计点名的几个漏网入口 + 原有清单的代表
        foreach ([
            ['tools/draft', 'POST'], ['tools/*/refine', 'POST'], ['tools/*/batch', 'POST'], ['tools/*/run', 'POST'], ['tools/*/test', 'POST'],
            ['sessions/*/publish', 'POST'], ['sessions/*/demo-data', 'POST'], ['sessions/*/pipeline/start', 'POST'],
            ['sessions/*/modify', 'POST'], ['sessions/*/chat', 'POST'], ['sessions', 'POST'],
            ['insight/reports', 'POST'], ['insight/reports/*/regenerate', 'POST'], ['insight/sessions/*/chat/stream', 'POST'],
            ['experts/*/knowledge', 'POST'], ['experts/*/knowledge/*/compile', 'POST'],
        ] as [$rel, $method]) {
            $this->assertNotNull(PlanGate::costly($rel, $method), "{$method} {$rel} 应当判额");
        }

        // 发布本身不花钱：不带 demo_data 时放行
        $this->assertNull(PlanGate::costly('sessions/*/publish', 'POST', static fn (): bool => false));
        // 同模板的 PUT / DELETE 不调模型
        $this->assertNull(PlanGate::costly('sessions/*/outline', 'PUT'));
        $this->assertNull(PlanGate::costly('sessions/*/demo-data', 'DELETE'));
        $this->assertNull(PlanGate::costly('insight/reports/*', 'DELETE'));
    }

    public function test_every_costly_pattern_matches_a_real_route(): void
    {
        // 清单里写了、路由表里却没有的条目就是「对不上」——以前 tools/(ai-draft|ai-refine) 就是这么漏的
        $rels = [];
        foreach ($this->aiRoutes() as $r) {
            foreach ($r['methods'] as $method) {
                if (! in_array($method, ['GET', 'OPTIONS'], true)) {
                    $rels[] = $r['rel'];
                }
            }
        }
        foreach (PlanGate::COSTLY as [$pattern]) {
            $hit = array_filter($rels, static fn (string $rel): bool => preg_match($pattern, $rel) === 1);
            $this->assertNotEmpty($hit, "PlanGate::COSTLY 里的 {$pattern} 没有命中任何写路由");
        }
        foreach (array_keys(PlanGate::COSTLY_WHEN) as $rel) {
            $this->assertContains($rel, $rels);
        }
    }
}
