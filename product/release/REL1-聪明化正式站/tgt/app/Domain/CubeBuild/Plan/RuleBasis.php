<?php

namespace App\Domain\CubeBuild\Plan;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Contract\FieldTypeVocabulary;
use App\Domain\Rules\RuleChecker;
use App\Domain\Rules\RuleTypes;

/**
 * 步骤旁边的「依据哪条规则」。
 *
 * 只有真的机检过、而且这张表单没违反的，才写「已自动检查」；违反的和没法机检的不挂在步骤上。
 */
final class RuleBasis
{
    /** @var array<string, array<int, true>> 表单代号 => 违反的规则 */
    private array $broken = [];

    /** @param list<array<string, mixed>> $rules */
    public function __construct(private readonly array $rules) {}

    /** @return array<string, mixed>|null */
    public function forField(array $form, array $field): ?array
    {
        foreach ($this->rules as $rule) {
            $p = (array) ($rule['params'] ?? []);
            $hit = RuleTypes::checkable($rule) && match ($rule['type']) {
                RuleTypes::REQUIRED_FIELD => $field['parent'] === null && $field['label'] === $p['label'] && in_array($p['applies_to'] ?? 'all', ['all', $form['node_type']], true)
                    && (! isset($p['form_name_contains']) || str_contains($form['name'], $p['form_name_contains'])),
                RuleTypes::FIELD_TYPE => $field['type'] === $p['field_type'] && str_contains($field['label'], $p['label_contains']),
                RuleTypes::NAMING => ($p['target'] ?? 'form') === 'field',
                default => false,
            };
            if ($hit && ! $this->violated($form, (int) $rule['id'])) {
                return self::cite($rule);
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    public function forName(string $name): ?array
    {
        foreach ($this->rules as $rule) {
            if (($rule['type'] ?? '') === RuleTypes::NAMING && ($rule['params']['target'] ?? 'form') === 'form' && RuleTypes::checkable($rule)
                && RuleChecker::checkOutline([$rule], '', [['key' => 'x', 'name' => $name, 'node_type' => 'form']]) === []) {
                return self::cite($rule);
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $labels  这张表单的字段标题
     * @return array<string, mixed>|null
     */
    public function forFlow(array $labels, int $depth): ?array
    {
        foreach ($this->rules as $rule) {
            if (($rule['type'] ?? '') === RuleTypes::FLOW && RuleTypes::checkable($rule) && $depth >= (int) ($rule['params']['min_approval_nodes'] ?? 2)
                && array_filter($labels, static fn (string $l): bool => str_contains($l, $rule['params']['field_label_contains'])) !== []) {
                return self::cite($rule);
            }
        }

        return null;
    }

    /**
     * 图纸没做到的规则，写进清单。看板和自定义页面这一版不搭，不拿它们说事。
     *
     * @param  bool  $flows  审批流画完了没有；没画完就说「级数不够」是误报
     */
    public function problems(Blueprint $blueprint, bool $flows, Notes $notes): void
    {
        $rules = array_values(array_filter($this->rules, static fn (array $r): bool => ! in_array($r['type'] ?? '', [RuleTypes::DASHBOARD, RuleTypes::CUSTOM_PAGE, ...($flows ? [] : [RuleTypes::FLOW])], true)));
        $names = [];
        foreach (array_keys(FieldSupport::all()) as $type) {
            $names[$type.' 类型'] = '「'.FieldSupport::label($type).'」类型';
            $names['是 '.$type.'。'] = '是「'.FieldSupport::label($type).'」。';
        }

        // 图纸里偶尔混进不成形的字段，机检不认
        $forms = array_map(static fn ($f): array => ['fieldSchema' => array_values(array_filter((array) (is_array($f) ? ($f['fieldSchema'] ?? []) : []), 'is_array'))] + (array) $f, (array) $blueprint->get('forms', []));

        foreach (RuleChecker::checkBlueprint($rules, $blueprint->with('forms', $forms)) as $v) {
            $notes->add('规则「'.$v['rule_title'].'」还没做到：'.strtr($v['message'], $names));
        }
    }

    private function violated(array $form, int $ruleId): bool
    {
        if (! isset($this->broken[$form['key']])) {
            $fields = array_map(static fn (array $f): array => ['label' => $f['label'], 'type' => $f['type'], 'parentId' => $f['parent']], $form['fields']);
            $this->broken[$form['key']] = array_fill_keys(array_column(RuleChecker::checkForm($this->rules, $form['key'], $form['name'], $form['node_type'], $fields), 'rule_id'), true);
        }

        return isset($this->broken[$form['key']][$ruleId]);
    }

    private static function cite(array $rule): array
    {
        $platform = ($rule['scope'] ?? '') === 'platform';

        return ['id' => (int) $rule['id'], 'label' => $platform ? '平台统一要求' : Text::cut((string) $rule['title'], 60), 'source' => $platform ? 'platform' : 'company', 'check' => 'checked'];
    }
}
