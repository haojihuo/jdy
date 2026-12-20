<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HsRoleMapping extends Model
{
    protected $table = 'hs_role_mappings';

    protected $guarded = [];

    protected $casts = ['system_id' => 'int'];

    public const SUBJECT_TYPES = ['all', 'level', 'dept', 'user'];

    public const DATA_SCOPES = ['self', 'dept', 'all'];

    /** 数据范围从宽到窄的序：多条映射命中时取最宽 */
    public const SCOPE_RANK = ['self' => 1, 'dept' => 2, 'all' => 3];

    /**
     * 某成员命中这条映射吗。
     *
     * @param  list<int>  $deptIds
     */
    public function matches(int $userId, string $level, array $deptIds): bool
    {
        return match ($this->subject_type) {
            'all' => true,
            'level' => $this->subject_id === $level,
            'dept' => in_array((int) $this->subject_id, $deptIds, true),
            'user' => (int) $this->subject_id === $userId,
            default => false,
        };
    }
}
