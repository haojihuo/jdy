<?php

namespace App\Jdy2Weixin;

use App\Models\Tenant\IamUser;
use App\Models\Tenant\WeixinMemberBind;
use App\Support\Jdy2\MemberRank;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * jdy2 overlay 新增文件（XG，S02-1）：成员绑定公众号（weixin_member_bind）的几道检查，由 99z-xg 补丁挂进 WeixinMemberBindService。
 *
 * 绑定记录只决定通知发给谁。能不能免密登录由 users-service 的确认记录决定（App\Support\Jdy2\OaLogin），这里不参与。
 *  - 绑定、换绑、解绑之前，先让 users-service 作废这个人在本企业的自动登录；作废不了就不动，请人再试一次。
 *  - OA_LOGIN_CONFIRM 打开后，管理员不能把成员自己绑的微信换成别的，要先解绑。谁能解绑谁看 MemberRank。
 *  - 授权结果只能回到本站；一张票据只能用一次（Cache::pull 是先读后删，两个请求同时来会都成功）。
 */
final class MemberBindGuard
{
    /** 本人输过密码绑的：上游约定是 self 并且没有操作人 */
    public static function isConfirmed(WeixinMemberBind $row): bool
    {
        return (string) $row->bind_source === WeixinMemberBind::SOURCE_SELF && $row->bound_by_user_id === null;
    }

    public static function assertAdminMayBind(int $operatorUserId, int $targetUserId): void
    {
        if ($targetUserId === $operatorUserId || ! (bool) config('jdy2.oa_login_confirm', false)) {
            return;
        }
        $row = WeixinMemberBind::query()->where('user_id', $targetUserId)->first();
        if ($row !== null && (string) $row->bind_source === WeixinMemberBind::SOURCE_SELF) {
            self::fail('target_user_id', '该成员已经自己绑定了微信，不能直接换成别的。确实要换，请先解绑，再重新绑定。');
        }
    }

    public static function assertOwnRedirect(string $uri): void
    {
        $site = rtrim((string) config('weixin.domain_verify_base_url', ''), '/');
        if ($site === '') {
            return; // 没配站点地址：只剩微信后台「网页授权域名」那一道
        }
        if (preg_match('/[\x00-\x20\x7F\\\\]/', $uri) === 1 || self::origin($uri) === null || self::origin($uri) !== self::origin($site)) {
            self::fail('redirect_uri', '这个回调地址不是本系统的网址，不能用来绑定微信。请从系统正式网址打开后再试。');
        }
    }

    public static function claimState(string $state): void
    {
        if (! Cache::add('weixin:member_bind:used:'.hash('sha256', $state), 1, 900)) {
            self::fail('state', '绑定票据已失效，请重新发起绑定');
        }
    }

    /** 写绑定之前。$boundBy 为 null = users-service 刚核对过本人密码 */
    public static function beforeBind(int $companyId, int $userId, string $openid, string $source, ?int $boundBy): void
    {
        $row = WeixinMemberBind::query()->where('user_id', $userId)->first();
        if ($source === WeixinMemberBind::SOURCE_ADMIN) {
            self::assertAdminMayBind(0, $userId);
        }
        if ($source === WeixinMemberBind::SOURCE_SELF && $boundBy === null) {
            if (! (bool) config('jdy2.oa_login_confirm', false)) {
                return; // 开关没开：和以前一样，撞上别人的绑定由上游提示
            }
            // 微信是谁的，以输过密码的人为准：别人没确认过的绑定（代绑、扫错人）让位，不然本人反而绑不上
            WeixinMemberBind::query()->where('openid', $openid)->where('user_id', '!=', $userId)->get()
                ->reject(fn (WeixinMemberBind $r): bool => self::isConfirmed($r))->each(fn (WeixinMemberBind $r) => $r->delete());

            return; // 旧的自动登录由 users-service 自己作废
        }
        if ($row !== null && (string) $row->openid !== $openid) {
            self::revokeLogin($companyId, $userId, true);
        }
    }

    public static function beforeUnbind(int $companyId, int $operatorUserId, int $targetUserId): void
    {
        if ($targetUserId !== $operatorUserId) {
            $levels = IamUser::query()->where('company_id', $companyId)->whereIn('user_id', [$operatorUserId, $targetUserId])->pluck('permission_level', 'user_id');
            $creator = MemberRank::creatorOf($companyId);
            $rank = static fn (int $id): int => MemberRank::of($creator, $id, isset($levels[$id]) ? (string) $levels[$id] : null);
            if (! MemberRank::mayManage($rank($operatorUserId), $rank($targetUserId))) {
                self::fail('target_user_id', '不能解绑这位成员的微信，请本人登录后自行解绑');
            }
        }
        self::revokeLogin($companyId, $targetUserId, true);
    }

    /** 企业关掉自动登录、解绑公众号之后：已经发出去的自动登录一起作废。开关本身已经生效，这里失败只记日志 */
    public static function revokeCompanyLogins(int $companyId, bool $forget): void
    {
        try {
            self::call($companyId, null, $forget);
        } catch (Throwable $e) {
            Log::error('jdy2.weixin_bind.revoke_company_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);
        }
    }

    private static function revokeLogin(int $companyId, int $userId, bool $forget): void
    {
        try {
            self::call($companyId, $userId, $forget);
        } catch (Throwable $e) {
            Log::warning('jdy2.weixin_bind.revoke_failed', ['company_id' => $companyId, 'user_id' => $userId, 'error' => $e->getMessage()]);
            self::fail('target_user_id', '登录服务暂时没有响应，这次没有改动，请稍后再点一次。');
        }
    }

    private static function call(int $companyId, ?int $userId, bool $forget): void
    {
        $base = rtrim((string) config('services.users.base_url', ''), '/');
        Http::connectTimeout(2)->timeout(5)->acceptJson()
            ->post($base.'/api/v1/internal/jdy2/oa-login/revoke', ['company_id' => $companyId, 'user_id' => $userId, 'forget' => $forget])->throw();
    }

    /** @return array{0: string, 1: string, 2: int}|null */
    private static function origin(string $uri): ?array
    {
        $p = parse_url($uri);
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        if (! is_array($p) || empty($p['host']) || isset($p['user']) || isset($p['pass']) || ! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        return [$scheme, strtolower((string) $p['host']), (int) ($p['port'] ?? ($scheme === 'https' ? 443 : 80))];
    }

    private static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
