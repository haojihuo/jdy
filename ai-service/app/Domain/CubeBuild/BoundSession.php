<?php

namespace App\Domain\CubeBuild;

use App\Domain\CubeBuild\Models\CubeBinding;

/**
 * 绑定了手建系统的会话，不许再走旧的「发布 / 同步 / 演示系统」（契约 37 · 2）：
 * 那几个入口会在后台整套写数据，覆盖人搭的内容。开关关着也照样拦，因为绑定还在。
 */
final class BoundSession
{
    public static function bound(int $companyId, int $sessionId): bool
    {
        return CubeBinding::query()->where('company_id', $companyId)->where('session_id', $sessionId)->exists();
    }

    /**
     * 旧会话接口进来时查（BoundSessionGuard，S11-1）：读要能搭这个系统；写只给绑定的人和企业超管。
     * 没绑定的会话不管。读用 15 秒内的权限结果（页面会轮询），写每次现查。
     */
    public static function guard(int $companyId, int $userId, int $sessionId, bool $write): void
    {
        $binding = self::tableless(static fn () => CubeBinding::query()->where('company_id', $companyId)->where('session_id', $sessionId)->first());
        if ($binding === null) {
            return;
        }
        self::assertMay($companyId, $userId, $binding, $write);
    }

    /**
     * 这个人能不能读 / 写（解绑也算写）这条绑定对应的会话。读要能搭这个系统；写只给绑定人和企业超管，且也要仍有搭建权限。
     * 系统已经被删掉时绑定保护不了什么了：只放绑定人和超管，别人照旧拒绝（否则会话谁也打不开）。
     */
    public static function assertMay(int $companyId, int $userId, CubeBinding $binding, bool $write): void
    {
        if ($userId <= 0) {
            throw CubeError::forbidden(self::DENY);
        }
        try {
            $super = app(CubeAccess::class)->check($companyId, $userId, (int) $binding->system_app_id, $write)['super'];
        } catch (CubeError $e) {
            if ($e->errorCode === 'CUBE_CHECK_FAILED') {
                throw $e;
            }
            if ($e->errorCode === 'CUBE_NOT_FOUND' && ((int) $binding->bound_by === $userId || app(SystemReader::class)->permission($companyId, $userId)['super'])) {
                return;
            }
            // 不在范围里、没权限：说法统一，不透露这段对话在搭哪个系统
            throw CubeError::forbidden(self::DENY);
        }
        if ($write && ! $super && (int) $binding->bound_by !== $userId) {
            throw CubeError::forbidden(self::DENY_WRITE);
        }
    }

    /**
     * 给出的会话里，这个人读不了的那些（绑了系统、又没有读权限）。用量明细据此隐去标题和编号（S11 复测 2）。
     *
     * @param  list<int>  $sessionIds
     * @return list<int>
     */
    public static function unreadable(int $companyId, int $userId, array $sessionIds): array
    {
        if ($sessionIds === []) {
            return [];
        }
        $bindings = self::tableless(static fn () => CubeBinding::query()->where('company_id', $companyId)->whereIn('session_id', $sessionIds)->get()) ?? [];
        $out = [];
        foreach ($bindings as $b) {
            try {
                self::assertMay($companyId, $userId, $b, false);
            } catch (CubeError) {
                $out[] = (int) $b->session_id;
            }
        }

        return $out;
    }

    public const DENY = '这段对话是用 AI 搭建系统用的，您没有搭建那个系统的权限，看不了也改不了。';

    public const DENY_WRITE = '这段对话是同事用 AI 搭建系统时开的，只有他本人和企业超级管理员可以修改、停止或删除。';

    /**
     * 会话列表：别人绑了系统的会话不列出来（企业超管除外）。只有真有这种会话时才去查是不是超管。
     *
     * @param  \Illuminate\Database\Eloquent\Builder<\App\Models\AiGenSession>  $query
     */
    public static function filterList($query, int $companyId, int $userId): void
    {
        if (! self::tableless(static fn () => CubeBinding::query()->where('company_id', $companyId)->where('bound_by', '!=', $userId)->exists())) {
            return;
        }
        try {
            if ($userId > 0 && app(SystemReader::class)->permission($companyId, $userId)['super']) {
                return;
            }
        } catch (CubeError) {
            // 查不到就按不是超管处理：少列几条，不多给
        }
        $query->whereNotExists(static fn ($q) => $q->selectRaw('1')->from('ai_cube_bindings')
            ->whereColumn('ai_cube_bindings.session_id', 'ai_gen_sessions.id')->where('ai_cube_bindings.bound_by', '!=', $userId));
    }

    /** 还没跑 AI 搭建的迁移（表不存在）时等于没有绑定：先换代码后迁移也不会让旧会话接口全部报错。别的数据库错误照常抛 */
    private static function tableless(\Closure $query): mixed
    {
        try {
            return $query();
        } catch (\Illuminate\Database\QueryException $e) {
            if (! \Illuminate\Support\Facades\Schema::hasTable('ai_cube_bindings')) {
                return null;
            }
            throw $e;
        }
    }

    public static function assertFree(int $companyId, int $sessionId): void
    {
        if (self::bound($companyId, $sessionId)) {
            throw new CubeError('CUBE_SESSION_BOUND', '这段对话正在帮您搭「CUBE系统设置」里的系统，不能从这里发布、同步或生成演示系统。请回到系统里点「开始搭建」。');
        }
    }
}
