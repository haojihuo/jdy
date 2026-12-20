<?php

namespace App\Billing\Cost;

use App\Billing\Upstream\UpstreamClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 企业的名字、当前套餐、收不收费。只读，不发起任何写。
 * 收费 = 不是平台企业、套餐不是内部无限版（INTERNAL）/ 沙箱（SANDBOX）。按「现在」的套餐判断（交接单 §6 已知局限）。
 */
final class CompanyDirectory
{
    private const NON_CHARGING_EDITIONS = ['INTERNAL', 'SANDBOX'];

    /** @var array<int, array{name: string, edition: string, edition_name: string, charging: bool, platform: bool}> */
    private array $cache = [];

    public function __construct(private readonly UpstreamClient $upstream) {}

    /**
     * @param  list<int>  $ids
     * @return array<int, array{name: string, edition: string, edition_name: string, charging: bool, platform: bool}>
     */
    public function describe(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $missing = array_values(array_filter($ids, fn (int $id): bool => ! isset($this->cache[$id])));
        if ($missing !== []) {
            $editions = DB::table('subscriptions')->whereIn('company_id', $missing)->pluck('edition_code', 'company_id')->all();
            $editionNames = DB::table('editions')->pluck('name', 'code')->all();
            $platformIds = array_map('intval', (array) config('billing.platform_company_ids', []));
            $platformFlag = DB::table('company_settings')->whereIn('company_id', $missing)->where('is_platform', true)->pluck('company_id')->map(fn ($v) => (int) $v)->all();
            $names = $this->names($missing);
            foreach ($missing as $id) {
                $ed = (string) ($editions[$id] ?? '');
                $platform = $id > 0 && (in_array($id, $platformIds, true) || in_array($id, $platformFlag, true));
                $this->cache[$id] = [
                    'name' => $id === 0 ? '（没有企业：平台自己发的）' : ($names[$id] ?? ($platform ? '平台自己（#'.$id.'）' : '企业 #'.$id)),
                    'edition' => $ed,
                    'edition_name' => $platform ? '平台企业' : ($ed === '' ? '没有套餐' : (string) ($editionNames[$ed] ?? $ed)),
                    'charging' => $id > 0 && ! $platform && ! in_array($ed, self::NON_CHARGING_EDITIONS, true),
                    'platform' => $platform || $id === 0,
                ];
            }
        }

        return array_intersect_key($this->cache, array_flip($ids));
    }

    /** @param list<int> $ids @return array<int, string> 公司服务不通时回空，页面显示「企业 #id」 */
    private function names(array $ids): array
    {
        $ids = array_values(array_filter($ids, fn (int $id): bool => $id > 0));
        if ($ids === []) {
            return [];
        }
        $key = 'cost:names:'.md5(implode(',', $ids));
        try {
            return Cache::remember($key, 600, function () use ($ids): array {
                $out = [];
                $body = $this->upstream->resolveNames($ids);
                foreach ((array) ($body['items'] ?? $body['data']['items'] ?? []) as $it) {
                    $out[(int) ($it['company_id'] ?? 0)] = (string) ($it['company_name'] ?? '');
                }

                return array_filter($out, fn (string $n): bool => $n !== '');
            });
        } catch (Throwable) {
            return [];
        }
    }
}
