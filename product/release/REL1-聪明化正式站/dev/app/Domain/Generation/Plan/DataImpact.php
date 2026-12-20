<?php

namespace App\Domain\Generation\Plan;

use App\Domain\Actions\ActionRefused;
use App\Domain\Actions\Data\FormsClient;
use App\Insight\Access\ScopeResolver;
use App\Models\AiGenImportRun;
use App\Models\AiGenPlan;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 已有数据条数（契约 43 · 4.5）。只查删除 / 挪走 / 改类型 / 会失效 / 整张删除 / 只被引用的单据，其余不查。
 *
 *  - 用当前请求人的数据权限（FormAccess）；不是全量就不报数字（unknown/no_full_scope），绝不用平台超管代查。
 *  - 栏目 key → 平台栏目 id 只认本会话自己最近一次结构导入的 id_map，且只认本会话蓝图里的单据；
 *    找不到、或一个平台栏目被两张单据认领（混进了别的系统）→ not_mapped，不连平台。
 *  - 「填过」用非空筛选；平台不支持就 unknown/unsupported，不写 0。
 *  - 每张单据一个请求，总预算 8 秒，超了的 unknown/timeout。
 *  - 缓存（越权复查 P-1）：按「计划 + 原型 hash + 请求人 + 他对每张单据的权限范围」分开存，60 秒。
 *    一张全量的单据都没有的人：不连平台、不缓存（反正都是 unknown）。不再写计划行 impact_json，
 *    原型接口也不再并入条数（条数只走 /impact），免得一个人查到的数字被别人看到。
 */
class DataImpact
{
    public const TTL_SECONDS = 60;

    public const BUDGET_SECONDS = 8.0;

    public function __construct(private readonly ScopeResolver $scopes) {}

    /** @return array{fetched_at: string, records: array, items: array, flows: array} */
    public function fetch(AiGenSession $session, AiGenPlan $plan, int $userId): array
    {
        $preview = is_array($plan->preview_json) ? $plan->preview_json : [];
        $targets = self::targets($preview);
        $records = [];
        $items = [];
        $flows = [];
        $published = EditMode::published($session);

        // 先按请求人逐张认权限（ScopeResolver 自己有 60 秒缓存），缓存键带上这份权限范围
        $columns = $published ? $this->columns($session, array_keys($preview['forms'] ?? [])) : [];
        $access = [];
        foreach (array_keys($targets) as $form) {
            $columnId = $columns[$form] ?? 0;
            if ($columnId > 0) {
                $access[$form] = $this->scopes->resolve((int) $session->company_id, $userId, (int) $session->target_system_app_id, $columnId);
            }
        }
        $full = array_filter($access, static fn ($a): bool => $a->isFullScope());
        $cacheKey = null;
        if ($published && $full !== []) {
            $scope = [];
            foreach ($access as $form => $a) {
                $scope[$form] = [$columns[$form], $a->isFullScope()];
            }
            ksort($scope);
            $cacheKey = 'ai-plan-impact:'.$plan->id.':'.$plan->preview_hash.':'.$userId.':'.sha1(json_encode($scope));
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && isset($cached['fetched_at'])) {
                return ['fetched_at' => $cached['fetched_at'], 'records' => (object) $cached['records'], 'items' => (object) $cached['items'], 'flows' => (object) $cached['flows']];
            }
        }

        if (! $published) {
            foreach ($targets as $form => $fields) {
                $records[$form] = ['status' => 'none', 'text' => '还没发布，没有真实数据（演示数据会一起清掉）'];
                foreach ($fields as $f) {
                    $items[$f['id']] = ['status' => 'none', 'reason' => 'not_published', 'text' => '还没发布，没有真实数据（演示数据会一起清掉）'];
                }
            }
        } else {
            $started = microtime(true);
            foreach ($targets as $form => $fields) {
                $unknown = function (string $reason, string $text) use ($form, $fields, &$records, &$items): void {
                    $records[$form] = ['status' => 'unknown', 'reason' => $reason, 'text' => $text];
                    foreach ($fields as $f) {
                        $items[$f['id']] = ['status' => 'unknown', 'reason' => $reason, 'text' => $text];
                    }
                };
                $columnId = $columns[$form] ?? 0;
                if ($columnId <= 0) {
                    $unknown('not_mapped', '这张单据在正在用的系统里没找到，条数没查');

                    continue;
                }
                if (microtime(true) - $started > self::BUDGET_SECONDS) {
                    $unknown('timeout', '已有数据的条数没查到，删除前请自己确认');

                    continue;
                }
                $formAccess = $access[$form];
                if (! $formAccess->isFullScope()) {
                    $unknown('no_full_scope', '你只能看到部分数据，条数没查');

                    continue;
                }
                try {
                    $client = new FormsClient((int) $session->company_id, $userId, (int) $session->target_system_app_id, $columnId, $formAccess);
                    $definitionId = $client->definition()['id'];
                    // 表单服务只认 all / any（越权复查 P-2：以前传 'and' 被 422，条数永远查不出）
                    $total = $client->query($definitionId, [], 'all', [], 1)['total'];
                } catch (Throwable $e) {
                    Log::info('ai.plan.impact_failed', ['plan_id' => $plan->id, 'reason' => $e instanceof ActionRefused ? 'refused' : 'error']);
                    $unknown('timeout', '已有数据的条数没查到，删除前请自己确认');

                    continue;
                }
                $name = (string) ($preview['forms'][$form]['name'] ?? '');
                $records[$form] = ['status' => 'known', 'total' => $total];
                foreach ($fields as $f) {
                    $entry = ['status' => 'known', 'total' => $total];
                    if (in_array($f['status'], ['delete', 'moved_out', 'invalid'], true)) {
                        try {
                            $filled = $client->query($definitionId, [['fieldId' => $f['ref'], 'operator' => 'is_not_empty', 'value' => null]], 'all', [], 1)['total'];
                            $entry['filled'] = $filled;
                            $entry['text'] = match ($f['status']) {
                                'moved_out' => $filled.' 张填过；老数据不会自动搬过去',
                                'invalid' => '已有 '.$total.' 张，其中 '.$filled.' 张有「'.$f['label'].'」',
                                default => '已有 '.$total.' 张，其中 '.$filled.' 张填过「'.$f['label'].'」，删掉后不再显示',
                            };
                        } catch (Throwable) {
                            $entry = ['status' => 'unknown', 'reason' => 'unsupported', 'text' => '已有数据的条数没查到，删除前请自己确认'];
                        }
                    } else {
                        $entry['text'] = '已有 '.$total.' 张'.$name.'，「'.$f['label'].'」都是按原来的方式填的';
                    }
                    $items[$f['id']] = $entry;
                }
            }
            foreach ($preview['forms'] ?? [] as $form => $page) {
                if (is_array($page['flow'] ?? null) && ($page['flow']['state'] ?? 'same') !== 'new') {
                    // 第一期没有流程在途数的客户端：拿不到就 unknown（不阻塞）
                    $flows[$form] = ['status' => 'unknown', 'text' => '在流程里的单子有多少张没查到'];
                }
            }
        }

        $result = ['fetched_at' => now()->toIso8601String(), 'records' => (object) $records, 'items' => (object) $items, 'flows' => (object) $flows];
        if ($cacheKey !== null) {
            Cache::put($cacheKey, ['fetched_at' => $result['fetched_at'], 'records' => $records, 'items' => $items, 'flows' => $flows], self::TTL_SECONDS);
        }

        return $result;
    }

    /**
     * 要查的单据和项。
     *
     * @return array<string, list<array{id: string, ref: string, label: string, status: string}>>
     */
    public static function targets(array $preview): array
    {
        $out = [];
        foreach ($preview['forms'] ?? [] as $form => $page) {
            if (str_starts_with((string) $form, ReferenceIndex::DF_PREFIX) || ($page['state'] ?? '') === 'new') {
                continue;
            }
            $fields = [];
            foreach (PlanPreview::flatFields($page['fields'] ?? []) as $f) {
                $typeChange = $f['status'] === 'change' && in_array('type', array_column($f['changes'] ?? [], 'what'), true);
                if (in_array($f['status'], ['delete', 'moved_out', 'invalid'], true) || $typeChange) {
                    $fields[] = ['id' => (string) $f['id'], 'ref' => (string) $f['ref'], 'label' => (string) $f['label'], 'status' => (string) $f['status']];
                }
            }
            if ($fields !== [] || in_array($page['state'] ?? '', ['removed', 'related'], true)) {
                $out[(string) $form] = $fields;
            }
        }

        return $out;
    }

    /** 把缓存的条数并进原型（读原型时用） */
    public static function apply(array $preview, ?array $impact): array
    {
        if ($impact === null || ($impact['fetched_at'] ?? null) === null) {
            return $preview;
        }
        foreach ($impact['records'] ?? [] as $form => $r) {
            if (isset($preview['forms'][$form])) {
                $preview['forms'][$form]['records'] = $r;
            }
        }
        $items = $impact['items'] ?? [];
        foreach ($preview['forms'] ?? [] as $form => $page) {
            $preview['forms'][$form]['fields'] = self::mapImpact($page['fields'] ?? [], $items);
        }

        return $preview;
    }

    private static function mapImpact(array $fields, array $items): array
    {
        foreach ($fields as $i => $f) {
            if (isset($items[$f['id']])) {
                $fields[$i]['impact'] = $items[$f['id']];
            }
            if (isset($f['children'])) {
                $fields[$i]['children'] = self::mapImpact($f['children'], $items);
            }
        }

        return $fields;
    }

    /**
     * 本会话自己发布的栏目 key → 平台栏目 id。只认 $keys 里（本会话蓝图里的）单据；
     * 同一个平台栏目被两个 key 认领的一律丢掉（混进了别的系统的映射）。
     *
     * @param  list<string>  $keys
     * @return array<string, int>
     */
    public function columns(AiGenSession $session, array $keys): array
    {
        $run = AiGenImportRun::query()
            ->where('session_id', $session->id)
            ->where('company_id', $session->company_id)
            ->whereIn('kind', AiGenImportRun::STRUCTURAL_KINDS)
            ->whereNotNull('id_map_json')
            ->orderByDesc('id')
            ->first();
        $map = $run?->id_map_json['columns'] ?? null;
        if (! is_array($map)) {
            return [];
        }
        // 先在整张映射里数重复（混进别的系统的栏目常表现为两个 key 认同一个栏目），再只留本会话蓝图里的单据
        $all = array_map('intval', array_filter($map, 'is_numeric'));
        $counts = array_count_values($all);
        $map = array_intersect_key($all, array_flip($keys));

        return array_filter($map, static fn (int $id): bool => $id > 0 && ($counts[$id] ?? 0) === 1);
    }
}
