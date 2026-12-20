<?php

namespace App\Publish\Sync;

use App\Publish\ImportFailure;
use App\Publish\PageSchemaBuilder;
use Throwable;

/**
 * 原子同步第 ② 步：预检，一律不写平台（契约 43 · 7.2 ②）。
 *
 * 平台没有「只校验不写」的接口（契约风险 3），所以能在本地看出来的毛病都在这里拦下：
 *   - 最新蓝图里没有悬空引用（选择数据指向的单据、报表取的单据和字段、打印 / 审批 / 页面挂的栏目都还在）；
 *   - 每个要改 / 要删的对象在地址簿里有平台 id（没有 = 平台上找不到了，可能有人在平台上删了）；
 *   - 要写的表单定义、页面、报表图能在本地拼出来；
 *   - 平台连得上：对这套系统做一次只读调用。
 * 有一项不过，整趟一处不写。
 */
class SyncPrecheck
{
    public const CODE = 'SYNC_PRECHECK_FAILED';

    /**
     * @param  array<int, array<string, mixed>>  $steps  SyncSteps::plan()['steps']
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $idMap
     * @return array<int, array<string, mixed>> 问题清单；空 = 通过
     */
    public function check(array $steps, array $current, array $idMap, int $appId, ?SyncPlatform $platform): array
    {
        $errors = [];
        $columns = SyncSteps::columnsByKey($current);

        if ($appId <= 0) {
            $errors[] = $this->error('app', 'app', '这套系统在平台上的编号丢了，没法同步。');
        }

        $this->checkDangling($current, $columns, $errors);
        $this->checkIds($steps, $idMap, $columns, $errors);
        $this->checkBuildable($steps, $current, $idMap, $appId, $errors);
        // R2：要写的单据生成规则先按平台口径在本地查一遍（平台没有只校验不写的接口）
        $this->checkDocRules($steps, $current, $errors);

        // 前面已经不过就不必再去敲平台
        if ($errors === [] && $platform !== null) {
            try {
                $platform->probe($appId);
            } catch (ImportFailure $e) {
                $errors[] = $this->error('platform', (string) $appId, '连不上在用的系统（'.$e->getMessage().'），这次没有改动任何东西，稍后再试。');
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, array<string, mixed>>  $columns
     * @param  array<int, array<string, mixed>>  $errors
     */
    private function checkDangling(array $current, array $columns, array &$errors): void
    {
        $nameOf = static fn (string $key): string => (string) ($columns[$key]['name'] ?? $key);

        foreach (is_array($current['forms'] ?? null) ? $current['forms'] : [] as $formKey => $form) {
            if (! is_array($form) || ! isset($columns[(string) $formKey])) {
                continue;
            }

            foreach (is_array($form['fieldSchema'] ?? null) ? $form['fieldSchema'] : [] as $field) {
                if (! is_array($field) || ($field['type'] ?? '') !== 'select_data') {
                    continue;
                }

                $target = (string) ($field['specialSettings']['__targetFormKey'] ?? '');

                if ($target !== '' && ! isset($columns[$target])) {
                    $errors[] = $this->error('definition', (string) $formKey,
                        '「'.$nameOf((string) $formKey).'」的「'.($field['label'] ?? $field['code'] ?? '').'」要从一张已经不存在的单据里选数据，先在工作台里改好再同步。');
                }
            }
        }

        foreach (['print_templates' => '打印模板', 'approval_flows' => '审批流'] as $list => $what) {
            foreach (is_array($current[$list] ?? null) ? $current[$list] : [] as $item) {
                $key = is_array($item) ? (string) ($item['__columnKey'] ?? '') : '';

                if ($key !== '' && ! isset($columns[$key])) {
                    $errors[] = $this->error($list === 'print_templates' ? 'print' : 'flow', $key,
                        '「'.($item['form_name'] ?? $key).'」的'.$what.'挂在一张已经不存在的单据上，先在工作台里改好再同步。');
                }
            }
        }

        $dataFlows = SyncSteps::byPatternCode($current['data_flows'] ?? null);

        foreach ($dataFlows as $code => $flow) {
            $name = (string) ($flow['name'] ?? $code);
            $owner = (string) ($flow['__columnKey'] ?? '');

            if ($owner !== '' && ! isset($columns[$owner])) {
                $errors[] = $this->error('data_flow', $code, '报表「'.$name.'」挂在一张已经不存在的单据上，先在工作台里改好再同步。');
            }

            foreach (is_array($flow['data']['nodes'] ?? null) ? $flow['data']['nodes'] : [] as $node) {
                if (! is_array($node) || ($node['type'] ?? '') !== 'input') {
                    continue;
                }

                $source = SyncSteps::placeholderKeys(['data' => ['nodes' => [$node]]])[0] ?? null;

                if ($source === null) {
                    continue;
                }

                if (! isset($columns[$source])) {
                    $errors[] = $this->error('data_flow', $code, '报表「'.$name.'」取数的单据已经不存在了，先在工作台里改好再同步。');

                    continue;
                }

                $available = $this->topLevelCodes($current, $source);

                if ($available === null) {
                    continue;
                }

                foreach (is_array($node['config']['select_field_codes'] ?? null) ? $node['config']['select_field_codes'] : [] as $fieldCode) {
                    if (! isset($available[(string) $fieldCode])) {
                        $errors[] = $this->error('data_flow', $code,
                            '报表「'.$name.'」要取的一个填写项在「'.$nameOf($source).'」里已经没有了，先在工作台里改好再同步。');
                    }
                }
            }
        }

        foreach (SyncSteps::pagesByKey($current) as $key => $page) {
            if (! isset($columns[$key])) {
                continue;
            }

            if ((string) ($page['page_type'] ?? '') !== 'dashboard') {
                $pattern = (string) ($page['pattern_code'] ?? '');

                if ($pattern === '' || ! isset($dataFlows[$pattern])) {
                    $errors[] = $this->error('page', $key, '报表页「'.($page['name'] ?? $key).'」的数据来源报表不存在，先在工作台里改好再同步。');
                }
            }
        }
    }

    /**
     * 单据里最外层填写项的 code。表单没有字段清单（老蓝图）时返回 null，不查。
     *
     * @param  array<string, mixed>  $current
     * @return array<string, true>|null
     */
    private function topLevelCodes(array $current, string $formKey): ?array
    {
        $fields = $current['forms'][$formKey]['fieldSchema'] ?? null;

        if (! is_array($fields) || $fields === []) {
            return null;
        }

        $codes = [];

        foreach ($fields as $field) {
            if (is_array($field) && ($field['parentId'] ?? null) === null) {
                foreach (['code', 'id'] as $attr) {
                    if (($field[$attr] ?? '') !== '') {
                        $codes[(string) $field[$attr]] = true;
                    }
                }
            }
        }

        return $codes;
    }

    /**
     * 每一步要用的平台 id：要么地址簿里有，要么是这一趟前面的步骤会建出来的。
     *
     * @param  array<int, array<string, mixed>>  $steps
     * @param  array<string, mixed>  $idMap
     * @param  array<string, array<string, mixed>>  $columns
     * @param  array<int, array<string, mixed>>  $errors
     */
    private function checkIds(array $steps, array $idMap, array $columns, array &$errors): void
    {
        $willHave = [];
        $reported = [];

        foreach ($steps as $step) {
            foreach ($step['needs'] ?? [] as [$kind, $key]) {
                if ($key === '' || isset($willHave[$kind][$key]) || SyncSteps::idOf(SyncSteps::mapOf($idMap, $kind)[$key] ?? null) > 0) {
                    continue;
                }

                if (isset($reported[$kind.':'.$key])) {
                    continue;
                }

                $reported[$kind.':'.$key] = true;
                $label = $kind === 'columns'
                    ? '「'.($columns[$key]['name'] ?? $step['label'] ?? $key).'」'
                    : '「'.($step['label'] ?? $key).'」用到的'.($kind === 'data_flows' ? '报表' : '对象');

                $errors[] = $this->error((string) $step['kind'], (string) $step['object_key'],
                    $label.'在系统里找不到了，可能有人在平台上删了。这次没有改动任何东西。');
            }

            if ($step['phase'] === SyncSteps::CREATE) {
                $made = match ($step['kind']) {
                    'column' => 'columns',
                    'data_flow' => 'data_flows',
                    'definition' => 'definitions',
                    default => null,
                };

                if ($made !== null) {
                    $willHave[$made][(string) $step['object_key']] = true;
                }
            }
        }
    }

    /**
     * 表单定义、仪表盘能在本地拼出来（用占位 id 拼一遍，抛错就算拼不出）。
     *
     * @param  array<int, array<string, mixed>>  $steps
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $idMap
     * @param  array<int, array<string, mixed>>  $errors
     */
    private function checkBuildable(array $steps, array $current, array $idMap, int $appId, array &$errors): void
    {
        $pages = SyncSteps::pagesByKey($current);
        $columns = SyncSteps::columnsByKey($current);
        $fakeIds = [];
        $names = [];

        foreach ($columns as $key => $column) {
            $fakeIds[$key] = (int) (SyncSteps::mapOf($idMap, 'columns')[$key] ?? 0) ?: 1;
            $names[$key] = (string) $column['name'];
        }

        foreach ($steps as $step) {
            $key = (string) $step['object_key'];

            try {
                if ($step['kind'] === 'definition' && $step['action'] === 'save_version') {
                    $form = $current['forms'][$key] ?? null;

                    if (! is_array($form) || ! is_array($form['fieldSchema'] ?? [])) {
                        throw new \UnexpectedValueException('表单内容不完整');
                    }

                    SyncSteps::resolveReferences($form, max(1, $appId), $idMap);
                    json_encode($form, JSON_THROW_ON_ERROR);
                }

                if ($step['kind'] === 'page' && ($pages[$key]['page_type'] ?? '') === 'dashboard') {
                    (new PageSchemaBuilder)->dashboard(
                        $fakeIds[$key] ?? 1,
                        (string) ($pages[$key]['name'] ?? $key),
                        is_array($pages[$key]['widgets'] ?? null) ? $pages[$key]['widgets'] : [],
                        $fakeIds,
                        $names,
                        $pages[$key],
                    );
                }

                if ($step['kind'] === 'data_flow' && $step['phase'] !== SyncSteps::DELETE) {
                    $flow = SyncSteps::byPatternCode($current['data_flows'] ?? null)[$key] ?? null;

                    if (! is_array($flow)) {
                        throw new \UnexpectedValueException('报表内容不完整');
                    }

                    json_encode($flow, JSON_THROW_ON_ERROR);
                }
            } catch (Throwable $e) {
                $errors[] = $this->error((string) $step['kind'], $key, '「'.($step['label'] ?? $key).'」在本地拼不出来（'.$e->getMessage().'），先在工作台里改好再同步。');
            }
        }
    }

    /** @return array<string, mixed> */
    /**
     * @param  array<int, array<string, mixed>>  $steps
     * @param  array<string, mixed>  $current
     * @param  array<int, array<string, mixed>>  $errors
     */
    private function checkDocRules(array $steps, array $current, array &$errors): void
    {
        $bp = null;
        $rules = SyncSteps::docRulesByKey($current);

        foreach ($steps as $step) {
            if (($step['kind'] ?? '') !== 'doc_rule' || ($step['action'] ?? '') === 'delete') {
                continue;
            }
            $bp ??= new \App\Domain\Generation\Blueprint\Blueprint($current);
            $key = (string) $step['object_key'];
            $problems = isset($rules[$key]) ? \App\Domain\Generation\DocRules\DocRuleCheck::problems($bp, $rules[$key]) : ['蓝图里找不到这条规则'];

            foreach ($problems as $problem) {
                $errors[] = $this->error('doc_rule', $key, '自动生成单据'.$problem.'。先在工作台里改好（或跟我说一声）再同步。');
            }
        }

        if ($bp !== null) {
            foreach (\App\Domain\Generation\DocRules\DocRuleCheck::cycles($bp) as $key) {
                $errors[] = $this->error('doc_rule', $key, '几条自动生成单据绕成了一圈（甲生成乙、乙又生成甲），停不下来：给其中一条加上生成条件。');
            }
        }
    }

    private function error(string $kind, string $key, string $message): array
    {
        return [
            'step' => 'precheck',
            'kind' => $kind,
            'object_key' => $key,
            'code' => self::CODE,
            'message' => $message,
        ];
    }
}
