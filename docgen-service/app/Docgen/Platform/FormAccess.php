<?php

namespace App\Docgen\Platform;

/**
 * 某个人对某个栏目的有效数据权限（company-service effective-access 的结果）。
 *
 * createdByUserIds === null → 全部；[] → 一条都看不到；其它 → 只能看这些人建的。
 */
final class FormAccess
{
    /** @param  list<int>|null  $createdByUserIds */
    public function __construct(
        public readonly bool $canRead,
        public readonly ?array $createdByUserIds,
        public readonly string $dataScope = '',
        public readonly bool $isSuperAdmin = false,
        public readonly bool $canCreate = false,
        public readonly bool $canMutate = false,
    ) {}

    public static function denied(): self
    {
        return new self(canRead: false, createdByUserIds: [], dataScope: 'none');
    }

    /**
     * 自动生成时读来源单据用：不按某个人的数据范围。
     * 自动生成没有「正在操作的人」；能不能生成由规则决定，规则是企业管理员配的，
     * 读到的内容只按规则的字段对应写进目标单据，不回给任何浏览器。只在 Planner::planAuto 里用。
     */
    public static function system(): self
    {
        return new self(canRead: true, createdByUserIds: null, dataScope: 'manage_all', isSuperAdmin: true);
    }

    /** @param  array<string, mixed>  $data  effective-access 的返回体 */
    public static function fromPayload(array $data): self
    {
        $ids = [];
        if (array_key_exists('created_by_user_ids', $data)) {
            $raw = $data['created_by_user_ids'];
            if ($raw === null) {
                $ids = null;
            } elseif (is_array($raw)) {
                $ids = array_values(array_unique(array_filter(array_map('intval', $raw), static fn (int $id): bool => $id > 0)));
            }
        }

        return new self(
            canRead: ! empty($data['can_read']),
            createdByUserIds: $ids,
            dataScope: is_string($data['data_scope'] ?? null) ? $data['data_scope'] : '',
            isSuperAdmin: ! empty($data['is_super_admin']),
            canCreate: ! empty($data['can_create']),
            canMutate: ! empty($data['can_mutate']),
        );
    }

    /**
     * 转成 forms-service 认的强制头，和网关 FormsEngineController::resolvePublishAccessHeaders 一致。
     * 带上这组头以后，数据范围由 forms-service 自己过滤，我们不用再判断一遍。
     *
     * @return array<string, string>
     */
    public function toFormHeaders(): array
    {
        $createdBy = '*';
        if ($this->createdByUserIds !== null) {
            $createdBy = $this->createdByUserIds === [] ? '' : implode(',', $this->createdByUserIds);
        }

        return [
            'X-Form-Access-Enforce' => '1',
            'X-Form-Data-Scope' => $this->dataScope,
            'X-Form-Created-By-In' => $createdBy,
            'X-Form-Can-Create' => $this->canCreate ? '1' : '0',
            'X-Form-Can-Read' => $this->canRead ? '1' : '0',
            'X-Form-Can-Mutate' => $this->canMutate ? '1' : '0',
            'X-Form-Is-Super-Admin' => $this->isSuperAdmin ? '1' : '0',
        ];
    }
}
