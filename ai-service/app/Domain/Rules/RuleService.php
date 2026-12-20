<?php

namespace App\Domain\Rules;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * 生成规则的读写（契约 17 · A7）。
 *
 * 两层：平台规则（company_id = null，只有平台公司的超管能改）+ 企业规则（企业的 AI 管理员能改）。
 * 企业能关掉平台的「非强制」规则（ai_gen_rule_overrides），强制规则关不掉、删不掉。
 * effective() 是生成链路唯一的入口：提示词注入、机检都只认它。
 */
class RuleService
{
    /** 一家企业最多多少条企业规则；平台最多多少条 */
    public const MAX_COMPANY_RULES = 200;

    public const MAX_PLATFORM_RULES = 100;

    /** @var array<int, list<array<string, mixed>>> 同一进程里按企业缓存（一次生成要读好几次） */
    private array $memo = [];

    /**
     * 这家企业现在生效的全部规则（平台的在前，企业的在后，各自按 sort）。
     * 表还没建、库连不上时回空数组：规则是增强，不该把生成拖死。
     *
     * @return list<array<string, mixed>>
     */
    public function effective(int $companyId): array
    {
        if (isset($this->memo[$companyId])) {
            return $this->memo[$companyId];
        }

        try {
            $off = GenerationRuleOverride::query()->where('company_id', $companyId)->where('disabled', true)->pluck('rule_id')->map('intval')->all();
            $rows = GenerationRule::query()
                ->where('enabled', true)
                ->where(fn ($q) => $q->whereNull('company_id')->orWhere('company_id', $companyId))
                ->orderByRaw('company_id is not null')
                ->orderBy('sort')->orderBy('id')
                ->get();
        } catch (Throwable $e) {
            Log::debug('ai.rules.unavailable', ['error' => mb_substr($e->getMessage(), 0, 200)]);

            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $rule = $row->toRule();
            if ($rule['scope'] === 'platform' && ! $rule['mandatory'] && in_array($rule['id'], $off, true)) {
                continue;
            }
            $out[] = $rule;
        }

        return $this->memo[$companyId] = $out;
    }

    /**
     * 某个阶段要注入的规则。
     *
     * @return list<array<string, mixed>>
     */
    public function forStage(int $companyId, string $stage): array
    {
        return array_values(array_filter(
            $this->effective($companyId),
            static function (array $rule) use ($stage): bool {
                $stages = $rule['stages'] !== [] ? $rule['stages'] : RuleTypes::defaultStages($rule['type']);

                return $stages === [] || in_array($stage, $stages, true);
            },
        ));
    }

    public function forget(?int $companyId = null): void
    {
        if ($companyId === null) {
            $this->memo = [];
        } else {
            unset($this->memo[$companyId]);
        }
    }

    /**
     * 企业端的规则页：本企业规则 + 生效的平台规则条数。平台规则的内容不给企业看（契约 30 · 2.7），但照常生效。
     *
     * @return array{platform_count: int, company: list<array<string, mixed>>}
     */
    public function companyView(int $companyId): array
    {
        $off = GenerationRuleOverride::query()->where('company_id', $companyId)->where('disabled', true)->pluck('rule_id')->map('intval')->all();
        $platformCount = GenerationRule::query()->whereNull('company_id')->where('enabled', true)
            ->where(fn ($q) => $q->where('mandatory', true)->orWhereNotIn('id', $off))
            ->count();
        $company = GenerationRule::query()->where('company_id', $companyId)->orderBy('sort')->orderBy('id')->get()
            ->map(static fn (GenerationRule $r): array => self::companyRuleView($r))->values()->all();

        return ['platform_count' => $platformCount, 'company' => $company];
    }

    /** checkable = 程序会检查（机检，或模板对应的程序约束）；false = 只是提醒 AI 遵守 */
    public static function companyRuleView(GenerationRule $rule): array
    {
        $view = $rule->toRule();

        return $view + [
            'template_code' => $rule->template_code,
            'checkable' => RuleTypes::checkable($view) || RuleTemplates::guarded($rule->template_code),
        ];
    }

    /**
     * 模板清单，带「本企业加过没有」。同一条的判断口径和 addTemplates 一致：模板编号一样，或者标题一样。
     *
     * @return list<array<string, mixed>>
     */
    public function templatesFor(int $companyId): array
    {
        [$codes, $titles] = $this->taken($companyId);
        $out = [];
        foreach (RuleTemplates::all() as $t) {
            $out[] = [
                'code' => $t['code'], 'group' => $t['group'], 'type' => $t['type'], 'title' => $t['title'],
                'content' => $t['content'], 'params' => (object) $t['params'], 'enforced' => $t['enforced'],
                'added' => isset($codes[$t['code']]) || isset($titles[$t['title']]),
            ];
        }

        return $out;
    }

    /**
     * 一次加多条模板（契约 30 · 2.7）。已经有的跳过；不认识的编号、数量超限时一条都不加。
     * (company_id, template_code) 有唯一索引，两个人同时点也不会加出重复的。
     *
     * @param  list<string>  $codes
     * @return array{created: int, skipped: int}
     *
     * @throws InvalidArgumentException
     */
    public function addTemplates(int $companyId, array $codes, int $userId): array
    {
        $codes = array_values(array_unique(array_map('strval', $codes)));
        $templates = [];
        foreach ($codes as $code) {
            $t = RuleTemplates::find($code);
            if ($t === null) {
                throw new InvalidArgumentException('选中的规则里有一条已经不存在了，请刷新页面重新选择。');
            }
            $templates[] = $t;
        }

        $created = DB::transaction(function () use ($companyId, $templates, $userId): int {
            [$codes, $titles] = $this->taken($companyId);
            $todo = array_values(array_filter($templates, static fn (array $t): bool => ! isset($codes[$t['code']]) && ! isset($titles[$t['title']])));
            $count = GenerationRule::query()->where('company_id', $companyId)->count();
            if ($count + count($todo) > self::MAX_COMPANY_RULES) {
                throw new InvalidArgumentException('每家企业最多 '.self::MAX_COMPANY_RULES.' 条规则，现在已有 '.$count.' 条，这次要加 '.count($todo).' 条。请少选几条，或先删掉不用的。');
            }
            $now = now();
            $created = 0;
            foreach ($todo as $t) {
                $created += GenerationRule::query()->insertOrIgnore([
                    'company_id' => $companyId, 'template_code' => $t['code'], 'type' => $t['type'], 'title' => $t['title'], 'content' => $t['content'],
                    'params' => json_encode($t['params'], JSON_UNESCAPED_UNICODE), 'stages' => json_encode($t['stages']),
                    'mandatory' => false, 'enabled' => true, 'sort' => 0,
                    'created_by' => $userId, 'updated_by' => $userId, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            return $created;
        }, 3);
        $this->forget($companyId);

        return ['created' => $created, 'skipped' => count($codes) - $created];
    }

    /** @return array{0: array<string, true>, 1: array<string, true>} 已经加过的模板编号、已有的标题 */
    private function taken(int $companyId): array
    {
        $codes = [];
        $titles = [];
        foreach (GenerationRule::query()->where('company_id', $companyId)->get(['template_code', 'title']) as $r) {
            if ((string) $r->template_code !== '') {
                $codes[(string) $r->template_code] = true;
            }
            $titles[(string) $r->title] = true;
        }

        return [$codes, $titles];
    }

    /** @return list<array<string, mixed>> */
    public function platformList(): array
    {
        return GenerationRule::query()->whereNull('company_id')->orderBy('sort')->orderBy('id')->get()
            ->map(fn (GenerationRule $r): array => $r->toRule() + ['checkable' => RuleTypes::checkable($r->toRule())])->values()->all();
    }

    /**
     * 建一条规则。$companyId = null 是平台规则。
     *
     * @param  array<string, mixed>  $input
     *
     * @throws InvalidArgumentException
     */
    public function create(?int $companyId, array $input, int $userId): GenerationRule
    {
        $count = GenerationRule::query()->where(fn ($q) => $companyId === null ? $q->whereNull('company_id') : $q->where('company_id', $companyId))->count();
        if ($count >= ($companyId === null ? self::MAX_PLATFORM_RULES : self::MAX_COMPANY_RULES)) {
            throw new InvalidArgumentException('规则太多了，先删掉一些不用的。');
        }
        $attrs = $this->attributes($input, $companyId === null);
        $rule = GenerationRule::query()->create($attrs + ['company_id' => $companyId, 'created_by' => $userId, 'updated_by' => $userId]);
        $this->forget();

        return $rule;
    }

    /** @throws InvalidArgumentException */
    public function update(GenerationRule $rule, array $input, int $userId): GenerationRule
    {
        $rule->fill($this->attributes($input + $rule->toRule(), $rule->isPlatform()) + ['updated_by' => $userId]);
        // 内容改过就不再是那条模板了：「程序会检查」的标记不能跟着留下来（开关、排序不算改内容）
        if ($rule->template_code !== null && $rule->isDirty(['type', 'title', 'content', 'params'])) {
            $rule->template_code = null;
        }
        $rule->save();
        $this->forget();

        return $rule;
    }

    public function delete(GenerationRule $rule): void
    {
        GenerationRuleOverride::query()->where('rule_id', $rule->id)->delete();
        $rule->delete();
        $this->forget();
    }

    /**
     * 企业开 / 关一条平台规则。强制规则不让关。
     *
     * @throws InvalidArgumentException
     */
    public function switchPlatformRule(int $companyId, GenerationRule $rule, bool $enabled, int $userId): void
    {
        if (! $rule->isPlatform()) {
            throw new InvalidArgumentException('只有平台规则需要开关；企业自己的规则直接改「启用」。');
        }
        if ($rule->mandatory && ! $enabled) {
            throw new InvalidArgumentException('这是平台的强制规则，企业不能关闭。');
        }
        GenerationRuleOverride::query()->updateOrCreate(
            ['company_id' => $companyId, 'rule_id' => $rule->id],
            ['disabled' => ! $enabled, 'updated_by' => $userId],
        );
        $this->forget($companyId);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    private function attributes(array $input, bool $platform): array
    {
        $type = trim((string) ($input['type'] ?? ''));
        if (! RuleTypes::exists($type)) {
            throw new InvalidArgumentException('不认识的规则类型。');
        }
        $title = mb_substr(trim((string) ($input['title'] ?? '')), 0, 100);
        $content = mb_substr(trim((string) ($input['content'] ?? '')), 0, 2000);
        if ($title === '') {
            throw new InvalidArgumentException('规则要有标题。');
        }
        if ($content === '') {
            $content = $title;
        }
        $stages = array_values(array_intersect(RuleTypes::STAGES, array_map('strval', (array) ($input['stages'] ?? []))));

        return [
            'type' => $type,
            'title' => $title,
            'content' => $content,
            'params' => RuleTypes::normalize($type, is_array($input['params'] ?? null) ? $input['params'] : []),
            'stages' => $stages,
            // 强制只对平台规则有意义：企业规则对本企业天然就是强制的
            'mandatory' => $platform && filter_var($input['mandatory'] ?? false, FILTER_VALIDATE_BOOL),
            'enabled' => filter_var($input['enabled'] ?? true, FILTER_VALIDATE_BOOL),
            'sort' => max(-9999, min(9999, (int) ($input['sort'] ?? 0))),
        ];
    }
}
