<?php

namespace App\Docgen\Platform;

use App\Docgen\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * 系统关闭与删除（契约 product/60 §4）：规则两头的系统还能不能用。
 * 问 company-service；问不到抛 PlatformUnavailable（过一会儿再试，不能当成没关）。对方还没有这个接口（404）当作都能用。
 */
final class ShutSystems
{
    /** 几秒内不重复问：一批任务会连着问很多次 */
    private const TTL = 5;

    public function __construct(private readonly CompanyContext $context) {}

    /**
     * @param  int  $asUserId  规则最后修改人，后台任务一律用他的身份问
     * @param  array<int, string>  $systems  系统号 => 「来源」「目标」
     * @return array{state: 'closed'|'gone', message: string}|null  都能用返回 null
     */
    public function why(int $asUserId, array $systems): ?array
    {
        $s = $this->states($asUserId);
        foreach (['gone' => '已删除', 'closed' => '已关闭'] as $state => $say) {
            foreach ($systems as $id => $side) {
                if (in_array((int) $id, $s[$state], true)) {
                    $name = (string) ($s['names'][$id] ?? '');

                    return ['state' => $state, 'message' => $side.'系统'.($name === '' ? '' : "「{$name}」").$say.'，没有执行'];
                }
            }
        }

        return null;
    }

    /** @return array{closed: list<int>, gone: list<int>, names: array<int, string>} */
    private function states(int $asUserId): array
    {
        $key = 'docgen:shut:'.$this->context->id();
        $s = Cache::get($key);
        if (is_array($s)) {
            return $s;
        }
        try {
            $r = Http::timeout(5)->acceptJson()->withHeaders(ServiceAuth::identity($this->context->id(), $asUserId))
                ->get(rtrim((string) config('docgen.company_url'), '/').'/api/v1/internal/jdy2/system-apps/states');
        } catch (Throwable $e) {
            throw new PlatformUnavailable(class_basename($e), 0, $e);
        }
        if (! $r->successful() && $r->status() !== 404) {
            throw new PlatformUnavailable('company-service '.$r->status());
        }
        $ids = static fn (string $k): array => $r->successful() ? array_map('intval', (array) ($r->json($k) ?? [])) : [];
        $s = ['closed' => $ids('closed'), 'gone' => $ids('gone'), 'names' => $r->successful() ? (array) ($r->json('names') ?? []) : []];
        Cache::put($key, $s, self::TTL);

        return $s;
    }
}
