<?php

namespace App\Tools\Templates;

use App\Tools\Definition\ToolDefinition;
use App\Tools\Definition\ToolDefinitionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 小工具模板：企业「从模板创建」时复制成 ai_tools 一行（source=builtin, source_key=模板 key）。
 *
 * Y4（契约 24；A4 C8）起读库 ai_tool_templates（平台可新增 / 改版 / 下架），同目录 *.json 是种子与兜底：
 *  - 库里 follow_builtin=1 的内置行（未被平台改版）内容仍取当前代码里的 JSON（发版改 JSON 照常生效）；
 *  - 平台改版 / 新增的行用库里的内容（保存时已校验，这里读时再校验一次，坏行回落 JSON 或跳过）；
 *  - status=retired（下架）的不出现在列表里、get() 取不到（企业不能再从它创建；已创建的工具不受影响）；
 *  - 库里没有的 JSON 模板照常出现（新发版加的模板不用先入库）；
 *  - 表不存在 / 查库失败 → 只用 JSON（与改造前完全一样）。
 */
final class TemplateRegistry
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_RETIRED = 'retired';

    /** @var array<string, array<string, mixed>>|null */
    private ?array $cache = null;

    /** @var array<string, array<string, mixed>>|null */
    private ?array $builtinCache = null;

    /** 平台改了模板库就 +1：同一进程里已有实例（如路由上缓存的控制器）的缓存随之作废 */
    private static int $generation = 0;

    private int $cachedGeneration = -1;

    /** 证照上有法定代表人姓名等个人信息的模板：扩展中心总开关开着时标上，没同意外发个人信息就先不识别。平台改过版的也标 */
    private const PERSONAL_DATA = ['biz_license'];

    private bool $cachedOn = false;

    public static function bump(): void
    {
        self::$generation++;
    }

    /** @return list<array<string, mixed>> 列表用：去掉 definition 细节，只留概要 */
    public function summaries(): array
    {
        $out = [];
        foreach ($this->all() as $t) {
            $out[] = [
                'key' => $t['key'],
                'name' => $t['name'],
                'description' => $t['description'],
                'icon' => $t['icon'],
                'category' => $t['category'],
                'level' => $t['level'],
                'scenes' => $t['scenes'],
                'inputs' => array_map(static fn (array $p): array => ['key' => $p['key'], 'label' => $p['label'], 'type' => $p['type'], 'required' => (bool) ($p['required'] ?? false)], $t['definition']['inputs']),
                'outputs' => array_map(static fn (array $p): array => ['key' => $p['key'], 'label' => $p['label'], 'type' => $p['type']], $t['definition']['outputs'] ?? []),
                'dynamic_outputs' => (bool) ($t['definition']['dynamic_outputs'] ?? false),
                'mode' => $t['definition']['logic']['mode'] ?? 'prompt',
                'needs_ocr' => self::needsOcr($t['definition']),
            ];
        }

        return $out;
    }

    /** 用到标准证照识别的模板（单步的 OCR 工具，或工作流里有证照识别节点）：没配 OCR 密钥时不展示、不能创建 */
    public static function needsOcr(array $definition): bool
    {
        $logic = is_array($definition['logic'] ?? null) ? $definition['logic'] : [];
        if (($logic['mode'] ?? 'prompt') === 'ocr') {
            return true;
        }
        foreach ((array) ($logic['workflow']['nodes'] ?? []) as $n) {
            if (is_array($n) && ($n['type'] ?? '') === 'ocr') {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed>|null */
    public function get(string $key): ?array
    {
        return $this->all()[$key] ?? null;
    }

    /** @return array<string, array<string, mixed>> 生效模板（库 + JSON 兜底，去掉下架的），按 order 排序 */
    public function all(): array
    {
        $on = (bool) config('extensions.enabled', false);
        if ($this->cache !== null && $this->cachedGeneration === self::$generation && $this->cachedOn === $on) {
            return $this->cache;
        }
        $this->cachedOn = $on;
        $this->cachedGeneration = self::$generation;
        $result = $this->builtin();
        foreach ($this->dbRows() as $row) {
            $key = (string) $row->key;
            if ((string) $row->status === self::STATUS_RETIRED) {
                unset($result[$key]);

                continue;
            }
            if ((bool) $row->follow_builtin && isset($result[$key])) {
                // 未改版的内置行：内容跟随 JSON
                continue;
            }
            $entry = self::fromRow($row);
            if ($entry === null) {
                // 库里的内容坏了：有 JSON 就回落 JSON，没有就不展示
                continue;
            }
            $result[$key] = $entry;
        }
        foreach ($on ? self::PERSONAL_DATA : [] as $key) {
            if (isset($result[$key])) {
                $result[$key]['definition']['personal_data'] = true;
            }
        }
        uasort($result, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        return $this->cache = $result;
    }

    /** @return array<string, array<string, mixed>> 代码里的内置 JSON（种子 / 兜底 / 「恢复内置」用） */
    public function builtin(): array
    {
        if ($this->builtinCache !== null) {
            return $this->builtinCache;
        }
        $out = [];
        foreach (glob(__DIR__.'/*.json') ?: [] as $file) {
            $raw = json_decode((string) file_get_contents($file), true);
            if (! is_array($raw) || ! is_string($raw['key'] ?? null)) {
                Log::warning('ai_tool.template_invalid', ['file' => basename($file)]);

                continue;
            }
            try {
                // 启动期校验一遍，坏模板直接暴露
                ToolDefinition::fromArray((array) ($raw['definition'] ?? []));
            } catch (ToolDefinitionException $e) {
                Log::error('ai_tool.template_invalid', ['file' => basename($file), 'errors' => $e->errors]);

                continue;
            }
            $out[$raw['key']] = [
                'key' => $raw['key'],
                'name' => (string) ($raw['name'] ?? $raw['key']),
                'description' => (string) ($raw['description'] ?? ''),
                'icon' => (string) ($raw['icon'] ?? 'MagicStick'),
                'category' => (string) ($raw['category'] ?? 'custom'),
                'level' => (string) ($raw['level'] ?? 'L1'),
                'scenes' => array_values(array_filter((array) ($raw['scenes'] ?? []), 'is_string')),
                'order' => (int) ($raw['order'] ?? 100),
                'definition' => $raw['definition'],
            ];
        }
        uasort($out, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        return $this->builtinCache = $out;
    }

    /** 清掉本实例缓存（平台保存后同一请求里再读） */
    public function flush(): void
    {
        $this->cache = null;
    }

    /** @return array<string, mixed>|null 库里一行 → 模板（内容不合法返回 null） */
    public static function fromRow(object $row): ?array
    {
        $definition = is_string($row->definition ?? null) ? json_decode($row->definition, true) : ($row->definition ?? null);
        if (! is_array($definition)) {
            Log::error('ai_tool.template_invalid', ['key' => (string) $row->key, 'errors' => ['definition 不是对象']]);

            return null;
        }
        try {
            ToolDefinition::fromArray($definition);
        } catch (ToolDefinitionException $e) {
            Log::error('ai_tool.template_invalid', ['key' => (string) $row->key, 'errors' => $e->errors]);

            return null;
        }
        $scenes = is_string($row->scenes ?? null) ? json_decode($row->scenes, true) : ($row->scenes ?? []);

        return [
            'key' => (string) $row->key,
            'name' => (string) $row->name,
            'description' => (string) ($row->description ?? ''),
            'icon' => (string) (($row->icon ?? '') ?: 'MagicStick'),
            'category' => (string) (($row->category ?? '') ?: 'custom'),
            'level' => (string) (($row->level ?? '') ?: 'L1'),
            'scenes' => array_values(array_filter((array) $scenes, 'is_string')),
            'order' => (int) ($row->sort_order ?? 100),
            'definition' => $definition,
        ];
    }

    /** @return list<object> 查库失败 / 表不在 → []（只用 JSON） */
    private function dbRows(): array
    {
        try {
            return DB::table('ai_tool_templates')
                ->orderBy('id')
                ->get(['key', 'name', 'description', 'icon', 'category', 'level', 'scenes', 'sort_order', 'definition', 'follow_builtin', 'status'])
                ->all();
        } catch (Throwable) {
            return [];
        }
    }
}
