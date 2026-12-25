<?php

namespace App\Domain\Generation\Review;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\DocRules\DocRules;
use App\Domain\Generation\Followthrough\ApproverFields;
use App\Domain\Generation\Followthrough\StepDefaults;

/** 检查器的一键修：全是程序改，不调模型、不扣点；改不动就原样返回，由调用方说没改成 */
final class ReviewFixes
{
    /** @param array<string, mixed> $finding FlowReview::check 里的一条（现算的，不信浏览器传来的内容） */
    public static function apply(Blueprint $bp, array $finding): Blueprint
    {
        $form = (string) $finding['form'];

        return match ($finding['rule']) {
            'approver_empty' => self::approvers($bp, $form, static function (array $f): array {
                $f['required'] = true;

                return $f;
            }),
            'approver_self' => self::approvers($bp, $form, static function (array $f): array {
                $f['specialSettings'] = ['defaultCurrentAccount' => false, 'allowSelf' => false] + (is_array($f['specialSettings'] ?? null) ? $f['specialSettings'] : []);

                return $f;
            }),
            // 这三条只改流程设置；已经在走的单子按提交时那一份设置走，不受影响
            'step_skip' => StepDefaults::change($bp, $form, StepDefaults::pause(...)),
            'no_rollback' => StepDefaults::change($bp, $form, StepDefaults::rollback(...)),
            'step_unfilled' => StepDefaults::fill($bp, $form),
            'guessed_empty' => self::leaveToPerson($bp, (string) $finding['other'], (string) $finding['field']),
            'next_step' => self::nextStep($bp, $form, (string) $finding['other']),
            'no_ending' => self::field($bp, $form, (string) $finding['field'], static function (array $f): array {
                $options = (array) ($f['specialSettings']['options'] ?? []);
                $options[] = is_array(end($options) ?: null) ? ['label' => '已完成', 'color' => '#22c55e'] + (isset(end($options)['value']) ? ['value' => '已完成'] : []) : '已完成';
                $f['specialSettings']['options'] = array_values($options);

                return $f;
            }),
            'carry_none', 'carry_more' => self::carry($bp, $form, (string) $finding['field']),
            default => $bp,
        };
    }

    private static function approvers(Blueprint $bp, string $form, callable $change): Blueprint
    {
        foreach (array_keys(ApproverFields::ids($bp, $form)) as $id) {
            $bp = self::field($bp, $form, (string) $id, $change);
        }

        return $bp;
    }

    private static function nextStep(Blueprint $bp, string $from, string $to): Blueprint
    {
        $rule = FlowReview::nextRule($bp, $from, $to);

        return $rule === null ? $bp : DocRules::put($bp, [...DocRules::all($bp), $rule]);
    }

    /** 这一栏不再自动填；直接提交的规则顺带改成生成草稿（必填的空着提交不了），由收到的人填好再提交 */
    private static function leaveToPerson(Blueprint $bp, string $key, string $field): Blueprint
    {
        $rules = DocRules::all($bp);
        foreach ($rules as $i => $rule) {
            if (($rule['key'] ?? '') !== $key) {
                continue;
            }
            $rules[$i]['mappings'] = array_values(array_filter((array) ($rule['mappings'] ?? []), static fn ($m): bool => is_array($m) && (string) ($m['target'] ?? '') !== $field));
            $rules[$i]['no_carry'] = array_values(array_unique([...(array) ($rule['no_carry'] ?? []), $field]));
            foreach ($bp->fields((string) ($rule['target'] ?? '')) as $f) {
                if (is_array($f) && (string) ($f['id'] ?? '') === $field && ($f['required'] ?? false) === true) {
                    $rules[$i]['submit_mode'] = 'draft';
                }
            }
        }

        return DocRules::put($bp, $rules);
    }

    private static function carry(Blueprint $bp, string $form, string $field): Blueprint
    {
        return self::field($bp, $form, $field, static function (array $f) use ($bp, $form): array {
            $rules = array_values((array) ($f['specialSettings']['mappingRules'] ?? []));
            foreach (FlowReview::carryPairs($bp, $form, $f) as $p) {
                $rules[] = [
                    'id' => 'map_'.(count($rules) + 1).'_'.substr(md5($p['from']['id'].$p['to']['id']), 0, 6),
                    'sourceFieldId' => $p['from']['id'],
                    'sourceDisplayPath' => $p['from']['label'],
                    'sourceType' => $p['from']['type'],
                    'targetFieldId' => $p['to']['id'],
                    'targetFieldLabel' => $p['to']['label'],
                ];
            }
            $f['specialSettings']['mappingRules'] = $rules;

            return $f;
        });
    }

    private static function field(Blueprint $bp, string $form, string $id, callable $change): Blueprint
    {
        $forms = $bp->forms();
        foreach ((array) ($forms[$form]['fieldSchema'] ?? []) as $i => $f) {
            if (is_array($f) && $id !== '' && (string) ($f['id'] ?? '') === $id) {
                $forms[$form]['fieldSchema'][$i] = $change($f);
            }
        }

        return $bp->with('forms', $forms);
    }
}
