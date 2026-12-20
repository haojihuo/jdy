<?php

namespace App\Domain\Expert;

use App\Models\AiExpert;
use App\Models\AiExpertKnowledge;
use App\Models\AiExpertPack;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Newcube\Nacos\Api\ApiError;

/**
 * 专家的增删改查与知识包版本管理。
 *
 * 权限只有一条规则，但它贯穿每个写操作：**平台内置专家（company_id 为 null）
 * 只有平台公司能改**。租户看得见、用得上，但改不了 —— 内置知识包是全租户共享
 * 的，一家改了所有人都受影响。租户想调整就自己建一个私有专家。
 */
class ExpertService
{
    /**
     * 这家企业能看到的专家：平台内置 + 自己建的。
     *
     * @return Collection<int, AiExpert>
     */
    public function visible(int $companyId, bool $activeOnly = false): Collection
    {
        return AiExpert::query()
            ->visibleTo($companyId)
            ->when($activeOnly, fn ($q) => $q->where('status', AiExpert::STATUS_ACTIVE))
            ->orderByRaw('company_id IS NULL DESC') // 内置排前面
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /** 跨企业访问一律当作不存在，不泄漏专家是否存在 */
    public function find(int $companyId, int $expertId): AiExpert
    {
        $expert = AiExpert::query()->visibleTo($companyId)->whereKey($expertId)->first();

        if ($expert === null) {
            throw new HttpResponseException(
                ApiError::json('EXPERT_NOT_FOUND', 'ai.expert_not_found', 404)
            );
        }

        return $expert;
    }

    /**
     * 写之前先问一句：你动得了这个专家吗。
     *
     * @throws HttpResponseException
     */
    public function assertWritable(AiExpert $expert, bool $isPlatformCompany): void
    {
        if ($expert->isBuiltin() && ! $isPlatformCompany) {
            throw new HttpResponseException(
                ApiError::json('EXPERT_READONLY', 'ai.expert_readonly', 403)
            );
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(int $companyId, int $userId, array $data, bool $isPlatformCompany): AiExpert
    {
        // 只有平台公司能造内置专家；其余一律落到自己名下
        $builtin = $isPlatformCompany && (bool) ($data['is_builtin'] ?? false);

        return AiExpert::query()->create([
            'company_id' => $builtin ? null : $companyId,
            'code' => $this->uniqueCode($builtin ? null : $companyId, (string) $data['code']),
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'icon' => $data['icon'] ?? null,
            'domain' => $data['domain'] ?? null,
            'routing_hints_json' => $data['routing_hints'] ?? null,
            'persona' => $data['persona'] ?? null,
            'status' => $data['status'] ?? AiExpert::STATUS_ACTIVE,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'created_by' => $userId,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(AiExpert $expert, array $data): AiExpert
    {
        // code 与归属不给改：知识包、历史会话都靠它们对上号
        $expert->update(array_filter([
            'name' => $data['name'] ?? null,
            'description' => $data['description'] ?? null,
            'icon' => $data['icon'] ?? null,
            'domain' => $data['domain'] ?? null,
            'routing_hints_json' => $data['routing_hints'] ?? null,
            'persona' => $data['persona'] ?? null,
            'status' => $data['status'] ?? null,
            'sort_order' => $data['sort_order'] ?? null,
        ], static fn ($v): bool => $v !== null));

        return $expert->refresh();
    }

    public function delete(AiExpert $expert): void
    {
        // 软删：已经用它生成过的会话还要能说清自己当初依据的是什么
        $expert->delete();
    }

    private function uniqueCode(?int $companyId, string $code): string
    {
        $code = trim($code) !== '' ? trim($code) : 'expert';
        $base = $code;
        $suffix = 1;

        while (AiExpert::query()
            ->when($companyId === null, fn ($q) => $q->whereNull('company_id'))
            ->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId))
            ->where('code', $code)
            ->exists()
        ) {
            $suffix++;
            $code = $base.'_'.$suffix;
        }

        return $code;
    }

    // ---------- 知识包版本 ----------

    /**
     * 存一版新的知识包并设为当前版本。
     *
     * 版本号在事务里取最大值加一，而不是用自增主键：编译是并发的，两篇知识
     * 同时编译完时不能抢到同一个版本号。
     *
     * @param  array<string, mixed>  $pack
     */
    public function publishPack(AiExpert $expert, array $pack, ?int $userId = null): AiExpertPack
    {
        return DB::transaction(function () use ($expert, $pack, $userId): AiExpertPack {
            $previous = AiExpertPack::query()
                ->where('expert_id', $expert->id)
                ->lockForUpdate()
                ->orderByDesc('version')
                ->first();

            AiExpertPack::query()
                ->where('expert_id', $expert->id)
                ->update(['is_current' => false]);

            return AiExpertPack::query()->create([
                'expert_id' => $expert->id,
                'version' => ($previous?->version ?? 0) + 1,
                'pack_json' => $pack,
                'stats_json' => KnowledgePack::fromArray($pack)->stats(),
                'is_current' => true,
                'created_by' => $userId,
            ]);
        });
    }

    /** 回到某个历史版本：把它重新标成当前版本，不复制也不删后面的 */
    public function activatePack(AiExpert $expert, int $version): AiExpertPack
    {
        $pack = AiExpertPack::query()
            ->where('expert_id', $expert->id)
            ->where('version', $version)
            ->first();

        if ($pack === null) {
            throw new HttpResponseException(
                ApiError::json('EXPERT_PACK_NOT_FOUND', 'ai.expert_pack_not_found', 404)
            );
        }

        DB::transaction(function () use ($expert, $pack): void {
            AiExpertPack::query()->where('expert_id', $expert->id)->update(['is_current' => false]);
            $pack->update(['is_current' => true]);
        });

        return $pack->refresh();
    }

    // ---------- 知识条目 ----------

    /**
     * @param  array<string, mixed>  $data
     */
    public function addKnowledge(AiExpert $expert, int $userId, array $data): AiExpertKnowledge
    {
        return AiExpertKnowledge::query()->create([
            'expert_id' => $expert->id,
            'title' => $data['title'],
            'source_type' => $data['source_type'] ?? AiExpertKnowledge::SOURCE_PASTE,
            'oss_file_id' => $data['oss_file_id'] ?? null,
            'file_name' => $data['file_name'] ?? null,
            'raw_text' => $data['raw_text'] ?? '',
            'status' => AiExpertKnowledge::STATUS_PENDING,
            'created_by' => $userId,
        ]);
    }

    public function findKnowledge(AiExpert $expert, int $knowledgeId): AiExpertKnowledge
    {
        $knowledge = AiExpertKnowledge::query()
            ->where('expert_id', $expert->id)
            ->whereKey($knowledgeId)
            ->first();

        if ($knowledge === null) {
            throw new HttpResponseException(
                ApiError::json('EXPERT_KNOWLEDGE_NOT_FOUND', 'ai.expert_knowledge_not_found', 404)
            );
        }

        return $knowledge;
    }
}
