<?php

namespace App\Domain\PlatformContent;

use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Models\AiPattern;
use Database\Seeders\AiPatternSeeder;

/**
 * 平台后台 X4：模式库（ai_pattern_library）增删改（A4 §2.5「sys-ai-patterns」）。
 *
 * 与生成侧的关系（PatternCatalog::load，不改）：内置骨架打底，库里启用的同 code 行覆盖内置、新 code 追加。
 * 所以：
 *   - 内置 code 的行只能改、停用、恢复内置，不能删（删了 / 停用了生成侧都回到代码里的内置骨架，页面上写明）；
 *   - 自建 code 可删；停用 = 生成时不再提供给模型选。
 * 保存前一律过 PatternValidator（与 AiPatternSeeder 同一份校验）。
 */
final class PatternAdminService
{
    /** @return array<string, mixed> */
    public function listing(?string $kind): array
    {
        $kinds = $kind !== null && in_array($kind, PatternValidator::KINDS, true) ? [$kind] : PatternValidator::KINDS;
        $out = [];
        foreach ($kinds as $k) {
            $builtin = self::builtinOf($k);
            $rows = AiPattern::query()->where('kind', $k)->orderBy('sort_order')->orderBy('id')->get();
            $items = [];
            $seen = [];
            foreach ($rows as $r) {
                $seen[$r->code] = true;
                $items[] = $this->present($r, $builtin);
            }
            foreach ($builtin as $code => $p) {
                if (! isset($seen[$code])) {
                    $items[] = [
                        'id' => null, 'kind' => $k, 'code' => $code, 'name' => $p['name'], 'category' => null,
                        'description' => $p['description'] ?? '', 'skeleton_json' => $p['skeleton'], 'param_schema' => null,
                        'keywords' => [], 'sort_order' => null, 'is_active' => true, 'builtin' => true, 'in_db' => false,
                        'differs_from_builtin' => false, 'updated_at' => null,
                    ];
                }
            }
            $out[$k] = $items;
        }

        return [
            'kinds' => $out,
            'vocab' => [
                'approval_flow' => [
                    'step_types' => ['approval', 'threshold'],
                    'approvers' => ['initiator', 'form_member', 'form_member2', 'dept_leader:1…10'],
                    'strategies' => PatternValidator::STRATEGIES,
                    'revoke_rules' => PatternValidator::REVOKE_RULES,
                    'operators' => PatternValidator::OPERATORS,
                ],
                'print_template' => ['block_types' => PatternValidator::PRINT_BLOCKS],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<string>
     */
    public function validate(array $input): array
    {
        return PatternValidator::errors($this->normalize($input));
    }

    /** @param array<string, mixed> $input */
    public function create(array $input): AiPattern
    {
        $row = $this->normalize($input);
        $this->assertValid($row);
        if (AiPattern::query()->where('code', $row['code'])->exists()) {
            throw new ContentException(409, 'PATTERN_CODE_TAKEN', '编码「'.$row['code'].'」已经存在。');
        }
        if (isset(self::builtinOf((string) $row['kind'])[$row['code']]) === false && $this->isBuiltinCode((string) $row['code'])) {
            throw new ContentException(422, 'PATTERN_INVALID', '编码「'.$row['code'].'」是另一类的内置骨架，请换一个。');
        }

        return AiPattern::query()->create($row);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: AiPattern, 1: array<string, mixed>}  [新, 旧值摘要]
     */
    public function update(AiPattern $p, array $input): array
    {
        $before = $p->only(['name', 'category', 'description', 'skeleton_json', 'param_schema', 'keywords', 'sort_order', 'is_active']);
        unset($input['kind'], $input['code']); // 种类与编码不可改（生成侧和已生成的蓝图按 code 认）
        $row = $this->normalize($input + $p->only(['kind', 'code', 'name', 'category', 'description', 'skeleton_json', 'param_schema', 'keywords', 'sort_order', 'is_active']));
        $this->assertValid($row);
        $p->fill($row)->save();

        return [$p->refresh(), $before];
    }

    public function delete(AiPattern $p): void
    {
        if ($this->isBuiltinCode($p->code)) {
            throw new ContentException(422, 'BUILTIN_NOT_DELETABLE', '这是内置骨架，不能删除；不想用可以停用（生成时回到代码里的内置版本），或「恢复内置」。');
        }
        $p->delete();
    }

    public function resetBuiltin(AiPattern $p): AiPattern
    {
        $builtin = self::builtinOf($p->kind)[$p->code] ?? null;
        if ($builtin === null) {
            throw new ContentException(422, 'NOT_BUILTIN', '这不是内置骨架，没有可恢复的内置版本。');
        }
        $meta = AiPatternSeeder::builtinMeta()[$p->kind] ?? [];
        $row = AiPatternSeeder::row($p->kind, $p->code, $builtin, $meta, (int) $p->sort_order);
        PatternValidator::assertValid($row);
        $p->fill($row)->save();

        return $p->refresh();
    }

    public function find(int $id): AiPattern
    {
        $p = AiPattern::query()->whereKey($id)->first();
        if ($p === null) {
            throw new ContentException(404, 'PATTERN_NOT_FOUND', '没有这条模式。');
        }

        return $p;
    }

    /**
     * @param  array<string, array>  $builtin
     * @return array<string, mixed>
     */
    public function present(AiPattern $r, ?array $builtin = null): array
    {
        $builtin ??= self::builtinOf($r->kind);
        $b = $builtin[$r->code] ?? null;

        return [
            'id' => $r->id,
            'kind' => $r->kind,
            'code' => $r->code,
            'name' => $r->name,
            'category' => $r->category,
            'description' => $r->description,
            'skeleton_json' => $r->skeleton_json,
            'param_schema' => $r->param_schema,
            'keywords' => $r->keywords ?? [],
            'sort_order' => $r->sort_order,
            'is_active' => (bool) $r->is_active,
            'builtin' => $b !== null,
            'in_db' => true,
            'differs_from_builtin' => $b !== null && ($b['skeleton'] != $r->skeleton_json || $b['name'] !== $r->name || ($b['description'] ?? '') !== (string) $r->description),
            'updated_at' => $r->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, array> */
    private static function builtinOf(string $kind): array
    {
        return match ($kind) {
            AiPattern::KIND_APPROVAL_FLOW => PatternCatalog::builtinApproval(),
            AiPattern::KIND_PRINT_TEMPLATE => PatternCatalog::builtinPrint(),
            default => [],
        };
    }

    private function isBuiltinCode(string $code): bool
    {
        return isset(PatternCatalog::builtinApproval()[$code]) || isset(PatternCatalog::builtinPrint()[$code]);
    }

    /**
     * 只收已知字段；JSON 字段允许传字符串（页面里的 JSON 文本框），解析失败当作非法。
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function normalize(array $input): array
    {
        $row = [];
        foreach (['kind', 'code', 'name', 'category', 'description'] as $k) {
            if (array_key_exists($k, $input)) {
                $row[$k] = is_string($input[$k]) ? trim($input[$k]) : $input[$k];
            }
        }
        if (($row['category'] ?? null) === '' || ! array_key_exists('category', $row)) {
            $row['category'] = 'general';
        }
        if (($row['description'] ?? null) === null) {
            $row['description'] = '';
        }
        foreach (['skeleton_json', 'param_schema'] as $k) {
            if (array_key_exists($k, $input)) {
                $v = $input[$k];
                if (is_string($v)) {
                    $v = trim($v) === '' ? null : json_decode($v, true);
                    if ($v === null && trim((string) $input[$k]) !== '' && trim((string) $input[$k]) !== 'null') {
                        $v = '__invalid__';
                    }
                }
                $row[$k] = $v;
            }
        }
        if (array_key_exists('keywords', $input)) {
            $kw = $input['keywords'];
            if (is_string($kw)) {
                $kw = array_values(array_filter(array_map('trim', preg_split('/[,，、\s]+/u', $kw) ?: []), static fn ($s) => $s !== ''));
            }
            $row['keywords'] = $kw;
        }
        if (array_key_exists('sort_order', $input)) {
            $row['sort_order'] = is_numeric($input['sort_order']) ? (int) $input['sort_order'] : $input['sort_order'];
        }
        if (array_key_exists('is_active', $input)) {
            $row['is_active'] = filter_var($input['is_active'], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true;
        }
        $row['sort_order'] ??= 0;
        $row['is_active'] ??= true;

        return $row;
    }

    /** @param array<string, mixed> $row */
    private function assertValid(array $row): void
    {
        $errors = PatternValidator::errors($row);
        if ($errors !== []) {
            throw new ContentException(422, 'PATTERN_INVALID', '模式不合法：'.implode('；', $errors), ['errors' => $errors]);
        }
    }
}
