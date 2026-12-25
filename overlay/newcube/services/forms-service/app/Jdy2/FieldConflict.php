<?php

namespace App\Jdy2;

use Illuminate\Http\JsonResponse;

/** jdy2 overlay 新增文件：这次要改的字段，打开以后已经被别人改过。什么都没有写。 */
final class FieldConflict extends \RuntimeException
{
    /** @param list<array{field: string, label: string}> $fields */
    public function __construct(public readonly array $fields)
    {
        $names = array_values(array_unique(array_column($fields, 'label')));
        parent::__construct('「'.implode('」「', array_slice($names, 0, 3)).'」'.(count($names) > 3 ? '等 '.count($names).' 处' : '').'已被别人改过，没有保存');
    }

    public function toResponse(): JsonResponse
    {
        return response()->json(['code' => 'INSTANCE_FIELD_CONFLICT', 'message' => $this->getMessage(), 'data' => ['conflicts' => $this->fields]], 409);
    }
}
