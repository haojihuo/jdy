<?php

namespace App\Jdy2Rules;

/**
 * jdy2 overlay（S05-06）：审批人按节点授权改字段时，校验规则和锁定同样生效。
 *
 * 由 FormInstanceService::updateInstance 在「拿到审批授权、按授权裁完字段、还没写库」的时候调用
 *（patches.d/99z-xb-forms.mjs）。放在那里而不是 FormRulesGuard：审批人多半看不到这条记录，
 * 中间件这时还不知道他有没有授权，先报规则错误会把别人记录的情况说出去。
 *
 * 审批人只看和这次改动有关的规则：单子里本来就有的、他改不了的字段上的问题，不该挡住他改自己那几个字段。
 * 被退回 / 撤回后由发起人改的（relatedOnly = false）查全部：发起人只有「新增」权限时同样到不了规则中间件。
 */
final class ApproverEditRules
{
    public const ERRORS_ATTRIBUTE = 'jdy2_rule_errors';

    /** 提示里提到对方没有查看权限的字段时的说法：不带名字、编号、值 */
    public const UNSEEN = '有一项你看不到的内容';

    /**
     * @param  array<string, mixed>  $main  改之前的主单
     * @param  array<string, mixed>|null  $rootValues  裁剪后的主表改动
     * @param  array<string|int, mixed>|null  $subformValues  裁剪后的子表改动
     * @param  array<string, mixed>|null  $access
     * @param  list<string>  $hiddenIds  审批节点对他隐藏的字段
     *
     * @throws \InvalidArgumentException 不符合规则（消息是第一条错误；全部错误放在请求属性里，由 FormRulesGuard 转成统一的 422）
     */
    public static function assertAllowed(int $companyId, array $main, ?array $rootValues, ?array $subformValues,
        string $instanceId, int $actorId, ?array $access, bool $relatedOnly = true, bool $locksOnly = false, array $hiddenIds = []): void
    {
        $systemId = (int) ($main['system_id'] ?? 0);
        $columnId = (int) ($main['column_id'] ?? 0);
        if (! FormRuleEngine::enabled() || $systemId <= 0 || $columnId <= 0) {
            return;
        }
        $engine = app(FormRuleEngine::class)->forCompany($companyId);
        $rules = $engine->rules($systemId, $columnId);
        if ($locksOnly) { // 撤回后存草稿：还没填完，和规则中间件一样只查锁定
            $rules = array_values(array_filter($rules, static fn (array $r): bool => $r['type'] === 'lock'));
        }
        if ($rules === []) {
            return;
        }
        $before = is_array($main['root_values'] ?? null) ? $main['root_values'] : [];
        $changed = [];
        foreach ($rootValues ?? [] as $code => $v) {
            if (! ValueTools::same($before[$code] ?? null, $v)) {
                $changed[] = (string) $code;
            }
        }
        $subformsTouched = is_array($subformValues) && $subformValues !== [];
        if ($relatedOnly && $changed === [] && ! $subformsTouched) {
            return;
        }
        $related = array_values(array_filter($rules, static function (array $r) use ($changed, $relatedOnly): bool {
            if (! $relatedOnly || $r['type'] === 'lock') {
                return true;
            }

            return array_intersect(RuleConfigValidator::referencedFields($r), $changed) !== [];
        }));
        if ($related === []) {
            return;
        }
        $viewer = RuleViewer::fromAccess($companyId, $actorId, $access);
        $schema = $engine->latestFieldSchema($systemId, $columnId) ?? [];
        $errors = $engine->evaluate(
            $related, $systemId, $columnId, new RuleSchema($schema),
            array_merge($before, $rootValues ?? []), $before, 'update', $instanceId,
            (bool) ($access['is_super_admin'] ?? false), $viewer
        );
        if ($errors === []) {
            return;
        }
        $errors = self::withoutHidden($errors, $related, $schema, $hiddenIds, $instanceId);
        if (app()->bound('request')) {
            request()->attributes->set(self::ERRORS_ATTRIBUTE, $errors);
        }
        throw new \InvalidArgumentException((string) ($errors[0]['message'] ?? '数据校验未通过'));
    }

    /** 规则用到了对他隐藏的字段：提示（含管理员自己写的）里可能有那个字段的名字和值，换成笼统的说法，编号只进日志 */
    private static function withoutHidden(array $errors, array $rules, array $schema, array $hiddenIds, string $instanceId): array
    {
        $hiddenIds = array_map('strval', $hiddenIds);
        $hidden = $labels = [];
        foreach ($schema as $f) {
            $code = is_array($f) ? trim((string) ($f['code'] ?? '')) : '';
            if ($code === '') {
                continue;
            }
            $labels[$code] = trim((string) ($f['label'] ?? '')) ?: $code;
            if (in_array((string) ($f['id'] ?? ''), $hiddenIds, true) || in_array($code, $hiddenIds, true)) {
                $hidden[$code] = (string) ($f['id'] ?? $code);
            }
        }
        if ($hidden === []) {
            return $errors;
        }
        $byId = array_column($rules, null, 'id');
        foreach ($errors as $i => $e) {
            $rule = $byId[$e['rule_id'] ?? ''] ?? null;
            $uses = $rule === null ? [] : array_intersect_key($hidden, array_flip(RuleConfigValidator::referencedFields($rule)));
            $field = $e['field'] ?? null;
            if ($uses === [] && ! isset($hidden[$field])) {
                continue;
            }
            if ($rule !== null && $rule['type'] === 'lock' && trim((string) ($rule['message'] ?? '')) === '' && ! isset($hidden[$field])) {
                continue; // 「某某已锁定」：只说了他能看到的那一项
            }
            \Illuminate\Support\Facades\Log::info('jdy2.form_rules.hidden_field_in_message', ['instance_id' => $instanceId, 'rule_id' => $e['rule_id'] ?? '', 'field_ids' => array_values($uses)]);
            $errors[$i] = isset($hidden[$field])
                ? ['field' => null, 'rule_id' => '', 'message' => self::UNSEEN.'不符合这张表单的校验规则，不能保存。请联系管理员']
                : ['field' => $field, 'rule_id' => '', 'message' => ($field === null ? '' : '「'.($labels[$field] ?? '').'」').'不符合这张表单的校验规则，规则里还用到了一项你看不到的内容。请联系管理员'];
        }

        return $errors;
    }
}
