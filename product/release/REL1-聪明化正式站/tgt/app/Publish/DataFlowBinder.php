<?php

namespace App\Publish;

/**
 * 把数据流画布上的占位数据源换成真的。
 *
 * 蓝图里输入节点的 dataset_code 写的是 `{{cube:栏目key}}`：生成的时候栏目还没建，
 * 拿不到数据工厂认的 source_code。落库这一刻栏目 id 有了，才能去数据工厂
 * 注册数据源、把占位符换掉。
 *
 * 导入和差异同步都要做这件事，逻辑也完全一样，所以抽出来共用 —— 尤其是
 * 「字段按并集注册」这一条：数据源以表单为单位 upsert，各条流各注册各的，
 * 会互相把对方要用的字段挤掉，这种错只在运行时才显形，抄两份迟早抄歪一份。
 */
class DataFlowBinder
{
    private const PLACEHOLDER = '/^\{\{cube:(.+)\}\}$/';

    /** @var array<string, string> columnKey => source_code，本趟注册过的不再注册 */
    private array $registered = [];

    /**
     * @param  array<string, int>  $columnIds  蓝图栏目 key => 租户库 column_id
     * @param  array<string, array<int, string>>  $fieldCodes  栏目 key => 要注册的字段并集
     */
    public function __construct(
        private readonly TenantWriter $writer,
        private readonly int $dataFactoryAppId,
        private readonly int $appId,
        private readonly array $columnIds,
        private readonly array $fieldCodes,
    ) {}

    /**
     * 每张表单要注册进数据工厂的字段并集。
     *
     * @param  array<int, array<string, mixed>>  $dataFlows
     * @return array<string, array<int, string>>
     */
    public static function fieldCodesOf(array $dataFlows): array
    {
        $codes = [];

        foreach ($dataFlows as $flow) {
            foreach (self::nodesOf($flow) as $node) {
                $columnKey = self::placeholderKey($node);

                if ($columnKey === null) {
                    continue;
                }

                $selected = $node['config']['select_field_codes'] ?? null;

                foreach (is_array($selected) ? $selected : [] as $field) {
                    $codes[$columnKey][(string) $field] = true;
                }
            }
        }

        return array_map(static fn (array $set): array => array_keys($set), $codes);
    }

    /**
     * @param  array<string, mixed>  $flow
     * @return array<int, array<string, mixed>> 绑好数据源的节点
     *
     * @throws ImportFailure
     */
    public function bind(array $flow): array
    {
        $nodes = self::nodesOf($flow);
        $patternCode = (string) ($flow['pattern_code'] ?? '');

        foreach ($nodes as $index => $node) {
            $columnKey = self::placeholderKey($node);

            if ($columnKey === null) {
                continue;
            }

            $columnId = (int) ($this->columnIds[$columnKey] ?? 0);

            if ($columnId <= 0) {
                throw new ImportFailure(
                    'data_flows',
                    $patternCode,
                    '数据流的数据源表单还没建好，无法注册数据源。',
                );
            }

            $this->registered[$columnKey] ??= $this->writer->registerDataSource(
                $this->dataFactoryAppId,
                $this->appId,
                $columnId,
                (string) ($flow['form_name'] ?? $columnKey),
                $this->fieldCodes[$columnKey] ?? [],
                $patternCode,
            );

            $nodes[$index]['config']['dataset_code'] = $this->registered[$columnKey];
        }

        return array_values($nodes);
    }

    /**
     * @param  array<string, mixed>  $flow
     * @return array<int, array<string, mixed>>
     */
    public static function edgesOf(array $flow): array
    {
        $edges = $flow['data']['edges'] ?? null;

        return array_values(array_filter(is_array($edges) ? $edges : [], 'is_array'));
    }

    /**
     * @param  array<string, mixed>  $flow
     * @return array<int, array<string, mixed>>
     */
    private static function nodesOf(array $flow): array
    {
        $nodes = $flow['data']['nodes'] ?? null;

        return array_values(array_filter(is_array($nodes) ? $nodes : [], 'is_array'));
    }

    /** @param array<string, mixed> $node */
    private static function placeholderKey(array $node): ?string
    {
        $code = (string) ($node['config']['dataset_code'] ?? '');

        return preg_match(self::PLACEHOLDER, $code, $matches) === 1 ? $matches[1] : null;
    }
}
