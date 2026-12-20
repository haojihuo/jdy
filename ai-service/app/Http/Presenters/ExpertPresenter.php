<?php

namespace App\Http\Presenters;

use App\Domain\Expert\KnowledgePack;
use App\Models\AiExpert;
use App\Models\AiExpertKnowledge;
use App\Models\AiExpertPack;

class ExpertPresenter
{
    /**
     * @param  bool  $isPlatformCompany  当前请求方是否平台公司，决定内置专家可不可写
     */
    public function expert(AiExpert $expert, bool $isPlatformCompany = false): array
    {
        $pack = $expert->currentPack();

        return [
            'id' => $expert->id,
            'code' => $expert->code,
            'name' => $expert->name,
            'description' => $expert->description,
            'icon' => $expert->icon,
            'domain' => $expert->domain,
            'routing_hints' => $expert->routing_hints_json ?? [],
            'persona' => $expert->persona,
            'status' => $expert->status,
            'sort_order' => $expert->sort_order,
            'is_builtin' => $expert->isBuiltin(),
            // 前端据此决定编辑/删除按钮要不要灰掉，省得点了才报 403
            'editable' => ! $expert->isBuiltin() || $isPlatformCompany,
            'pack_version' => $pack?->version,
            'pack_stats' => $pack?->stats_json ?? KnowledgePack::empty()->stats(),
            'knowledge_count' => $expert->knowledge()->count(),
            'created_at' => $expert->created_at?->toIso8601String(),
            'updated_at' => $expert->updated_at?->toIso8601String(),
        ];
    }

    public function knowledge(AiExpertKnowledge $knowledge): array
    {
        // 刻意不含 raw_text：一篇规范动辄十几万字，列表全量下发没意义
        return [
            'id' => $knowledge->id,
            'expert_id' => $knowledge->expert_id,
            'title' => $knowledge->title,
            'source_type' => $knowledge->source_type,
            'file_name' => $knowledge->file_name,
            'oss_file_id' => $knowledge->oss_file_id,
            'status' => $knowledge->status,
            'compile_error' => $knowledge->compile_error,
            'text_length' => mb_strlen((string) $knowledge->raw_text),
            'stats' => KnowledgePack::fromArray($knowledge->compiled_json)->stats(),
            'created_at' => $knowledge->created_at?->toIso8601String(),
            'updated_at' => $knowledge->updated_at?->toIso8601String(),
        ];
    }

    /** 详情：带上正文与本篇抽取结果，编辑抽屉才拉 */
    public function knowledgeDetail(AiExpertKnowledge $knowledge): array
    {
        return $this->knowledge($knowledge) + [
            'raw_text' => $knowledge->raw_text,
            'compiled' => $knowledge->compiled_json,
        ];
    }

    public function pack(AiExpertPack $pack, bool $withContent = false): array
    {
        $summary = [
            'id' => $pack->id,
            'version' => $pack->version,
            'is_current' => $pack->is_current,
            'stats' => $pack->stats_json ?? $pack->knowledgePack()->stats(),
            'created_at' => $pack->created_at?->toIso8601String(),
        ];

        return $withContent ? $summary + ['pack' => $pack->pack_json] : $summary;
    }
}
