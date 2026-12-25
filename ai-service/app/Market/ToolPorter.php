<?php

namespace App\Market;

use App\Models\AiTool;
use App\Models\AiToolVersion;
use App\Tools\Definition\ToolDefinition;
use App\Tools\Definition\ToolDefinitionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * AI 小工具的市场导出 / 导入 / 停用 / 启用（契约 15 §6.2 E1）。调用方是 installer，企业一律取可信头。
 *
 * 导出：当前已发布版本（没发布过就取草稿）的定义，去掉企业相关的东西：
 *   - 企业专家库引用 knowledge_refs（ai_experts.id，跨企业没有意义、还会让买家的专家库被伙伴提示词读走）；
 *   - 建人 / 改人 / 企业 id / 运行统计一概不出。
 * 字段绑定改成 {"$field":...} 占位是 kit 的事，这里只出 reads / writes 声明（入参 / 出参键）。
 */
final class ToolPorter
{
    public const FORMAT = 'jdy2.ai_tool.v1';

    /** @return array<string, mixed> */
    public function export(AiTool $tool): array
    {
        $raw = null;
        $version = (int) $tool->version;
        if ($version > 0) {
            $raw = AiToolVersion::definitionOf((int) $tool->id, $version);
        }
        if (! is_array($raw)) {
            $raw = is_array($tool->draft) ? $tool->draft : [];
            $version = 0;
        }
        $stripped = [];
        $definition = self::stripCompanyRefs($raw, $stripped);

        $meta = MarketToolMeta::get($tool);
        $inputs = array_map(static fn ($p) => ['key' => (string) ($p['key'] ?? ''), 'label' => (string) ($p['label'] ?? ''), 'type' => (string) ($p['type'] ?? '')],
            array_values(array_filter((array) ($definition['inputs'] ?? []), 'is_array')));
        $outputs = array_map(static fn ($p) => ['key' => (string) ($p['key'] ?? ''), 'label' => (string) ($p['label'] ?? ''), 'type' => (string) ($p['type'] ?? '')],
            array_values(array_filter((array) ($definition['outputs'] ?? []), 'is_array')));

        return [
            'format' => self::FORMAT,
            // 顶层也给一份名称 / 说明 / 图标 / 分类：kit 的 AiToolPort 约定 {name, description, definition, reads?, writes?}，
            // kit 导出时会把整个数组（去掉 DROP 键）原样放进包，导入时再原样交回来，所以顶层字段要能被 import 直接吃回去
            'key' => (string) $tool->key,
            'name' => (string) $tool->name,
            'description' => (string) $tool->description,
            'icon' => $tool->icon,
            'category' => (string) $tool->category,
            'tool' => [
                'key' => (string) $tool->key,
                'name' => (string) $tool->name,
                'description' => (string) $tool->description,
                'icon' => $tool->icon,
                'category' => (string) $tool->category,
            ],
            'version' => $version,
            'definition' => $definition,
            // 声明过就原样带上，没声明就按工具的入参 / 出参全集出（kit 再换成 $field 占位）
            'reads' => isset($meta['reads']) && is_array($meta['reads']) ? array_values($meta['reads']) : $inputs,
            'writes' => isset($meta['writes']) && is_array($meta['writes']) ? array_values($meta['writes']) : $outputs,
            'network' => MarketToolPolicy::networkUse($definition) !== null,
            'stripped' => $stripped,
        ];
    }

    /**
     * 导入为新工具，或作为 target_tool_id 的新版本。
     *
     * @param  array<string, mixed>  $payload  已校验：definition / license_id / product_id / target_tool_id / idempotency_key
     * @return array{status: int, code: string, message: string, data: mixed}
     */
    public function import(int $companyId, int $userId, array $payload): array
    {
        $key = trim((string) ($payload['idempotency_key'] ?? ''));
        if ($key === '') {
            return $this->doImport($companyId, $userId, $payload, null);
        }

        // 同一企业同一幂等键串行处理，避免并发重试建出两个工具
        $lock = Cache::lock('market:ai-import:'.$companyId.':'.sha1($key), 30);

        return $lock->block(10, fn () => $this->doImport($companyId, $userId, $payload, $key));
    }

    /** @return array{status: int, code: string, message: string, data: mixed} */
    private function doImport(int $companyId, int $userId, array $payload, ?string $idemKey): array
    {
        $hash = sha1(json_encode([
            $payload['definition'] ?? null, $payload['license_id'] ?? null, $payload['product_id'] ?? null, $payload['target_tool_id'] ?? null, $payload['product_code'] ?? null,
        ], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));

        if ($idemKey !== null) {
            $prev = $this->findImportKey($companyId, $idemKey);
            if ($prev !== null) {
                if (($prev['hash'] ?? null) !== $hash) {
                    return ['status' => 409, 'code' => 'DUPLICATE', 'message' => '幂等键已用于另一份导入内容', 'data' => ['idempotency_key' => $idemKey]];
                }

                return ['status' => 200, 'code' => 'OK', 'message' => '', 'data' => $prev['result'] + ['replayed' => true]];
            }
        }

        $pkg = (array) $payload['definition'];
        // 既接受导出格式 {tool, definition, reads, writes}，也接受直接给的定义 {inputs, outputs, logic}
        $rawDef = is_array($pkg['definition'] ?? null) ? $pkg['definition'] : $pkg;
        // 工具名称等：优先 tool 块，没有就取顶层（kit 形状），两者都兼容
        $toolMeta = (is_array($pkg['tool'] ?? null) ? $pkg['tool'] : []) + array_intersect_key($pkg, array_flip(['key', 'name', 'description', 'icon', 'category']));

        $hit = MarketToolPolicy::networkUse($rawDef);
        if ($hit !== null) {
            return ['status' => 422, 'code' => 'MARKET_TOOL_NETWORK_FORBIDDEN', 'message' => \App\Extensions\Wording::of('市场来源的 AI 小工具一期不允许联网')."（{$hit}）", 'data' => null];
        }
        $stripped = [];
        $rawDef = self::stripCompanyRefs($rawDef, $stripped);
        try {
            $definition = ToolDefinition::fromArray($rawDef)->toArray();
        } catch (ToolDefinitionException $e) {
            return ['status' => 422, 'code' => 'VALIDATION_FAILED', 'message' => \App\Extensions\Wording::of('工具定义不合法：').$e->errors[0], 'data' => ['errors' => ['definition' => $e->errors]]];
        }

        $target = null;
        if (! empty($payload['target_tool_id'])) {
            $target = AiTool::query()->where('company_id', $companyId)->whereKey((int) $payload['target_tool_id'])->first();
            if ($target === null) {
                return ['status' => 404, 'code' => 'TOOL_NOT_FOUND', 'message' => \App\Extensions\Wording::of('目标工具不存在'), 'data' => ['target_tool_id' => (int) $payload['target_tool_id']]];
            }
            // 只能给市场来源的工具升版本：不能借导入把客户自建工具改成市场工具（或反过来覆盖客户自己的定义）
            if (! MarketToolMeta::isMarket($target)) {
                return ['status' => 409, 'code' => 'STATE_CONFLICT', 'message' => \App\Extensions\Wording::of('目标工具不是市场来源，不能作为新版本导入'), 'data' => ['state' => (string) $target->source, 'allowed' => [AiTool::SOURCE_MARKET]]];
            }
        }

        $result = DB::transaction(function () use ($companyId, $userId, $payload, $pkg, $toolMeta, $definition, $target, $stripped, $idemKey, $hash): array {
            $now = now()->toIso8601String();
            if ($target === null) {
                $name = mb_substr(trim((string) ($toolMeta['name'] ?? '')) ?: \App\Extensions\Wording::of('市场 AI 小工具'), 0, 100);
                $tool = AiTool::query()->create([
                    'company_id' => $companyId,
                    'key' => $this->uniqueKey($companyId, (string) ($toolMeta['key'] ?? '')),
                    'name' => $name,
                    'description' => mb_substr((string) ($toolMeta['description'] ?? ''), 0, 500),
                    'icon' => isset($toolMeta['icon']) && is_string($toolMeta['icon']) ? mb_substr($toolMeta['icon'], 0, 64) : 'MagicStick',
                    'category' => in_array($toolMeta['category'] ?? null, AiTool::CATEGORIES, true) ? $toolMeta['category'] : 'custom',
                    'visibility' => AiTool::VISIBILITY_COMPANY,
                    'status' => AiTool::STATUS_DRAFT,
                    'version' => 0,
                    'draft' => $definition,
                    'source' => AiTool::SOURCE_MARKET,
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]);
                $created = true;
            } else {
                $tool = AiTool::query()->whereKey($target->id)->lockForUpdate()->firstOrFail();
                $created = false;
            }

            $next = (int) $tool->version + 1;
            AiToolVersion::query()->create([
                'tool_id' => $tool->id,
                'version' => $next,
                'definition' => $definition,
                'note' => '应用市场安装'.($created ? '' : '（升级）'),
                'published_by' => $userId,
                'published_at' => now(),
            ]);

            $market = MarketToolMeta::get($tool);
            $market['product_id'] = $payload['product_id'] ?? ($market['product_id'] ?? null);
            $market['product_code'] = $payload['product_code'] ?? ($market['product_code'] ?? null);
            // 审核沙箱里装的（没有授权）单独标出来，便于排查；运行时照样查授权
            $market['sandbox'] = ! empty($payload['sandbox']);
            $market['license_id'] = $payload['license_id'];
            $market['imported_at'] = $now;
            $market['imported_version'] = $next;
            $market['reads'] = isset($pkg['reads']) && is_array($pkg['reads']) ? array_values($pkg['reads']) : ($market['reads'] ?? null);
            $market['writes'] = isset($pkg['writes']) && is_array($pkg['writes']) ? array_values($pkg['writes']) : ($market['writes'] ?? null);

            $tool->version = $next;
            $tool->draft = $definition;
            // 被市场停用期间升级：保持停用，等 resume 按原状态还原
            if (empty($market['suspended'])) {
                $tool->status = AiTool::STATUS_PUBLISHED;
            }
            $tool->updated_by = $userId;

            $result = [
                'tool_id' => (int) $tool->id,
                'version' => $next,
                'created' => $created,
                'map' => [(string) ($toolMeta['key'] ?? 'tool') => (int) $tool->id],
                'stripped' => $stripped,
            ];
            if ($idemKey !== null) {
                $keys = is_array($market['import_keys'] ?? null) ? $market['import_keys'] : [];
                $keys[$idemKey] = ['hash' => $hash, 'result' => $result];
                $market['import_keys'] = array_slice($keys, -MarketToolMeta::IMPORT_KEYS_KEEP, null, true);
            }
            unset($market['module']); // 换了内容，归哪个功能管要重新定，等市场同步补上
            MarketToolMeta::put($tool, $market);
            $tool->save();

            return $result;
        });
        ToolLicenseGate::forget((int) $result['tool_id'], $companyId);
        ModuleGate::forget((int) $result['tool_id'], $companyId);

        return ['status' => $result['created'] ? 201 : 200, 'code' => 'OK', 'message' => '', 'data' => $result];
    }

    /**
     * 停用：只停「当前不是停用」的；已经被市场停过的重复调用返回第一次记下的原状态（幂等），
     * 客户自己停用的不记标记、不出现在清单里 —— resume 也就不会把它打开。
     * $byModule = 因为功能没买才来停的：以前停过、企业又自己启用了的，要真的再停一次；原状态仍以第一次记下的为准。
     *
     * @return array{suspended: list<array{id: int, prev_state: string}>}
     */
    public function suspend(AiTool $tool, bool $byModule = false): array
    {
        return DB::transaction(function () use ($tool, $byModule): array {
            $tool = AiTool::query()->whereKey($tool->id)->lockForUpdate()->firstOrFail();
            $market = MarketToolMeta::get($tool);
            if (! empty($market['suspended']['prev_state'])) {
                if ($byModule && $tool->status !== AiTool::STATUS_DISABLED) {
                    unset($market['suspended']['off_by_company']);
                    MarketToolMeta::put($tool, $market);
                    $tool->status = AiTool::STATUS_DISABLED;
                    $tool->save();
                }

                return ['suspended' => [['id' => (int) $tool->id, 'prev_state' => (string) $market['suspended']['prev_state']]]];
            }
            if ($tool->status === AiTool::STATUS_DISABLED) {
                return ['suspended' => []];
            }
            $prev = (string) $tool->status;
            $market['suspended'] = ['prev_state' => $prev, 'at' => now()->toIso8601String()];
            MarketToolMeta::put($tool, $market);
            $tool->status = AiTool::STATUS_DISABLED;
            $tool->save();

            return ['suspended' => [['id' => (int) $tool->id, 'prev_state' => $prev]]];
        });
    }

    /**
     * 启用：只还原被市场停掉的（以本服务记下的原状态为准，请求里的 prev_state 只作核对、不作依据）。
     * $byModule = 因为功能买了才来启用的：停着期间企业自己又点过停用的（见 setCompanyStatus）不替他打开。其余一律按老规矩还原。
     *
     * @return array{resumed: list<array{id: int, state: string}>, skipped: list<array{id: int, reason: string}>}
     */
    public function resume(AiTool $tool, bool $byModule = false): array
    {
        return DB::transaction(function () use ($tool, $byModule): array {
            $tool = AiTool::query()->whereKey($tool->id)->lockForUpdate()->firstOrFail();
            $market = MarketToolMeta::get($tool);
            $prev = $market['suspended']['prev_state'] ?? null;
            if (! is_string($prev) || $prev === '') {
                return ['resumed' => [], 'skipped' => [['id' => (int) $tool->id, 'reason' => 'not_suspended_by_market']]];
            }
            if ($byModule && ! empty($market['suspended']['off_by_company']) && $tool->status === AiTool::STATUS_DISABLED) {
                $market['suspended'] = null;
                MarketToolMeta::put($tool, $market);
                $tool->save();

                return ['resumed' => [], 'skipped' => [['id' => (int) $tool->id, 'reason' => 'disabled_by_company']]];
            }
            // 停用期间客户自己改过状态（例如手动重新上架）就不再覆盖，只清标记
            if ($tool->status === AiTool::STATUS_DISABLED) {
                $tool->status = $prev;
            }
            $market['suspended'] = null;
            MarketToolMeta::put($tool, $market);
            $tool->save();

            return ['resumed' => [['id' => (int) $tool->id, 'state' => (string) $tool->status]], 'skipped' => []];
        });
    }

    /**
     * 企业自己点启用 / 停用。归某个功能管、又正被市场停着的，记下是不是企业自己要停，resume 时据此决定开不开。
     */
    public function setCompanyStatus(AiTool $tool, string $status, int $userId): AiTool
    {
        return DB::transaction(function () use ($tool, $status, $userId): AiTool {
            $tool = AiTool::query()->whereKey($tool->id)->lockForUpdate()->firstOrFail();
            $market = MarketToolMeta::get($tool);
            if (! empty($market['suspended']['prev_state']) && ModuleWire::owned($tool)) {
                unset($market['suspended']['off_by_company']);
                if ($status === AiTool::STATUS_DISABLED) {
                    $market['suspended']['off_by_company'] = true;
                }
                MarketToolMeta::put($tool, $market);
            }
            $tool->status = $status;
            $tool->updated_by = $userId;
            $tool->save();

            return $tool;
        });
    }

    /**
     * 写 / 去掉「归哪个功能管」的标记，只动 listing.market.module 这一个键。写一样的内容等于没写。
     *
     * @param  array<string, mixed>|null  $mark  ModuleWire::fromRequest 的结果；null = 去掉整个标记
     * @return array{status: int, code: string, message: string, data: mixed}
     */
    public function setModule(AiTool $tool, ?array $mark): array
    {
        return DB::transaction(function () use ($tool, $mark): array {
            $tool = AiTool::query()->whereKey($tool->id)->lockForUpdate()->firstOrFail();
            if (! MarketToolMeta::isMarket($tool)) {
                return ['status' => 409, 'code' => 'STATE_CONFLICT', 'message' => \App\Extensions\Wording::of('只能标记应用市场安装的工具'), 'data' => ['state' => (string) $tool->source, 'allowed' => [AiTool::SOURCE_MARKET]]];
            }
            $market = MarketToolMeta::get($tool);
            $old = $market['module'] ?? null;
            $new = $mark;
            // 数据库可能换过键的次序，排好再比；要严格比，"1" 和 "01" 是两个版本
            is_array($old) && ksort($old);
            is_array($new) && ksort($new);
            $changed = $old !== $new;
            if ($changed) {
                if ($mark === null) {
                    unset($market['module']);
                } else {
                    $market['module'] = $mark;
                }
                MarketToolMeta::put($tool, $market);
                $tool->save();
            }

            return ['status' => 200, 'code' => 'OK', 'message' => '', 'data' => ['id' => (int) $tool->id, 'module' => $mark, 'changed' => $changed]];
        });
    }

    /**
     * 删除（卸载 / 安装回滚用）：只删本企业、市场来源的工具；不存在视为已删（幂等）。
     * 运行记录 ai_tool_runs 保留（和客户自己删工具时一样，只删工具与版本快照）。
     *
     * @return array{status: int, code: string, message: string, data: mixed}
     */
    public function delete(int $companyId, int $toolId): array
    {
        return DB::transaction(function () use ($companyId, $toolId): array {
            $tool = AiTool::query()->where('company_id', $companyId)->whereKey($toolId)->lockForUpdate()->first();
            if ($tool === null) {
                return ['status' => 200, 'code' => 'OK', 'message' => '', 'data' => ['id' => $toolId, 'deleted' => false, 'already_absent' => true]];
            }
            if (! MarketToolMeta::isMarket($tool)) {
                return ['status' => 409, 'code' => 'STATE_CONFLICT', 'message' => \App\Extensions\Wording::of('只能删除应用市场安装的工具'), 'data' => ['state' => (string) $tool->source, 'allowed' => [AiTool::SOURCE_MARKET]]];
            }
            AiToolVersion::query()->where('tool_id', $tool->id)->delete();
            $tool->delete();

            return ['status' => 200, 'code' => 'OK', 'message' => '', 'data' => ['id' => $toolId, 'deleted' => true, 'already_absent' => false]];
        });
    }

    /**
     * 去掉企业相关引用：logic.knowledge_refs、工作流 llm 节点 logic.knowledge_refs。
     * 工作流里的「知识检索」节点整个依赖企业专家库，无法移植 —— 保留节点但清空引用，导入时会因此校验失败（明确拒绝而不是悄悄改语义）。
     *
     * @param  array<string, mixed>  $raw
     * @param  list<string>  $stripped
     * @return array<string, mixed>
     */
    public static function stripCompanyRefs(array $raw, array &$stripped): array
    {
        if (isset($raw['logic']) && is_array($raw['logic'])) {
            if (! empty($raw['logic']['knowledge_refs'])) {
                $stripped[] = 'logic.knowledge_refs';
            }
            if (array_key_exists('knowledge_refs', $raw['logic'])) {
                $raw['logic']['knowledge_refs'] = [];
            }
            $nodes = $raw['logic']['workflow']['nodes'] ?? null;
            if (is_array($nodes)) {
                foreach ($nodes as $i => $n) {
                    if (! is_array($n)) {
                        continue;
                    }
                    $id = (string) ($n['id'] ?? $i);
                    foreach (['config', 'logic'] as $part) {
                        if (is_array($n[$part] ?? null) && array_key_exists('knowledge_refs', $n[$part])) {
                            if (! empty($n[$part]['knowledge_refs'])) {
                                $stripped[] = "logic.workflow.nodes[{$id}].{$part}.knowledge_refs";
                            }
                            $nodes[$i][$part]['knowledge_refs'] = [];
                        }
                    }
                }
                $raw['logic']['workflow']['nodes'] = $nodes;
            }
        }
        unset($raw['company_id'], $raw['created_by'], $raw['updated_by']);

        return $raw;
    }

    /** @return array{hash: string, result: array<string, mixed>}|null */
    private function findImportKey(int $companyId, string $key): ?array
    {
        // 市场工具一个企业里不会很多，直接在 PHP 里找；不同数据库的 JSON 查询语法不一致，不在 SQL 里查
        $tools = AiTool::query()->where('company_id', $companyId)->where('source', AiTool::SOURCE_MARKET)->get(['id', 'listing']);
        foreach ($tools as $t) {
            $hit = MarketToolMeta::get($t)['import_keys'][$key] ?? null;
            if (is_array($hit) && is_array($hit['result'] ?? null)) {
                return $hit;
            }
        }

        return null;
    }

    private function uniqueKey(int $companyId, string $hint): string
    {
        $base = Str::slug($hint, '_');
        $base = 'mkt_'.($base !== '' ? mb_substr($base, 0, 40) : Str::lower(Str::random(8)));
        $key = $base;
        for ($i = 2; AiTool::query()->where('company_id', $companyId)->where('key', $key)->exists(); $i++) {
            $key = $base.'_'.$i;
        }

        return $key;
    }
}
