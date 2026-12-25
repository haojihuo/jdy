<?php

namespace App\Extensions;

use App\Models\AiTool;
use App\Models\AiToolVersion;
use App\Tools\Definition\ToolDefinition;
use App\Tools\Definition\ToolDefinitionException;
use App\Tools\Runtime\ToolException;
use Illuminate\Support\Facades\DB;

/** 把草稿发布成新一版。搭建页和对话共用 */
class Publisher
{
    public function __construct(private readonly TrialGate $gate) {}

    /** 总开关开着时的发布：锁住这一行，核对试跑凭据，再出新版 */
    public function publish(int $companyId, int $toolId, int $userId, ?string $note = null): AiTool
    {
        return DB::transaction(function () use ($companyId, $toolId, $userId, $note): AiTool {
            $tool = AiTool::query()->where('company_id', $companyId)->whereKey($toolId)->lockForUpdate()->first();
            if ($tool === null) {
                throw ToolException::notFound();
            }
            try {
                ToolDefinition::fromArray((array) $tool->draft);
            } catch (ToolDefinitionException $e) {
                throw new ToolException($e->errors[0], 'TOOL_DEFINITION_INVALID', 422, false, ['errors' => $e->errors]);
            }
            $this->gate->assertPublishable($tool);
            self::write($tool, $userId, $note);

            return $tool;
        });
    }

    public static function write(AiTool $tool, int $userId, ?string $note): void
    {
        $definition = ToolDefinition::fromArray((array) $tool->draft)->toArray();
        $next = (int) $tool->version + 1;
        AiToolVersion::query()->create([
            'tool_id' => $tool->id,
            'version' => $next,
            'definition' => $definition,
            'note' => $note,
            'published_by' => $userId,
            'published_at' => now(),
        ]);
        $tool->version = $next;
        $tool->status = AiTool::STATUS_PUBLISHED;
        $tool->updated_by = $userId;
        $tool->save();
    }
}
