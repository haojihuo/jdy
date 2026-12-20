<?php

namespace App\Domain\PlatformTools;

use App\Domain\PlatformContent\ContentException;
use App\Models\AiTool;
use App\Models\AiToolBindRule;
use App\Models\AiToolTemplate;
use App\Models\AiToolTemplateVersion;
use App\Tools\Capabilities\HazardApi;
use App\Tools\Capabilities\TencentOcr;
use App\Tools\Definition\ToolDefinition;
use App\Tools\Definition\ToolDefinitionException;
use App\Tools\Templates\TemplateRegistry;
use Illuminate\Support\Facades\DB;

/**
 * 平台后台 Y4（契约 24；A4 C8 / §2.5）：小工具模板库的平台管理（sys-ai-tools 的「模板」页签）。
 *
 * - 新增：平台模板（origin=platform）；key 不能和库里或内置 JSON 重名。
 * - 改版：任何模板都可改（内置的改版后不再跟随 JSON，follow_builtin=0），version+1，留快照。key 不可改。
 * - 下架 / 恢复：内置模板不能删，只能下架（A4 §2.4 D 类）；下架后企业列表看不到、不能再从它创建，已创建的工具不受影响。
 * - 恢复内置：内置模板回到代码里的 JSON 并重新跟随发版。
 * - 「启动时校验」改为「保存时校验」：ToolDefinition::fromArray 不过 → 422 TEMPLATE_INVALID（errors 一次报全）。
 */
final class ToolTemplateAdminService
{
    public const KEY_PATTERN = '[a-z][a-z0-9_]{1,47}';

    /** 与 ToolsController::store 一致：身份证识别模板暂不开放 */
    private const FORBIDDEN_KEYS = ['id_card'];

    public function __construct(private readonly TemplateRegistry $registry = new TemplateRegistry) {}

    /** @return array{items: list<array<string, mixed>>, categories: list<string>} */
    public function listing(): array
    {
        $rows = AiToolTemplate::query()->get()->keyBy('key');
        $builtin = $this->registry->builtin();
        $effective = $this->registry->all();
        $usage = $this->usage();
        $ruleCounts = [];
        foreach (AiToolBindRule::query()->get(['template_key', 'is_active']) as $r) {
            if ($r->is_active) {
                $ruleCounts[$r->template_key] = ($ruleCounts[$r->template_key] ?? 0) + 1;
            }
        }

        $keys = array_values(array_unique(array_merge(array_keys($builtin), $rows->keys()->all())));
        $items = [];
        foreach ($keys as $key) {
            $row = $rows->get($key);
            $tpl = $effective[$key] ?? ($row !== null ? $this->rowTemplate($row, true) : null) ?? ($builtin[$key] ?? null);
            if ($tpl === null) {
                $tpl = ['key' => $key, 'name' => (string) ($row->name ?? $key), 'description' => '', 'icon' => 'MagicStick', 'category' => 'custom', 'level' => 'L1', 'scenes' => [], 'order' => (int) ($row->sort_order ?? 100), 'definition' => []];
            }
            $items[] = $this->summary($key, $tpl, $row, isset($builtin[$key]), isset($effective[$key]), $usage[$key] ?? ['tools' => 0, 'companies' => 0], $ruleCounts[$key] ?? 0);
        }
        usort($items, static fn (array $a, array $b): int => [$a['status'] === 'retired' ? 1 : 0, $a['order'], $a['key']] <=> [$b['status'] === 'retired' ? 1 : 0, $b['order'], $b['key']]);

        return ['items' => $items, 'categories' => AiTool::CATEGORIES];
    }

    /** @return array<string, mixed> */
    public function show(string $key): array
    {
        $row = AiToolTemplate::query()->where('key', $key)->first();
        $builtin = $this->registry->builtin()[$key] ?? null;
        if ($row === null && $builtin === null) {
            throw new ContentException(404, 'TEMPLATE_NOT_FOUND', '模板不存在。');
        }
        $effective = $this->registry->all()[$key] ?? null;
        $tpl = $effective ?? ($row !== null ? $this->rowTemplate($row, true) : null) ?? $builtin;
        $usage = $this->usage()[$key] ?? ['tools' => 0, 'companies' => 0];
        $rules = AiToolBindRule::query()->where('template_key', $key)->where('is_active', true)->count();
        $versions = $row === null ? [] : AiToolTemplateVersion::query()->where('template_id', $row->id)->orderByDesc('id')->limit(50)->get()
            ->map(static fn (AiToolTemplateVersion $v): array => [
                'id' => $v->id, 'version' => $v->version, 'action' => $v->action, 'reason' => $v->reason,
                'created_by' => $v->created_by, 'created_by_name' => $v->created_by_name, 'created_at' => $v->created_at?->toIso8601String(),
                'definition_sha1' => substr(sha1((string) json_encode($v->snapshot['definition'] ?? null, JSON_UNESCAPED_UNICODE)), 0, 12),
            ])->all();

        return $this->summary($key, (array) $tpl, $row, $builtin !== null, $effective !== null, $usage, $rules) + [
            'definition' => $tpl['definition'] ?? null,
            'builtin' => $builtin,
            'versions' => $versions,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: AiToolTemplate, 1: array<string, mixed>|null} [模板, 改前摘要]
     */
    public function create(array $data, int $userId, ?string $userName, string $reason): array
    {
        $key = strtolower(trim((string) ($data['key'] ?? '')));
        if (! preg_match('/^'.self::KEY_PATTERN.'$/', $key)) {
            throw new ContentException(422, 'TEMPLATE_INVALID', '模板标识只能是小写字母开头的小写字母、数字、下划线（2–48 位）。', ['errors' => ['key 不合法']]);
        }
        if (in_array($key, self::FORBIDDEN_KEYS, true)) {
            throw new ContentException(422, 'TEMPLATE_INVALID', '该模板标识暂不开放。', ['errors' => ['key 不可用']]);
        }
        if (AiToolTemplate::query()->where('key', $key)->exists() || isset($this->registry->builtin()[$key])) {
            throw new ContentException(409, 'TEMPLATE_EXISTS', '已有同标识的模板。');
        }
        $fields = $this->validated($data, null);

        $tpl = DB::transaction(function () use ($key, $fields, $userId, $userName, $reason): AiToolTemplate {
            $tpl = AiToolTemplate::query()->create($fields + [
                'key' => $key,
                'origin' => AiToolTemplate::ORIGIN_PLATFORM,
                'follow_builtin' => false,
                'status' => TemplateRegistry::STATUS_ACTIVE,
                'version' => 1,
                'created_by' => $userId ?: null,
                'updated_by' => $userId ?: null,
            ]);
            $this->snapshot($tpl, 'create', $reason, $userId, $userName);

            return $tpl;
        });

        return [$tpl, null];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: AiToolTemplate, 1: array<string, mixed>}
     */
    public function revise(string $key, array $data, int $userId, ?string $userName, string $reason): array
    {
        return DB::transaction(function () use ($key, $data, $userId, $userName, $reason): array {
            $tpl = $this->materialize($key);
            $before = $this->digest($tpl);
            $current = $this->rowTemplate($tpl, true);
            $fields = $this->validated($data, $current);
            $tpl->fill($fields + ['follow_builtin' => false, 'version' => $tpl->version + 1, 'updated_by' => $userId ?: null]);
            $tpl->save();
            $this->snapshot($tpl, 'revise', $reason, $userId, $userName);

            return [$tpl, $before];
        });
    }

    /** @return array{0: AiToolTemplate, 1: array<string, mixed>} */
    public function setStatus(string $key, string $status, int $userId, ?string $userName, string $reason): array
    {
        return DB::transaction(function () use ($key, $status, $userId, $userName, $reason): array {
            $tpl = $this->materialize($key);
            if ($tpl->status === $status) {
                throw new ContentException(409, 'TEMPLATE_STATUS_UNCHANGED', $status === TemplateRegistry::STATUS_RETIRED ? '模板已经是下架状态。' : '模板已经在上架状态。');
            }
            if ($status === TemplateRegistry::STATUS_ACTIVE && $this->rowTemplate($tpl, true) === null) {
                throw new ContentException(422, 'TEMPLATE_INVALID', '模板内容不合法，不能上架，请先改版或恢复内置。');
            }
            $before = $this->digest($tpl);
            $tpl->status = $status;
            $tpl->updated_by = $userId ?: null;
            $tpl->save();
            $this->snapshot($tpl, $status === TemplateRegistry::STATUS_RETIRED ? 'retire' : 'restore', $reason, $userId, $userName);

            return [$tpl, $before];
        });
    }

    /** @return array{0: AiToolTemplate, 1: array<string, mixed>} */
    public function resetBuiltin(string $key, int $userId, ?string $userName, string $reason): array
    {
        $builtin = $this->registry->builtin()[$key] ?? null;
        if ($builtin === null) {
            throw new ContentException(422, 'NOT_BUILTIN', '只有内置模板可以恢复内置版。');
        }

        return DB::transaction(function () use ($key, $builtin, $userId, $userName, $reason): array {
            $tpl = $this->materialize($key);
            if ($tpl->follow_builtin) {
                throw new ContentException(409, 'TEMPLATE_STATUS_UNCHANGED', '该模板本来就是内置版。');
            }
            $before = $this->digest($tpl);
            $tpl->fill($this->fieldsFromTemplate($builtin) + ['follow_builtin' => true, 'version' => $tpl->version + 1, 'updated_by' => $userId ?: null]);
            $tpl->save();
            $this->snapshot($tpl, 'reset_builtin', $reason, $userId, $userName);

            return [$tpl, $before];
        });
    }

    /** 只校验定义（页面「校验」按钮） @return list<string> */
    public function definitionErrors(mixed $definition): array
    {
        if (! is_array($definition)) {
            return ['definition 必须是对象'];
        }
        try {
            ToolDefinition::fromArray($definition);

            return [];
        } catch (ToolDefinitionException $e) {
            return $e->errors;
        }
    }

    /** @return array<string, mixed> 审计摘要（不记定义全文） */
    public function digest(AiToolTemplate $tpl): array
    {
        return [
            'name' => $tpl->name,
            'category' => $tpl->category,
            'status' => $tpl->status,
            'version' => $tpl->version,
            'follow_builtin' => (bool) $tpl->follow_builtin,
            'sort_order' => $tpl->sort_order,
            'definition_sha1' => substr(sha1((string) json_encode($tpl->definition, JSON_UNESCAPED_UNICODE)), 0, 12),
        ];
    }

    /** 库里没有这行（只有 JSON）就先按 JSON 落一行 builtin 种子 */
    private function materialize(string $key): AiToolTemplate
    {
        $tpl = AiToolTemplate::query()->where('key', $key)->lockForUpdate()->first();
        if ($tpl !== null) {
            return $tpl;
        }
        $builtin = $this->registry->builtin()[$key] ?? null;
        if ($builtin === null) {
            throw new ContentException(404, 'TEMPLATE_NOT_FOUND', '模板不存在。');
        }
        $tpl = AiToolTemplate::query()->create($this->fieldsFromTemplate($builtin) + [
            'key' => $key, 'origin' => AiToolTemplate::ORIGIN_BUILTIN, 'follow_builtin' => true,
            'status' => TemplateRegistry::STATUS_ACTIVE, 'version' => 1, 'note' => '内置模板种子',
        ]);
        $this->snapshot($tpl, 'seed', '内置模板种子', 0, null);

        return $tpl;
    }

    /**
     * 合并并校验（改版时没给的字段沿用当前值）。
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $current
     * @return array<string, mixed>
     */
    private function validated(array $data, ?array $current): array
    {
        $errors = [];
        $pick = static fn (string $k, mixed $fallback) => array_key_exists($k, $data) ? $data[$k] : $fallback;

        $name = trim((string) $pick('name', $current['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 64) {
            $errors[] = '名称必填，不超过 64 字';
        }
        $description = trim((string) ($pick('description', $current['description'] ?? '') ?? ''));
        if (mb_strlen($description) > 500) {
            $errors[] = '说明不超过 500 字';
        }
        $icon = trim((string) ($pick('icon', $current['icon'] ?? 'MagicStick') ?? '')) ?: 'MagicStick';
        if (! preg_match('/^[A-Za-z][A-Za-z0-9]{0,63}$/', $icon)) {
            $errors[] = '图标名只能是字母数字';
        }
        $category = (string) ($pick('category', $current['category'] ?? 'custom') ?? 'custom');
        if (! in_array($category, AiTool::CATEGORIES, true)) {
            $errors[] = '分类不合法（'.implode(' / ', AiTool::CATEGORIES).'）';
        }
        $level = (string) ($pick('level', $current['level'] ?? 'L1') ?? 'L1');
        if (! preg_match('/^L[1-5]$/', $level)) {
            $errors[] = '复杂度等级只能是 L1–L5';
        }
        $scenes = $pick('scenes', $current['scenes'] ?? []);
        if (! is_array($scenes) || count($scenes) > 20) {
            $errors[] = '适用场景最多 20 个';
            $scenes = [];
        }
        $scenes = array_values(array_unique(array_filter(array_map(static fn ($s): string => is_string($s) ? trim($s) : '', $scenes), static fn (string $s): bool => $s !== '')));
        foreach ($scenes as $s) {
            if (mb_strlen($s) > 32) {
                $errors[] = '每个适用场景不超过 32 字';
                break;
            }
        }
        $order = $pick('sort_order', $current['order'] ?? 100);
        if (! is_numeric($order) || (int) $order < 0 || (int) $order > 10000) {
            $errors[] = '排序必须是 0–10000 的整数';
        }
        $definition = $pick('definition', $current['definition'] ?? null);
        $errors = array_merge($errors, $this->definitionErrors($definition));

        if ($errors !== []) {
            throw new ContentException(422, 'TEMPLATE_INVALID', '模板不合法：'.implode('；', array_slice($errors, 0, 5)), ['errors' => $errors]);
        }
        $note = trim((string) ($data['note'] ?? ''));

        return [
            'name' => $name,
            'description' => $description,
            'icon' => $icon,
            'category' => $category,
            'level' => $level,
            'scenes' => $scenes,
            'sort_order' => (int) $order,
            'definition' => $definition,
            'note' => $note === '' ? null : mb_substr($note, 0, 500),
        ];
    }

    /** @param array<string, mixed> $t @return array<string, mixed> */
    private function fieldsFromTemplate(array $t): array
    {
        return [
            'name' => mb_substr((string) $t['name'], 0, 64),
            'description' => mb_substr((string) $t['description'], 0, 500),
            'icon' => (string) $t['icon'],
            'category' => (string) $t['category'],
            'level' => (string) $t['level'],
            'scenes' => (array) $t['scenes'],
            'sort_order' => (int) $t['order'],
            'definition' => $t['definition'],
        ];
    }

    /** 库里的行 → 模板数组；$followAware=true 时 follow_builtin 行取 JSON */
    private function rowTemplate(AiToolTemplate $row, bool $followAware = false): ?array
    {
        if ($followAware && $row->follow_builtin && ($b = $this->registry->builtin()[$row->key] ?? null) !== null) {
            return $b;
        }

        return TemplateRegistry::fromRow((object) [
            'key' => $row->key, 'name' => $row->name, 'description' => $row->description, 'icon' => $row->icon,
            'category' => $row->category, 'level' => $row->level, 'scenes' => $row->scenes, 'sort_order' => $row->sort_order,
            'definition' => $row->definition,
        ]);
    }

    private function snapshot(AiToolTemplate $tpl, string $action, string $reason, int $userId, ?string $userName): void
    {
        AiToolTemplateVersion::query()->create([
            'template_id' => $tpl->id,
            'version' => $tpl->version,
            'action' => $action,
            'snapshot' => array_intersect_key($tpl->toArray(), array_flip(['key', 'name', 'description', 'icon', 'category', 'level', 'scenes', 'sort_order', 'definition', 'origin', 'follow_builtin', 'status', 'version'])),
            'reason' => mb_substr($reason, 0, 500),
            'created_by' => $userId > 0 ? $userId : null,
            'created_by_name' => $userName,
        ]);
    }

    /** @return array<string, array{tools: int, companies: int}> 各模板被企业复制出的工具数 / 企业数 */
    private function usage(): array
    {
        $out = [];
        $rows = AiTool::query()->where('source', AiTool::SOURCE_BUILTIN)->whereNotNull('source_key')
            ->selectRaw('source_key, COUNT(*) AS tools, COUNT(DISTINCT company_id) AS companies')
            ->groupBy('source_key')->get();
        foreach ($rows as $r) {
            $out[(string) $r->source_key] = ['tools' => (int) $r->tools, 'companies' => (int) $r->companies];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $tpl
     * @param  array{tools: int, companies: int}  $usage
     * @return array<string, mixed>
     */
    private function summary(string $key, array $tpl, ?AiToolTemplate $row, bool $hasBuiltin, bool $listed, array $usage, int $rules): array
    {
        $def = is_array($tpl['definition'] ?? null) ? $tpl['definition'] : [];
        $mode = (string) ($def['logic']['mode'] ?? 'prompt');
        $needsOcr = $def !== [] && TemplateRegistry::needsOcr($def);
        $unavailable = null;
        if ($needsOcr && ! app(TencentOcr::class)->isConfigured()) {
            $unavailable = '证照识别（OCR）未配置，企业暂不能从该模板创建';
        } elseif ($mode === 'hazard' && ! app(HazardApi::class)->isConfigured()) {
            $unavailable = '隐患识别接口未配置，企业暂不能从该模板创建';
        }
        $status = $row?->status ?? TemplateRegistry::STATUS_ACTIVE;

        return [
            'key' => $key,
            'name' => (string) ($tpl['name'] ?? $key),
            'description' => (string) ($tpl['description'] ?? ''),
            'icon' => (string) ($tpl['icon'] ?? 'MagicStick'),
            'category' => (string) ($tpl['category'] ?? 'custom'),
            'level' => (string) ($tpl['level'] ?? 'L1'),
            'scenes' => array_values((array) ($tpl['scenes'] ?? [])),
            'order' => (int) ($tpl['order'] ?? 100),
            'mode' => $mode,
            'needs_ocr' => $needsOcr,
            'inputs' => count((array) ($def['inputs'] ?? [])),
            'outputs' => count((array) ($def['outputs'] ?? [])),
            'origin' => $row?->origin ?? AiToolTemplate::ORIGIN_BUILTIN,
            'is_builtin' => $hasBuiltin,
            'follow_builtin' => $row === null ? true : (bool) $row->follow_builtin,
            'in_db' => $row !== null,
            'status' => $status,
            'listed' => $listed,
            'invalid' => $status === TemplateRegistry::STATUS_ACTIVE && ! $listed,
            'version' => (int) ($row?->version ?? 1),
            'updated_at' => $row?->updated_at?->toIso8601String(),
            'unavailable' => $unavailable,
            'usage' => $usage,
            'bind_rules' => $rules,
        ];
    }
}
