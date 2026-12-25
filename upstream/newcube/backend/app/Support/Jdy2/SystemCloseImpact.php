<?php

namespace App\Support\Jdy2;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 overlay 新增文件（系统关闭与删除，契约 product/60 §3.3）：关闭、删除之前给人看的清单。只读，各服务分头问，问不到的标 unknown，不挡关闭。
 *   auto   关了以后系统自己会停的
 *   yours  平台不替用户改，要用户自己去处理的
 */
final class SystemCloseImpact
{
    /** @return array{summary: array<string, mixed>|null, can_destroy: bool, auto: list<array<string, mixed>>, yours: list<array<string, mixed>>} */
    public static function of(Request $request, int $id): array
    {
        $cid = GatewayIdentity::companyId($request);
        $uid = GatewayIdentity::userId($request);
        $http = static fn (): PendingRequest => Http::timeout(8)->connectTimeout(2)->acceptJson()->withHeaders(['X-Company-Id' => (string) $cid, 'X-User-Id' => (string) $uid]);
        $url = static fn (string $key): string => rtrim((string) config('atomic.'.$key), '/').'/api/v1';

        $own = self::ask('own', static fn () => $http()->get($url('company_url')."/internal/jdy2/system-apps/{$id}/activity")->throw()->json());
        $rules = self::ask('docgen', static fn (): array => self::rules($http(), $id));
        $flows = self::ask('flows', static fn () => $http()->get($url('data_factory_url').'/internal/jdy2/system-flows', ['system_id' => $id])->throw()->json());
        $forms = self::ask('forms', static fn () => $http()->get($url('forms_url').'/internal/jdy2/system-references', ['system_id' => $id])->throw()->json());

        return [
            'summary' => is_array($own['summary'] ?? null) ? $own['summary'] : null,
            'can_destroy' => GatewayIdentity::isSuperAdmin($cid, $uid),
            'auto' => [
                self::row('approvals', '正在办理的审批（会暂停，恢复后接着办）', self::part($own, 'approvals')),
                self::row('docgen', '自动生成单据的规则（会停止执行）', $rules),
                self::row('push', '表单提醒任务（会停止发送）', self::part($own, 'push_tasks')),
                self::row('shares', '填表链接和二维码（会打不开）', self::ask('shares', static fn (): array => self::list(
                    DB::table(FormShareService::TABLE)->where('company_id', $cid)->where('system_id', $id)->where('enabled', true)->orderBy('id')->pluck('form_title')->all()))),
            ],
            'yours' => [
                self::row('forms', '别的系统里引用了它的表单', $forms),
                self::row('flows', '用到它的数据流', $flows),
                self::row('website', '显示它内容的官网版块', self::ask('website', static fn (): array => self::website($request, $cid, $uid, $id))),
                self::row('market', '应用市场的订阅（费用和自动续费不受影响，需要您自己取消）', self::ask('market', static fn (): array => self::market($cid, $id))),
            ],
        ];
    }

    /** @return array{count: int, items: list<string>} */
    private static function rules(PendingRequest $http, int $id): array
    {
        $token = (string) (config('jdy2_guard.docgen_gateway_token') ?: config('atomic.docgen_internal_token'));
        $base = rtrim((string) config('jdy2_bridge.docgen_url'), '/');
        if ($token === '' || $base === '') {
            throw new \RuntimeException('docgen not configured');
        }
        $names = [];
        foreach (['source_system_id', 'target_system_id'] as $side) {
            foreach ((array) $http->withHeaders(['X-Docgen-Gateway-Token' => $token])->get($base.'/api/v1/docgen/rules', [$side => $id])->throw()->json('items') as $r) {
                if (($r['status'] ?? '') === 'enabled') {
                    $names[(int) $r['id']] = (string) $r['name'];
                }
            }
        }

        return self::list($names);
    }

    /** @return array{count: int, items: list<string>} */
    private static function website(Request $request, int $cid, int $uid, int $id): array
    {
        $token = (string) config('jdy2_website.gateway_token', '');
        $base = rtrim((string) config('jdy2_website.url', ''), '/');
        if (! (bool) config('jdy2_website.enabled', true)) {
            return self::list([]);
        }
        if ($token === '' || $base === '') {
            throw new \RuntimeException('site not configured');
        }
        $r = Http::timeout(8)->connectTimeout(2)->acceptJson()->withHeaders(['X-Site-Gateway-Token' => $token, 'X-Company-Id' => (string) $cid,
            'X-User-Id' => (string) $uid, 'X-Company-Role' => BillingContext::companyRole($request)])->get($base.'/api/v1/website/site');
        if ($r->status() === 404) {
            return self::list([]);
        }
        $names = [];
        $walk = static function (mixed $node, string $page) use (&$walk, &$names, $id): void {
            if (! is_array($node)) {
                return;
            }
            $page = isset($node['sections']) && is_string($node['title'] ?? $node['name'] ?? null) ? (string) ($node['title'] ?? $node['name']) : $page;
            if (is_array($node['source'] ?? null) && (int) ($node['source']['system_id'] ?? 0) === $id) {
                $names[] = $page !== '' ? $page : '官网';
            }
            foreach ($node as $child) {
                $walk($child, $page);
            }
        };
        $walk($r->throw()->json(), '');

        return self::list($names);
    }

    /** @return array{count: int, items: list<string>} */
    private static function market(int $cid, int $id): array
    {
        if (! MarketClient::configured()) {
            return self::list([]);
        }
        $snap = MarketClient::runtimeSnapshot($cid) ?? throw new \RuntimeException('market snapshot unavailable');
        $e = $snap['systems'][$id] ?? null;

        return is_array($e) ? ['count' => 1, 'items' => [(string) ($e['product_name'] ?? $e['name'] ?? '这个系统来自应用市场').(isset($e['expires_at']) ? '，到期 '.substr((string) $e['expires_at'], 0, 10) : '')]] : self::list([]);
    }

    /** @param array<mixed> $names @return array{count: int, items: list<string>} */
    private static function list(array $names): array
    {
        return ['count' => count($names), 'items' => array_slice(array_values(array_map('strval', $names)), 0, 20)];
    }

    private static function part(?array $all, string $key): ?array
    {
        return is_array($all[$key] ?? null) ? $all[$key] : null;
    }

    private static function ask(string $what, callable $do): ?array
    {
        try {
            $r = $do();

            return is_array($r) ? $r : null;
        } catch (Throwable $e) {
            Log::info('jdy2.system_close.impact_unknown', ['what' => $what, 'error' => class_basename($e)]);

            return null;
        }
    }

    /** @return array<string, mixed> */
    private static function row(string $key, string $label, ?array $r): array
    {
        return ['key' => $key, 'label' => $label, 'count' => $r === null ? null : (int) ($r['count'] ?? 0), 'items' => array_values((array) ($r['items'] ?? [])), 'unknown' => $r === null];
    }
}
