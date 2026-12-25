<?php

namespace App\Domain\Auth;

use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * 管理员代成员绑定微信：短期 ticket + OAuth code 确认。
 */
class WechatMemberBindService
{
    private const TICKET_CACHE_PREFIX = 'wechat_member_bind_ticket:';

    private const TICKET_TTL_SECONDS = 300;

    public const REDIRECT_PATH = '/user-center/wechat-member-bind-callback';

    private const ADMIN_PERMISSION_LEVELS = ['super_admin', 'admin'];

    public function __construct(
        private readonly WechatBindService $wechatBind,
        private readonly CompanyServiceClient $companyService,
    ) {}

    /**
     * @return array{
     *   bind_ticket: string,
     *   expires_in: int,
     *   channel: string,
     *   target_user_id: int,
     *   target_display_name: string,
     *   target_mobile_masked: string,
     *   oauth_state: string,
     *   redirect_path: string
     * }
     *
     * @throws AuthorizationException
     * @throws ValidationException
     * @throws WechatOpenidExchangeException
     */
    public function createTicket(
        User $operator,
        int $companyId,
        int $targetUserId,
        string $channel = WechatBindService::CHANNEL_OPEN_PLATFORM,
    ): array {
        $this->assertOpenPlatformChannel($channel);
        $this->assertOpenPlatformConfigured();

        if ($companyId <= 0) {
            throw ValidationException::withMessages([
                'company_id' => ['当前登录未选择企业，无法发起代绑。'],
            ]);
        }

        $this->assertOperatorCanDelegate($operator, $companyId);

        if ($targetUserId <= 0) {
            throw ValidationException::withMessages([
                'target_user_id' => ['企业用户 ID 不能为空。'],
            ]);
        }

        $targetUser = User::query()->find($targetUserId);
        if ($targetUser === null) {
            throw ValidationException::withMessages([
                'target_user_id' => ['目标成员不存在。'],
            ]);
        }

        $targetProfile = $this->companyService->orgPlatformUserProfile($companyId, $targetUserId);
        if ($targetProfile === null) {
            throw new AuthorizationException('目标成员不属于当前企业，无法代绑。');
        }

        $this->assertTargetBindable($targetUser, $companyId);
        \App\Support\Jdy2\DelegateBindGuard::assertNotHigher($this->companyService, $companyId, (int) $operator->id, $targetProfile); // jdy2-xc1: bind rank

        $ticket = Str::uuid()->toString();
        Cache::put(
            self::TICKET_CACHE_PREFIX.$ticket,
            [
                'target_user_id' => $targetUserId,
                'operator_user_id' => (int) $operator->id,
                'company_id' => $companyId,
                'channel' => $channel,
                'oauth_state' => $ticket,
                'used' => false,
            ],
            now()->addSeconds(self::TICKET_TTL_SECONDS),
        );

        $displayName = trim((string) ($targetProfile['display_name'] ?? ''));
        if ($displayName === '') {
            $displayName = (string) ($targetUser->username ?: $targetUser->mobile ?: '成员');
        }

        return [
            'bind_ticket' => $ticket,
            'expires_in' => self::TICKET_TTL_SECONDS,
            'channel' => $channel,
            'target_user_id' => $targetUserId,
            'target_display_name' => $displayName,
            'target_mobile_masked' => $this->maskMobile($targetUser->mobile),
            'oauth_state' => $ticket,
            'redirect_path' => self::REDIRECT_PATH,
        ];
    }

    /**
     * @return array{
     *   user_id: int,
     *   wechat_bound: bool,
     *   wechat_bound_at: string|null,
     *   bind_source: string,
     *   operator_user_id: int
     * }
     *
     * @throws AuthorizationException
     * @throws ValidationException
     * @throws WechatOpenidExchangeException
     */
    public function confirmBind(
        User $operator,
        int $companyId,
        string $bindTicket,
        string $code,
        string $channel = WechatBindService::CHANNEL_OPEN_PLATFORM,
    ): array {
        $this->assertOpenPlatformChannel($channel);
        $this->assertOpenPlatformConfigured();

        if ($companyId <= 0) {
            throw ValidationException::withMessages([
                'company_id' => ['当前登录未选择企业，无法完成代绑。'],
            ]);
        }

        $this->assertOperatorCanDelegate($operator, $companyId);

        $bindTicket = trim($bindTicket);
        if ($bindTicket === '') {
            throw ValidationException::withMessages([
                'bind_ticket' => ['代绑票据不能为空。'],
            ]);
        }

        $cacheKey = self::TICKET_CACHE_PREFIX.$bindTicket;
        $payload = Cache::pull($cacheKey);

        if (! is_array($payload)) {
            throw ValidationException::withMessages([
                'bind_ticket' => ['代绑票据无效或已过期，请刷新二维码后重试。'],
            ]);
        }

        if (! empty($payload['used'])) {
            throw ValidationException::withMessages([
                'bind_ticket' => ['代绑票据已使用，请重新生成二维码。'],
            ]);
        }

        $operatorUserId = (int) ($payload['operator_user_id'] ?? 0);
        $ticketCompanyId = (int) ($payload['company_id'] ?? 0);
        $targetUserId = (int) ($payload['target_user_id'] ?? 0);
        $ticketChannel = (string) ($payload['channel'] ?? '');

        if ($operatorUserId !== (int) $operator->id) {
            throw new AuthorizationException('无权使用该代绑票据。');
        }

        if ($ticketCompanyId !== $companyId) {
            throw new AuthorizationException('无权使用该代绑票据。');
        }

        if ($ticketChannel !== $channel) {
            throw ValidationException::withMessages([
                'channel' => ['授权渠道与代绑票据不一致。'],
            ]);
        }

        $targetUser = User::query()->find($targetUserId);
        if ($targetUser === null) {
            throw ValidationException::withMessages([
                'bind_ticket' => ['代绑票据无效或已过期，请刷新二维码后重试。'],
            ]);
        }

        $targetProfile = $this->companyService->orgPlatformUserProfile($companyId, $targetUserId);
        if ($targetProfile === null) {
            throw new AuthorizationException('目标成员不属于当前企业，无法代绑。');
        }

        $this->assertTargetBindable($targetUser, $companyId);
        \App\Support\Jdy2\DelegateBindGuard::assertNotHigher($this->companyService, $companyId, (int) $operator->id, $targetProfile); // jdy2-xc1: bind rank

        $bindResult = $this->wechatBind->bindForUser(
            $targetUser,
            $code,
            $channel,
            null,
        );

        return [
            'user_id' => (int) $bindResult['user_id'],
            'wechat_bound' => true,
            'wechat_bound_at' => $bindResult['wechat_bound_at'],
            'bind_source' => 'admin_delegate',
            'operator_user_id' => (int) $operator->id,
        ];
    }

    /**
     * @throws AuthorizationException
     */
    private function assertOperatorCanDelegate(User $operator, int $companyId): void
    {
        $operatorProfile = $this->companyService->orgPlatformUserProfile($companyId, (int) $operator->id);
        if ($operatorProfile === null) {
            throw new AuthorizationException('当前账号无权为其他成员发起微信代绑。');
        }

        $permissionLevel = (string) ($operatorProfile['permission_level'] ?? '');
        if (! in_array($permissionLevel, self::ADMIN_PERMISSION_LEVELS, true)) {
            throw new AuthorizationException('当前账号无权为其他成员发起微信代绑。');
        }
    }

    /**
     * @throws ValidationException
     */
    private function assertTargetBindable(User $targetUser, int $companyId): void
    {
        \App\Support\Jdy2\DelegateBindGuard::assertTarget($targetUser, $companyId); // jdy2-audit: Z-031 delegate bind target

        if ($this->wechatBind->isWechatBound($targetUser)) {
            throw ValidationException::withMessages([
                'target_user_id' => ['该成员已绑定微信。'],
            ]);
        }

        if ((int) $targetUser->status === AuthConstants::USER_ACCOUNT_PLATFORM_FROZEN) {
            throw ValidationException::withMessages([
                'target_user_id' => ['该成员账号已冻结，无法绑定微信。'],
            ]);
        }

        /** @var UserCompany|null $membership */
        $membership = $targetUser->userCompanies()
            ->where('company_id', $companyId)
            ->first();

        if ($membership === null) {
            throw new AuthorizationException('目标成员不属于当前企业，无法代绑。');
        }

        if ($membership->member_status === AuthConstants::MEMBERSHIP_FROZEN) {
            throw ValidationException::withMessages([
                'target_user_id' => ['该成员账号已冻结，无法绑定微信。'],
            ]);
        }
    }

    /**
     * @throws ValidationException
     */
    private function assertOpenPlatformChannel(string $channel): void
    {
        if ($channel !== WechatBindService::CHANNEL_OPEN_PLATFORM) {
            throw ValidationException::withMessages([
                'channel' => ['管理员代绑仅支持 open_platform 渠道。'],
            ]);
        }
    }

    /**
     * @throws WechatOpenidExchangeException
     */
    private function assertOpenPlatformConfigured(): void
    {
        $appId = (string) config('wechat.open_platform.app_id', '');
        $secret = (string) config('wechat.open_platform.secret', '');
        if ($appId === '' || $secret === '') {
            throw new WechatOpenidExchangeException(
                '微信开放平台未配置，请在 users-service 配置 WECHAT_OPEN_APP_ID 与 WECHAT_OPEN_APP_SECRET。',
                503,
            );
        }
    }

    private function maskMobile(?string $mobile): string
    {
        $mobile = trim((string) $mobile);
        if ($mobile === '' || strlen($mobile) < 7) {
            return $mobile;
        }

        return substr($mobile, 0, 3).'****'.substr($mobile, -4);
    }
}
