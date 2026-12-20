<?php

namespace App\Models;

/**
 * jdy2 overlay 新增文件（审计修复 Z-191）：在上游的 token 模型上只改一件事 —— last_used_at 降频写。
 *
 * Sanctum 每次鉴权成功都会 forceFill(['last_used_at' => now()])->save()，全站每个请求都要过一次 /auth/me，
 * 等于把每个读请求都变成一次 UPDATE。这里在「只有 last_used_at 变了、而且上次写入还在 N 秒之内」时跳过这次保存。
 * 空闲超时（Z-077）判断时已经把这 N 秒算进去了，不会因为少写而提前判超时。
 */
class Jdy2PersonalAccessToken extends PersonalAccessToken
{
    // 子类类名变了，表名必须写死，否则 Eloquent 会按类名去找 jdy2_personal_access_tokens
    protected $table = 'personal_access_tokens';

    public function save(array $options = [])
    {
        if ($this->exists) {
            $dirty = $this->getDirty();
            if (count($dirty) === 1 && array_key_exists('last_used_at', $dirty)) {
                $seconds = (int) config('jdy2.token_touch_seconds', 300);
                $previous = $this->getOriginal('last_used_at');
                if ($seconds > 0 && $previous !== null && now()->diffInSeconds($previous, true) < $seconds) {
                    // 把属性还原成库里的值，免得后面有人读到一个没落库的时间
                    $this->attributes['last_used_at'] = $this->getRawOriginal('last_used_at');

                    return true;
                }
            }
        }

        return parent::save($options);
    }
}
