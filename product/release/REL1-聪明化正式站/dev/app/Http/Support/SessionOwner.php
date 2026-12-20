<?php

namespace App\Http\Support;

use App\Models\AiGenSession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;

/**
 * R1（2026-12-17，用户定「改成只看自己的」）：AI 工作台会话（含 AI 鼠标搭建绑定的会话）只属于创建人。
 *
 * 同企业其他人——包括有「AI 生成系统」查看 / 编辑权限的管理员、企业超管——看不到、改不了、删不掉，接口一律回 404（不暴露存在）。
 * 归属看 ai_gen_sessions.user_id（建会话时写入，非空）。已发布到平台的系统本身不受影响（那是平台应用，按平台权限）。
 *
 * 收口：BoundSessionGuard（挂在所有带 {session} 的业务路由组上）逐个请求判；列表类接口用 scope() 过滤。
 * 别人的会话在关口被换成一个不存在的编号再往下走，所以回的状态码、错误码和「没有这个会话」一字不差，靠枚举编号看不出哪些存在。
 */
final class SessionOwner
{
    /** 永远不会存在的会话编号 */
    public const MISSING_ID = PHP_INT_MAX;

    /**
     * 本企业里有这个会话、却不是这个人建的，才算「别人的」（返回 true）。
     * 不存在、别的企业的返回 false：那些照旧交给控制器，按「没有这个会话」处理。
     */
    public static function othersSession(int $companyId, int $userId, int $sessionId): bool
    {
        try {
            $owner = AiGenSession::withTrashed()->where('company_id', $companyId)->whereKey($sessionId)->value('user_id');
        } catch (QueryException) {
            return false; // 没有会话表（只测导入引擎的用例）：交给控制器
        }

        return $owner !== null && ($userId <= 0 || (int) $owner !== $userId);
    }

    /** 列表只列自己的 */
    public static function scope(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', max(0, $userId));
    }
}
