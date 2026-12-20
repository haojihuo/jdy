<?php

namespace App\Hs\Concerns;

use App\Hs\HsException;

/**
 * 乐观锁（ai-locked）：表带 `version` 整数列；更新时 `$model->saveIfVersion($expected)`。
 * 前端把读到的 version 原样带回；别人先改了就 409，让用户刷新。
 */
trait OptimisticLock
{
    /** @param array<string, mixed> $attributes 业务字段（version 不要放进来，由这里维护） */
    public function saveIfVersion(int $expected, array $attributes = []): void
    {
        $this->fill($attributes);
        $dirty = $this->getDirty();
        $this->version = $expected + 1;
        $dirty['version'] = $expected + 1;
        if ($this->usesTimestamps()) {
            $this->updateTimestamps();
            $dirty[$this->getUpdatedAtColumn()] = $this->{$this->getUpdatedAtColumn()};
        }
        $n = $this->newQueryWithoutScopes()
            ->where($this->getKeyName(), $this->getKey())
            ->where('version', $expected)
            ->update($dirty);
        if ($n !== 1) {
            throw HsException::conflict();
        }
        $this->syncOriginal();
    }
}
