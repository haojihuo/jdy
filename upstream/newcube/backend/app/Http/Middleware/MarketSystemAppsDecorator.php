<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\MarketClient;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 系统列表响应装饰（overlay 新增文件，市场 MG 包；契约 product/15 §6.1-5；M3 §5.2 第一行、§5.3）。写法照 HideAiManagedSystemApps。
 *
 * 只处理 GET system-apps、system-apps/accessible、system-apps/designable、system-apps/{id} 的 200 JSON：
 *   - 市场装的系统加字段 license_state、license_mode、market_product_id、market_license_id、license_group（normal|expired）、
 *     protect_design（托管 = true）；前端据此出续费横幅、「已到期」分组、隐藏设计入口。
 *   - 闸门 on 时：SUSPENDED / REVOKED / EXPIRED / REFUNDED 的排到列表最后（「已到期」分组）；托管系统和已停用的从 designable 里拿掉
 *     （照 HideAiManagedSystemApps：可搭建列表里看不到，设计入口就没了）。off / shadow 时只加字段不改顺序与成员，不影响现有行为。
 * /users/menu 里没有系统条目（菜单是固定 routeKey；运行态系统清单来自 system-apps/accessible），所以不改菜单。
 * 快照拿不到 / 为空：原样返回。
 */
class MarketSystemAppsDecorator
{
    private const SUSPENDED = ['SUSPENDED', 'REVOKED', 'EXPIRED', 'REFUNDED'];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (! $request->isMethod('GET')) {
            return $response;
        }
        $path = GatewayIdentity::apiPath($request);
        if ($path === null || preg_match('#^system-apps(/accessible|/designable|/\d+)?$#', $path) !== 1) {
            return $response;
        }
        if (! $response instanceof JsonResponse || $response->getStatusCode() !== 200) {
            return $response;
        }
        $companyId = GatewayIdentity::companyId($request);
        if ($companyId <= 0 || ! MarketClient::configured()) {
            return $response;
        }
        $snap = MarketClient::runtimeSnapshot($companyId);
        if ($snap === null || $snap['systems'] === []) {
            return $response;
        }
        $on = EnforceMarketLicense::mode() === EnforceMarketLicense::MODE_ON;
        $designable = $path === 'system-apps/designable';

        $data = $response->getData(true);
        if (is_array($data) && array_is_list($data)) {
            $response->setData($this->decorateList($data, $snap['systems'], $on, $designable));
        } elseif (is_array($data) && isset($data['data']) && is_array($data['data']) && array_is_list($data['data'])) {
            $data['data'] = $this->decorateList($data['data'], $snap['systems'], $on, $designable);
            $response->setData($data);
        } elseif (is_array($data) && isset($data['items']) && is_array($data['items']) && array_is_list($data['items'])) {
            $data['items'] = $this->decorateList($data['items'], $snap['systems'], $on, $designable);
            $response->setData($data);
        } elseif (is_array($data) && isset($data['id'])) {
            $response->setData($this->decorate($data, $snap['systems']));
        } elseif (is_array($data) && isset($data['data']['id']) && is_array($data['data'])) {
            $data['data'] = $this->decorate($data['data'], $snap['systems']);
            $response->setData($data);
        }

        return $response;
    }

    /**
     * @param  list<mixed>  $items
     * @param  array<int, array<string, mixed>>  $systems
     * @return list<mixed>
     */
    private function decorateList(array $items, array $systems, bool $on, bool $designable): array
    {
        $normal = [];
        $expired = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                $normal[] = $item;
                continue;
            }
            $item = $this->decorate($item, $systems);
            if (! isset($item['license_state'])) {
                $normal[] = $item;
                continue;
            }
            if ($on && $designable && ($item['protect_design'] || $item['license_group'] === 'expired')) {
                continue;
            }
            if ($on && $item['license_group'] === 'expired') {
                $expired[] = $item;
            } else {
                $normal[] = $item;
            }
        }

        return array_merge($normal, $expired);
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<int, array<string, mixed>>  $systems
     * @return array<string, mixed>
     */
    private function decorate(array $item, array $systems): array
    {
        $sid = (int) ($item['id'] ?? $item['system_app_id'] ?? $item['system_id'] ?? 0);
        $entry = $systems[$sid] ?? null;
        if (! is_array($entry)) {
            return $item;
        }
        $state = (string) ($entry['state'] ?? '');
        $item['license_state'] = $state;
        $item['license_mode'] = (string) ($entry['mode'] ?? '');
        $item['market_product_id'] = $entry['product_id'] ?? null;
        $item['market_license_id'] = $entry['license_id'] ?? null;
        $item['license_expires_at'] = $entry['expires_at'] ?? null;
        $item['license_group'] = in_array($state, self::SUSPENDED, true) ? 'expired' : 'normal';
        $item['protect_design'] = ($entry['mode'] ?? '') === 'MANAGED';

        return $item;
    }
}
