<?php

namespace App\Http\Controllers;

use App\Domain\Generation\Contract\FieldTypeVocabulary;
use App\Domain\Generation\Stage;
use App\Infrastructure\Llm\ModelGateway;
use Illuminate\Http\JsonResponse;

/**
 * 生成器元数据：阶段清单与字段类型词表。
 *
 * 前端的向导条与字段编辑下拉框都从这里取，避免类型清单在前后端各写一份。
 */
class MetaController extends Controller
{
    public function __construct(private readonly ModelGateway $deepseek) {}

    public function __invoke(): JsonResponse
    {
        return response()->json([
            'data' => [
                // 只报「是否已配置」，绝不下发 Key 本身或其片段
                'deepseek_configured' => $this->deepseek->isConfigured(),
                'stages' => array_map(static fn (Stage $s): array => [
                    'value' => $s->value,
                    'label' => $s->label(),
                    'index' => $s->index(),
                    'requires_confirmation' => $s->requiresConfirmation(),
                ], Stage::ordered()),
                'field_types' => FieldTypeVocabulary::catalog(),
            ],
        ]);
    }
}
