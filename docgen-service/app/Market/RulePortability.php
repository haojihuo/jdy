<?php

namespace App\Market;

use App\Docgen\Rules\FixedTargets;
use App\Docgen\Rules\RuleConfig;
use App\Models\DgRule;

/**
 * 规则的「去企业化」导出与「再企业化」导入（M3 §3.3：单据转换的来源和目标 sys/col/def 由 kit 改写成逻辑键；成员 → role:*）。
 *
 * 分工：
 *  - 系统 / 栏目 / 定义号这里**原样导出**，kit（RefRegistry）负责改写成逻辑键、安装时再换回新企业的号。
 *    config 里除了顶层六个号，还有两处带系统 / 栏目号（键名是 snake_case，kit 的按键名匹配认不出来），
 *    导出时在 refs 里逐条列出路径，kit 照着改：config.lookups[i].system_id/column_id、config.writebacks[i].to.system_id/column_id。
 *  - 成员（目前只有「以指定成员的名义生成」config.actor.user_id）**这里就换成占位** role:docgen_mN，
 *    同一个成员在同一次导出里是同一个占位；占位清单只带「用在哪」，不带姓名等个人信息（G2 泄漏扫描会拦）。
 *    导入时按 bindings（{"role:docgen_m1": <新企业的平台用户号>}）换回真实成员号，缺绑定整批拒绝。
 *  - 企业号、创建人 / 修改人、时间、自动生成 / 回写的起算时刻、市场自己的记号（_market*）都不导出。
 */
final class RulePortability
{
    public const MARKER = '_market';

    public const SUSPEND_MARKER = '_market_suspend';

    /** @var array<int, string> 用户号 => 占位 */
    private array $members = [];

    /** @var array<string, list<array{rule_id: int, path: string}>> 占位 => 用在哪 */
    private array $uses = [];

    /** @return array<string, mixed> */
    public function export(DgRule $rule): array
    {
        $config = is_array($rule->config) ? $rule->config : [];
        unset($config[self::MARKER], $config[self::SUSPEND_MARKER]);

        $actor = is_array($config['actor'] ?? null) ? $config['actor'] : [];
        $uid = (int) ($actor['user_id'] ?? 0);
        if ($uid > 0) {
            $config['actor']['user_id'] = $this->placeholder($uid, (int) $rule->id, 'config.actor.user_id');
        } elseif (array_key_exists('user_id', $actor)) {
            $config['actor']['user_id'] = 0;
        }

        $config = self::withoutPeople($config);

        $refs = [];
        foreach (is_array($config['lookups'] ?? null) ? $config['lookups'] : [] as $i => $l) {
            if (is_array($l) && isset($l['system_id'])) {
                $refs[] = ['path' => "config.lookups.$i.system_id", 'kind' => 'sys'];
                $refs[] = ['path' => "config.lookups.$i.column_id", 'kind' => 'col'];
            }
        }
        foreach (is_array($config['writebacks'] ?? null) ? $config['writebacks'] : [] as $i => $w) {
            if (is_array($w) && ($w['to']['kind'] ?? '') === 'ancestor') {
                $refs[] = ['path' => "config.writebacks.$i.to.system_id", 'kind' => 'sys'];
                $refs[] = ['path' => "config.writebacks.$i.to.column_id", 'kind' => 'col'];
            }
        }

        return [
            'id' => (int) $rule->id,               // 来源企业里的规则号：只给 kit 起包内键用，导入时不用
            'name' => (string) $rule->name,
            'status' => (string) $rule->status,     // 导出时的状态，只作参考；导入一律是草稿（停用）
            'source_system_id' => (int) $rule->source_system_id,
            'source_column_id' => (int) $rule->source_column_id,
            'source_definition_id' => (int) $rule->source_definition_id,
            'target_system_id' => (int) $rule->target_system_id,
            'target_column_id' => (int) $rule->target_column_id,
            'target_definition_id' => (int) $rule->target_definition_id,
            'split_mode' => (string) $rule->split_mode,
            'source_subform_id' => $rule->source_subform_id,
            'config' => $config,
            'refs' => $refs,
        ];
    }

    /**
     * 原始行（kit DocgenPort::listRules 用）：真实号、config 原样（只去掉市场自己的记号），不含企业号 / 创建人等。
     *
     * @return array<string, mixed>
     */
    public static function raw(DgRule $rule): array
    {
        $config = is_array($rule->config) ? $rule->config : [];
        unset($config[self::MARKER], $config[self::SUSPEND_MARKER]);
        $config = self::withoutPeople($config);

        return [
            'id' => (int) $rule->id,
            'name' => (string) $rule->name,
            'status' => (string) $rule->status,
            'version' => (int) $rule->version,
            'source_system_id' => (int) $rule->source_system_id,
            'source_column_id' => (int) $rule->source_column_id,
            'source_definition_id' => (int) $rule->source_definition_id,
            'target_system_id' => (int) $rule->target_system_id,
            'target_column_id' => (int) $rule->target_column_id,
            'target_definition_id' => (int) $rule->target_definition_id,
            'split_mode' => (string) $rule->split_mode,
            'source_subform_id' => $rule->source_subform_id,
            'config' => $config,
        ];
    }

    /** @return list<array{ref: string, kind: string, used_in: list<array{rule_id: int, path: string}>}> */
    public function placeholders(): array
    {
        $out = [];
        foreach ($this->uses as $ref => $uses) {
            $out[] = ['ref' => $ref, 'kind' => 'member', 'used_in' => $uses];
        }

        return $out;
    }

    /**
     * 「发通知」里指定的人和部门、字段取值里固定的人和部门，都是本企业的编号，不能带到别的企业：去掉。
     * 字段取值去掉以后，那个字段是必填的话，启用时会提示管理员重新选。
     * 去掉以后一个收件人都不剩的，把通知关掉（装好以后由管理员重新选人再打开），其余收件方式照旧。
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private static function withoutPeople(array $config): array
    {
        if (is_array($config['mappings'] ?? null)) {
            $config['mappings'] = array_values(array_filter($config['mappings'], static fn ($m): bool => ! FixedTargets::handles((string) ($m['source']['kind'] ?? ''))));
        }
        if (! is_array($config['notify'] ?? null)) {
            return $config;
        }
        $notify = RuleConfig::notify($config);
        $notify['to']['users'] = [];
        $notify['to']['depts'] = [];
        if ($notify['to']['roles'] === [] && ! $notify['to']['submitter'] && $notify['to']['fields'] === []) {
            $notify['enabled'] = false;
        }
        $config['notify'] = $notify;

        return $config;
    }

    private function placeholder(int $userId, int $ruleId, string $path): string
    {
        $ref = $this->members[$userId] ??= 'role:docgen_m'.(count($this->members) + 1);
        $this->uses[$ref][] = ['rule_id' => $ruleId, 'path' => $path];

        return $ref;
    }

    /**
     * 把包里的一条规则整理成可以写库的属性。不连平台（不查表单是否发布、字段在不在）：
     * 导入的规则一律是草稿，真正的整套校验在 enable（RulesController::enable 同一套 RuleValidator）时做。
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $bindings
     * @return array{attributes: array<string, mixed>|null, errors: list<string>, missing: list<string>}
     */
    public static function prepareImport(array $item, array $bindings, bool $raw = false): array
    {
        $errors = [];
        $missing = [];
        $name = trim((string) ($item['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 60) {
            $errors[] = 'name 必填，不超过 60 个字';
        }
        $ids = [];
        foreach (['source_system_id', 'source_column_id', 'source_definition_id', 'target_system_id', 'target_column_id', 'target_definition_id'] as $k) {
            $v = $item[$k] ?? null;
            $ids[$k] = (is_int($v) || (is_string($v) && ctype_digit($v))) ? (int) $v : 0;
            if ($ids[$k] <= 0) {
                $errors[] = "$k 必须是大于 0 的整数（kit 先把逻辑键换成新企业的号）";
            }
        }
        $split = (string) ($item['split_mode'] ?? '');
        if (! in_array($split, [DgRule::SPLIT_RECORD, DgRule::SPLIT_ROW, DgRule::SPLIT_GROUP], true)) {
            $errors[] = 'split_mode 只能是 record / row / group';
        }
        $subform = $item['source_subform_id'] ?? null;
        if ($subform !== null && (! is_string($subform) || strlen($subform) > 128)) {
            $errors[] = 'source_subform_id 必须是不超过 128 个字符的字符串';
        }
        $config = $item['config'] ?? null;
        if (! is_array($config)) {
            $errors[] = 'config 必须是对象';
            $config = [];
        }
        unset($config[self::MARKER], $config[self::SUSPEND_MARKER]);

        $config = self::withoutPeople($config);

        $actor = is_array($config['actor'] ?? null) ? $config['actor'] : null;
        if ($actor !== null && array_key_exists('user_id', $actor)) {
            $uid = $actor['user_id'];
            if ($raw) {
                // 原始模式：kit 已经把角色换成目标企业的真实成员号；还是占位说明没映射，拒绝
                if (! is_int($uid) && ! (is_string($uid) && ctype_digit($uid))) {
                    $errors[] = 'config.actor.user_id 在原始模式下必须是真实成员号（或 0）';
                } else {
                    $config['actor']['user_id'] = (int) $uid;
                }
            } elseif (is_string($uid) && str_starts_with($uid, 'role:')) {
                $bound = $bindings[$uid] ?? null;
                $bound = (is_int($bound) || (is_string($bound) && ctype_digit($bound))) ? (int) $bound : 0;
                if ($bound <= 0) {
                    $missing[] = $uid;
                }
                $config['actor']['user_id'] = $bound;
            } elseif ((int) $uid !== 0) {
                // 包里出现了真实的成员号：那是别的企业的人，不能原样写进来
                $errors[] = 'config.actor.user_id 必须是 role:* 占位（或 0）';
            }
        }

        if ($errors !== [] || $missing !== []) {
            return ['attributes' => null, 'errors' => $errors, 'missing' => $missing];
        }

        return ['attributes' => $ids + [
            'name' => $name,
            'split_mode' => $split,
            'source_subform_id' => $subform,
            'config' => $config,
        ], 'errors' => [], 'missing' => []];
    }
}
