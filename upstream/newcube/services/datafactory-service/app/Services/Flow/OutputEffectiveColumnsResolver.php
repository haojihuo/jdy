<?php

namespace App\Services\Flow;

/**
 * 保存画布时在 output_visible_fields 为空的情况下，推导与物化一致的输出列（业务列名）。
 */
class OutputEffectiveColumnsResolver
{
    public function __construct(
        private readonly OutputPreviewShapeBuilder $previewShapeBuilder,
    ) {}

    /**
     * @param  list<string>|null  $outputVisibleFields  传 null 表示不按输出清单裁剪，取上游全量列
     * @return list<string>
     */
    public function resolveColumnLabels(int $appId, int $flowId, int $outputFlowNodeDbId, ?array $outputVisibleFields): array
    {
        $shape = $this->previewShapeBuilder->buildForOutputNode(
            $appId,
            $flowId,
            $outputFlowNodeDbId,
            $outputVisibleFields,
        );

        return $shape['columns'];
    }
}
