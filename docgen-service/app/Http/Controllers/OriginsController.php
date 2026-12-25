<?php

namespace App\Http\Controllers;

use App\Docgen\Platform\CompanyClient;
use App\Models\DgLink;
use App\Models\DgRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 「这张表从哪来」：手机端产品首页和空页面用（契约 product/79）。普通员工也能问，所以只说他本来就看得到的：
 *  - targets：这个系统里、他看得到的、由启用的规则生成的栏目；
 *  - feeds：这个系统里、他看得到的、会带出后续单子的栏目（流程的起点往往在这里面）；
 *  - 来源表他看得到才给编号和名字，看不到只回 source_hidden=true，不说是哪张；
 *  - generated：给的单号里哪些是程序生成的（「我最近提交的」要去掉它们）。
 */
class OriginsController extends Controller
{
    public function __construct(private readonly CompanyClient $company) {}

    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'system_id' => 'required|integer|min:1',
            'record_ids' => 'sometimes|array|max:60',
            'record_ids.*' => ['string', 'regex:/^[0-9a-f]{24}$/i'],
        ]);
        $userId = (int) $request->attributes->get('user_id');
        $systemId = (int) $data['system_id'];
        $seen = [$systemId => $this->company->visibleColumns($userId, $systemId)];

        $targets = [];
        $rules = DgRule::query()->where('target_system_id', $systemId)->where('status', DgRule::STATUS_ENABLED)->orderBy('id')
            ->get(['id', 'source_system_id', 'source_column_id', 'target_system_id', 'target_column_id']);
        foreach ($rules as $rule) {
            $target = (int) $rule->target_column_id;
            if (! isset($seen[$systemId][$target])) {
                continue;
            }
            $sourceSystem = (int) $rule->source_system_id;
            $sourceColumn = (int) $rule->source_column_id;
            $seen[$sourceSystem] ??= $this->company->visibleColumns($userId, $sourceSystem);
            $targets[$target] ??= ['column_id' => $target, 'sources' => [], 'source_hidden' => false];
            $name = $seen[$sourceSystem][$sourceColumn]['name'] ?? null;
            if ($name === null) {
                $targets[$target]['source_hidden'] = true;
            } else {
                $targets[$target]['sources'][$sourceSystem.':'.$sourceColumn] = ['system_id' => $sourceSystem, 'column_id' => $sourceColumn, 'name' => (string) $name];
            }
        }

        $ids = array_values(array_unique(array_map('strtolower', $data['record_ids'] ?? [])));

        return response()->json([
            'targets' => array_values(array_map(static fn (array $t): array => ['sources' => array_values($t['sources'])] + $t, $targets)),
            'feeds' => DgRule::query()->where('source_system_id', $systemId)->where('status', DgRule::STATUS_ENABLED)->distinct()->pluck('source_column_id')
                ->map(static fn ($id): int => (int) $id)->filter(static fn (int $id): bool => isset($seen[$systemId][$id]))->values()->all(),
            'generated' => $ids === [] ? [] : DgLink::query()->where('dst_system_id', $systemId)->whereIn('dst_record_id', $ids)->distinct()->pluck('dst_record_id')->all(),
        ]);
    }
}
