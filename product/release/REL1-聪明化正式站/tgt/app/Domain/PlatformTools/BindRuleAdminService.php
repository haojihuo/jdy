<?php

namespace App\Domain\PlatformTools;

use App\Domain\PlatformContent\ContentException;
use App\Models\AiToolBindRule;
use App\Tools\Binding\ToolAutoBinder;
use App\Tools\Capabilities\HazardApi;
use App\Tools\Capabilities\TencentOcr;
use App\Tools\Templates\TemplateRegistry;
use Illuminate\Support\Facades\DB;

/**
 * 平台后台 Y4（契约 24；A4 C8 / §2.5）：小工具自动绑定规则（sys-ai-tools 的「自动绑定规则」页签）。
 *
 * 规则 = 表单名关键词（包含即命中）→ 模板 + 挂到第一个哪类字段 + 优先级（小的先）。字段阶段（FieldsService → ToolAutoBinder）
 * 按 priority、id 依次匹配，命中第一条就挂。表里一行都没有时 ToolAutoBinder 回落代码常量 RULES。
 * 命中预览：输入表单名，按「当前生效规则」显示会命中哪条、绑哪个工具、模板是否可用（下架 / OCR 未配都会被跳过）。
 */
final class BindRuleAdminService
{
    public function __construct(private readonly TemplateRegistry $registry = new TemplateRegistry) {}

    /** @return array<string, mixed> */
    public function listing(): array
    {
        $rows = AiToolBindRule::query()->orderBy('priority')->orderBy('id')->get();
        $templates = $this->registry->all();
        $builtin = $this->registry->builtin();

        return [
            'source' => $rows->isEmpty() ? 'constant' : 'db',
            'items' => $rows->map(fn (AiToolBindRule $r): array => $this->present($r, $templates, $builtin))->all(),
            'constant_rules' => ToolAutoBinder::RULES,
            'default_field_types' => ToolAutoBinder::DEFAULT_FIELD_TYPES,
            'templates' => array_values(array_map(static fn (array $t): array => ['key' => $t['key'], 'name' => $t['name']], $templates)),
        ];
    }

    public function find(int $id): AiToolBindRule
    {
        $rule = AiToolBindRule::query()->find($id);
        if ($rule === null) {
            throw new ContentException(404, 'RULE_NOT_FOUND', '规则不存在。');
        }

        return $rule;
    }

    /** @param array<string, mixed> $data */
    public function create(array $data, int $userId): AiToolBindRule
    {
        $fields = $this->validated($data, null);

        return DB::transaction(function () use ($fields, $userId): AiToolBindRule {
            // 表里一条都没有（正按代码常量匹配）时先把常量规则落库，免得新增一条后其余内置规则全部失效
            if (! AiToolBindRule::query()->lockForUpdate()->exists()) {
                foreach (ToolAutoBinder::RULES as $i => $r) {
                    AiToolBindRule::query()->create([
                        'keywords' => array_values($r['keywords']), 'template_key' => $r['template'], 'field_types' => null,
                        'priority' => ($i + 1) * 10, 'is_active' => true, 'note' => '内置规则种子', 'created_by' => null, 'updated_by' => null,
                    ]);
                }
            }

            return AiToolBindRule::query()->create($fields + ['created_by' => $userId ?: null, 'updated_by' => $userId ?: null]);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: AiToolBindRule, 1: array<string, mixed>}
     */
    public function update(AiToolBindRule $rule, array $data, int $userId): array
    {
        $before = $this->digest($rule);
        $rule->fill($this->validated($data, $rule) + ['updated_by' => $userId ?: null]);
        $rule->save();

        return [$rule, $before];
    }

    public function delete(AiToolBindRule $rule): void
    {
        DB::transaction(static fn () => $rule->delete());
    }

    /**
     * 命中预览。
     *
     * @return array<string, mixed>
     */
    public function preview(string $formName): array
    {
        $formName = trim($formName);
        if ($formName === '' || mb_strlen($formName) > 100) {
            throw new ContentException(422, 'FORM_NAME_REQUIRED', '请输入表单名（不超过 100 字）。');
        }
        $binder = new ToolAutoBinder($this->registry);
        $rules = $binder->rules();
        $hits = [];
        foreach ($rules as $rule) {
            foreach ($rule['keywords'] as $kw) {
                if ($kw !== '' && str_contains($formName, $kw)) {
                    $hits[] = ['rule_id' => $rule['id'] ?? null, 'priority' => $rule['priority'] ?? null, 'keyword' => $kw, 'template_key' => $rule['template'], 'field_types' => $rule['field_types']];
                    break;
                }
            }
        }
        $matched = $hits[0] ?? null;
        $tool = null;
        if ($matched !== null) {
            $tpl = $this->registry->get($matched['template_key']);
            [$ok, $why] = $this->availability($matched['template_key'], $tpl);
            $tool = [
                'template_key' => $matched['template_key'],
                'name' => $tpl['name'] ?? ($this->registry->builtin()[$matched['template_key']]['name'] ?? $matched['template_key']),
                'will_bind' => $ok,
                'skip_reason' => $why,
                'host_field' => '第一个「'.implode(' / ', $matched['field_types']).'」类型的字段（没有则新增「现场照片」）',
            ];
        }

        return [
            'form_name' => $formName,
            'source' => AiToolBindRule::query()->exists() ? 'db' : 'constant',
            'matched' => $matched,
            'tool' => $tool,
            'shadowed' => array_slice($hits, 1),
        ];
    }

    /** @return array<string, mixed> */
    public function digest(AiToolBindRule $r): array
    {
        return [
            'keywords' => $r->keywords,
            'template_key' => $r->template_key,
            'field_types' => $r->field_types,
            'priority' => $r->priority,
            'is_active' => (bool) $r->is_active,
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $templates
     * @param  array<string, array<string, mixed>>  $builtin
     * @return array<string, mixed>
     */
    public function present(AiToolBindRule $r, ?array $templates = null, ?array $builtin = null): array
    {
        $templates ??= $this->registry->all();
        $builtin ??= $this->registry->builtin();
        $tpl = $templates[$r->template_key] ?? null;
        [$ok, $why] = $this->availability($r->template_key, $tpl);

        return [
            'id' => $r->id,
            'keywords' => array_values((array) $r->keywords),
            'template_key' => $r->template_key,
            'template_name' => $tpl['name'] ?? ($builtin[$r->template_key]['name'] ?? null),
            'template_available' => $ok,
            'template_issue' => $why,
            'field_types' => $r->field_types !== null && $r->field_types !== [] ? array_values($r->field_types) : null,
            'priority' => $r->priority,
            'is_active' => (bool) $r->is_active,
            'note' => $r->note,
            'updated_at' => $r->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $tpl
     * @return array{0: bool, 1: ?string}
     */
    private function availability(string $key, ?array $tpl): array
    {
        if ($tpl === null) {
            return [false, isset($this->registry->builtin()[$key]) || \App\Models\AiToolTemplate::query()->where('key', $key)->exists() ? '模板已下架，命中后会跳过' : '模板不存在，命中后会跳过'];
        }
        $mode = (string) ($tpl['definition']['logic']['mode'] ?? '');
        if ($mode === 'ocr' && ! app(TencentOcr::class)->isConfigured()) {
            return [false, '证照识别（OCR）未配置，命中后会跳过'];
        }
        if ($mode === 'hazard' && ! app(HazardApi::class)->isConfigured()) {
            return [false, '隐患识别接口未配置，命中后会跳过'];
        }

        return [true, null];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function validated(array $data, ?AiToolBindRule $current): array
    {
        $errors = [];
        $pick = static fn (string $k, mixed $fallback) => array_key_exists($k, $data) ? $data[$k] : $fallback;

        $keywords = $pick('keywords', $current?->keywords ?? []);
        if (is_string($keywords)) {
            $keywords = preg_split('/[,，、\s]+/u', $keywords) ?: [];
        }
        $keywords = array_values(array_unique(array_filter(array_map(static fn ($k): string => is_string($k) ? trim($k) : '', (array) $keywords), static fn (string $k): bool => $k !== '')));
        if ($keywords === [] || count($keywords) > 20) {
            $errors[] = '关键词 1–20 个';
        }
        foreach ($keywords as $k) {
            if (mb_strlen($k) > 20) {
                $errors[] = '每个关键词不超过 20 字';
                break;
            }
        }
        $template = trim((string) $pick('template_key', $current?->template_key ?? ''));
        if ($template === '' || ($this->registry->get($template) === null && ! isset($this->registry->builtin()[$template]) && ! \App\Models\AiToolTemplate::query()->where('key', $template)->exists())) {
            $errors[] = '模板不存在';
        }
        $types = $pick('field_types', $current?->field_types);
        if ($types !== null) {
            if (is_string($types)) {
                $types = preg_split('/[,，\s]+/u', $types) ?: [];
            }
            $types = array_values(array_unique(array_filter(array_map(static fn ($t): string => is_string($t) ? trim($t) : '', (array) $types), static fn (string $t): bool => $t !== '')));
            foreach ($types as $t) {
                if (! preg_match('/^[a-z][a-z0-9_]{0,31}$/', $t)) {
                    $errors[] = '字段类型只能是小写字母、数字、下划线';
                    break;
                }
            }
            if (count($types) > 10) {
                $errors[] = '字段类型最多 10 个';
            }
            if ($types === []) {
                $types = null;
            }
        }
        $priority = $pick('priority', $current?->priority ?? 100);
        if (! is_numeric($priority) || (int) $priority < 0 || (int) $priority > 10000) {
            $errors[] = '优先级必须是 0–10000 的整数';
        }
        $active = $pick('is_active', $current?->is_active ?? true);
        $note = trim((string) ($pick('note', $current?->note) ?? ''));
        if (mb_strlen($note) > 200) {
            $errors[] = '备注不超过 200 字';
        }
        if ($errors !== []) {
            throw new ContentException(422, 'RULE_INVALID', '规则不合法：'.implode('；', $errors), ['errors' => $errors]);
        }

        return [
            'keywords' => $keywords,
            'template_key' => $template,
            'field_types' => $types,
            'priority' => (int) $priority,
            'is_active' => filter_var($active, FILTER_VALIDATE_BOOL),
            'note' => $note === '' ? null : $note,
        ];
    }
}
