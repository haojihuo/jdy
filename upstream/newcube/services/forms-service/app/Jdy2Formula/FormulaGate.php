<?php

namespace App\Jdy2Formula;

use App\Jdy2Rules\FormRuleEngine;
use App\Jdy2Rules\RuleConfigValidator;
use Illuminate\Support\Facades\Log;

/**
 * 公式核对的入口：看开关、调核对程序、记日志、决定改写还是拒绝。
 * FormInstanceService、规则中间件、导入各插一行调用这里（patches.d/99z-xi-formula-check.mjs）。
 * 核对程序自己出错时一律放行并记日志，不能因为它坏了就存不了单子；审批条件那边则按「算不准」处理。
 */
final class FormulaGate
{
    /** 随审批同步带过去的那一项在 form_data 里的键；审批服务取走后不会存进表单数据 */
    public const SYNC_KEY = '_jdy2_formula';

    public static function mode(int $companyId): string
    {
        $mode = strtolower(trim((string) config('jdy2_formula.mode', 'log')));
        if (! in_array($mode, ['off', 'log', 'enforce'], true)) {
            $mode = 'log';
        }
        if ($mode === 'log' && in_array((string) $companyId, array_map('trim', explode(',', (string) config('jdy2_formula.enforce_companies', ''))), true)) {
            return 'enforce';
        }

        return $mode;
    }

    private static function checker(array $schema): FormulaChecker
    {
        return new FormulaChecker($schema, (string) config('jdy2_formula.timezone', 'Asia/Shanghai') ?: 'Asia/Shanghai',
            microtime(true) * 1000, max(0.2, (float) config('jdy2_formula.budget_seconds', 3)));
    }

    /**
     * 新增。
     *
     * @param  array{system?: int, column?: int, user?: int, trusted?: bool, submit?: bool}  $ctx  trusted = 系统自己生成的单据
     * @return array{0: array<string, mixed>, 1: array<string|int, mixed>}
     */
    public static function create(int $companyId, array $schema, array $root, array $subforms, array $ctx = [], ?callable $oldSchema = null): array
    {
        $r = self::run($companyId, $schema, ($ctx['trusted'] ?? false) ? 'generate' : 'create', $ctx,
            static fn (FormulaChecker $c): CheckResult => $c->create($root, $subforms, (bool) ($ctx['trusted'] ?? false), $oldSchema));

        if ($r === null) {
            return [$root, $subforms];
        }
        if ($ctx['submit'] ?? false) {
            self::assertRulesUsable($companyId, $schema, $ctx, [], [], $r->root, $r->subforms, false);
        }

        return [$r->root, $r->subforms];
    }

    /**
     * 编辑（含草稿、退回后修改、审批人改授权字段、导入更新）。
     *
     * @param  array{system?: int, column?: int, user?: int, instance?: string, approver?: bool, submit?: bool, draft?: bool}  $ctx
     * @param  list<string>  $hiddenIds
     * @return array{0: array<string, mixed>|null, 1: array<string|int, mixed>|null}
     *
     * @throws \InvalidArgumentException 拦截时，提交的公式值既不是原值也不是新算出来的
     */
    public static function update(int $companyId, array $schema, array $storedRoot, callable $storedSubforms, ?array $root, ?array $subforms,
        array $ctx = [], array $hiddenIds = [], ?callable $oldSchema = null): array
    {
        if ($root === null && $subforms === null) {
            return [$root, $subforms];
        }
        $r = self::run($companyId, $schema, ($ctx['approver'] ?? false) ? 'approver' : 'update', $ctx,
            static fn (FormulaChecker $c): CheckResult => $c->update($storedRoot, $storedSubforms(), $root, $subforms, $hiddenIds, $oldSchema));
        if ($r === null) {
            return [$root, $subforms];
        }
        $why = $r->rejection();
        if ($why !== null) {
            throw new \InvalidArgumentException($why);
        }
        if (! ($ctx['draft'] ?? false)) {
            self::assertRulesUsable($companyId, $schema, $ctx, $storedRoot, $storedSubforms(), $r->root, $r->subforms, ! ($ctx['submit'] ?? false), $hiddenIds);
        }

        return [$r->root, $r->subforms];
    }

    /**
     * 校验规则用到了服务端核对不了的公式字段：不能拿客户端的值去过规则，拦下来让管理员改公式或规则。
     * 锁定和唯一规则看的是已经存下的数据，不受影响。
     *
     * @throws \InvalidArgumentException
     */
    private static function assertRulesUsable(int $companyId, array $schema, array $ctx, array $storedRoot, array $storedSubforms, ?array $root, ?array $subforms, bool $changedOnly, array $hiddenIds = []): void
    {
        $bad = [];
        try {
            $systemId = (int) ($ctx['system'] ?? 0);
            $columnId = (int) ($ctx['column'] ?? 0);
            if (! FormRuleEngine::enabled() || $systemId <= 0 || $columnId <= 0) {
                return;
            }
            $keys = [];
            foreach (app(FormRuleEngine::class)->forCompany($companyId)->rules($systemId, $columnId) as $rule) {
                if (! in_array($rule['type'], ['lock', 'unique'], true)) {
                    $keys = array_merge($keys, RuleConfigValidator::referencedFields($rule));
                }
            }
            $bad = $keys === [] ? [] : self::checker($schema)->unverifiable($storedRoot, $storedSubforms, $root, $subforms, $keys, $changedOnly);
        } catch (\Throwable $e) {
            self::failed($companyId, 'rules', $e);
        }
        if ($bad !== []) {
            $title = in_array((string) $bad[0]->id, array_map('strval', $hiddenIds), true) ? \App\Jdy2Rules\ApproverEditRules::UNSEEN : '「'.$bad[0]->title().'」';
            throw new \InvalidArgumentException($title.'的公式没有办法由服务端核对，而这张表单的校验规则用到了它，不能保存。请联系管理员修改公式或校验规则');
        }
    }

    /**
     * 单独新增或修改一行子表。
     *
     * @param  array<string, mixed>|null  $stored  修改时库里的原行；新增为 null
     * @return array<string, mixed>
     */
    public static function line(int $companyId, array $schema, array $root, string $subformId, array $values, ?array $stored, array $ctx = []): array
    {
        $r = self::run($companyId, $schema, $stored === null ? 'line_add' : 'line_update', $ctx, static function (FormulaChecker $c) use ($root, $subformId, $values, $stored): CheckResult {
            $r = $stored === null
                ? $c->create($root, [$subformId => [$values]])
                : $c->update($root, [$subformId => [$stored]], null, [$subformId => [$values]]);
            $r->problems = array_values(array_filter($r->problems, static fn (array $p): bool => $p['row'] !== null)); // 主表没有提交，不归这次管

            return $r;
        });
        $why = $r?->rejection();
        if ($why !== null) {
            throw new \InvalidArgumentException($why);
        }

        return $r?->subforms[$subformId][0] ?? $values;
    }

    /** 校验规则看到的主表数据：拦截时换成服务端核对过的值 @return array<string, mixed> */
    public static function rulesRoot(int $companyId, array $schema, array $root, array $subforms): array
    {
        if (self::mode($companyId) !== 'enforce') {
            return $root;
        }
        try {
            $c = self::checker($schema);

            return $c->idle() ? $root : $c->create($root, $subforms)->root;
        } catch (\Throwable $e) {
            self::failed($companyId, 'rules', $e);

            return $root;
        }
    }

    /**
     * 启流、重新提交时给审批服务的字段定位表里，附上条件该用的值。审批服务不会把这张表回给客户端。
     *
     * @param  array<string, mixed>  $map
     * @return array<string, mixed>
     */
    public static function fieldMap(int $companyId, array $map, array $schema, array $root, array $subforms): array
    {
        unset($map['formula']);
        $formula = self::approval($companyId, $schema, $root, $subforms);
        if ($formula !== null) {
            $map['formula'] = $formula;
        }

        return $map;
    }

    /** 审批人改了字段、同步快照时，同样附上条件该用的值 @return array<string, mixed> */
    public static function syncData(int $companyId, array $formData, array $schema, array $root, array $subforms): array
    {
        unset($formData[self::SYNC_KEY]);
        if (self::mode($companyId) === 'enforce') {
            $formData[self::SYNC_KEY] = self::approval($companyId, $schema, $root, $subforms) ?? ['v' => 1];
        }

        return $formData;
    }

    /** @return array<string, mixed>|null */
    private static function approval(int $companyId, array $schema, array $root, array $subforms): ?array
    {
        if (self::mode($companyId) !== 'enforce') {
            return null;
        }
        $c = null;
        try {
            $c = self::checker($schema);
            if ($c->idle()) {
                return null;
            }
            $out = $c->approval($root, $subforms);

            return $out['values'] === [] && $out['rows'] === [] && $out['unverified'] === [] ? null : $out;
        } catch (\Throwable $e) {
            self::failed($companyId, 'approval', $e);

            return ['v' => 1, 'values' => [], 'rows' => [], 'unverified' => $c?->allTargets() ?? []];
        }
    }

    /** @param callable(FormulaChecker): CheckResult $fn  @return CheckResult|null null = 不用改动提交的数据 */
    private static function run(int $companyId, array $schema, string $op, array $ctx, callable $fn): ?CheckResult
    {
        $mode = self::mode($companyId);
        if ($mode === 'off' || $schema === []) {
            return null;
        }
        try {
            $t = hrtime(true);
            $c = self::checker($schema);
            if ($c->idle()) {
                return null;
            }
            $r = $fn($c);
            if ($r->checked > 0 || $r->notes !== []) {
                FormulaLog::write([
                    'op' => $op, 'mode' => $mode, 'company' => $companyId, 'system' => (int) ($ctx['system'] ?? 0), 'column' => (int) ($ctx['column'] ?? 0),
                    'user' => (int) ($ctx['user'] ?? 0), 'instance' => (string) ($ctx['instance'] ?? ''), 'checked' => $r->checked,
                    'notes' => $r->notes, 'problems' => array_map(static fn (array $p): array => array_diff_key($p, ['title' => 1]), array_slice($r->problems, 0, 20)),
                    'problem_count' => count($r->problems), 'unverified' => $r->unverified, 'ms' => round((hrtime(true) - $t) / 1e6, 1),
                ]);
            }

            return $mode === 'enforce' ? $r : null;
        } catch (\Throwable $e) {
            self::failed($companyId, $op, $e);

            return null;
        }
    }

    private static function failed(int $companyId, string $op, \Throwable $e): void
    {
        try {
            Log::error('jdy2.formula_check.failed', ['company_id' => $companyId, 'op' => $op, 'error' => get_class($e).': '.$e->getMessage(), 'at' => basename($e->getFile()).':'.$e->getLine()]);
            FormulaLog::write(['op' => $op, 'company' => $companyId, 'error' => get_class($e)]);
        } catch (\Throwable) {
            // 日志写不进去不影响保存
        }
    }
}
