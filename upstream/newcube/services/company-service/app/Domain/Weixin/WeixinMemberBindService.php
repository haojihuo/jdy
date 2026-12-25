<?php

namespace App\Domain\Weixin;

use App\Models\Tenant\IamUser;
use App\Models\Tenant\WeixinFollower;
use App\Models\Tenant\WeixinMemberBind;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Bind company OA openid to platform members (tenant DB). Never writes users.wechat_*.
 */
class WeixinMemberBindService
{
    private const TICKET_TTL_SECONDS = 300;

    private const TICKET_CACHE_PREFIX = 'weixin:member_bind:ticket:';

    public function __construct(
        private readonly WeixinOfficialAccountClient $wechat,
        private readonly WeixinFollowerService $followers,
    ) {}

    public function tableReady(): bool
    {
        try {
            return Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)->hasTable('weixin_member_bind');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param  list<string>  $openids
     * @return array<string, string> openid => member display name
     */
    public function mapMemberNamesByOpenids(array $openids): array
    {
        if ($openids === [] || ! $this->tableReady()) {
            return [];
        }

        $openids = array_values(array_unique(array_filter(array_map(
            static fn ($id): string => trim((string) $id),
            $openids
        ))));
        if ($openids === []) {
            return [];
        }

        $rows = WeixinMemberBind::query()
            ->whereIn('openid', $openids)
            ->get(['openid', 'user_id', 'member_name']);

        if ($rows->isEmpty()) {
            return [];
        }

        $userIds = $rows->pluck('user_id')->map(static fn ($id) => (int) $id)->all();
        $iamNames = IamUser::query()
            ->whereIn('user_id', $userIds)
            ->pluck('display_name', 'user_id');

        $out = [];
        foreach ($rows as $row) {
            $openid = (string) $row->openid;
            $fresh = trim((string) ($iamNames[(int) $row->user_id] ?? ''));
            $snap = trim((string) ($row->member_name ?? ''));
            $name = $fresh !== '' ? $fresh : $snap;
            if ($name !== '') {
                $out[$openid] = mb_substr($name, 0, 64);
            }
        }

        return $out;
    }

    /**
     * @param  list<int>  $userIds
     * @return array<int, bool> user_id => bound
     */
    public function mapBoundByUserIds(array $userIds): array
    {
        if ($userIds === [] || ! $this->tableReady()) {
            return [];
        }

        $userIds = array_values(array_unique(array_filter(array_map(
            static fn ($id): int => (int) $id,
            $userIds
        ))));
        if ($userIds === []) {
            return [];
        }

        $bound = WeixinMemberBind::query()
            ->whereIn('user_id', $userIds)
            ->pluck('user_id')
            ->map(static fn ($id) => (int) $id)
            ->all();

        $set = array_fill_keys($bound, true);
        $out = [];
        foreach ($userIds as $uid) {
            $out[$uid] = isset($set[$uid]);
        }

        return $out;
    }

    /**
     * @param  list<int>  $userIds
     * @return array<int, string|null>  user_id => openid (null when unbound)
     */
    public function mapOpenidsByUserIds(array $userIds): array
    {
        if ($userIds === [] || ! $this->tableReady()) {
            return [];
        }

        $userIds = array_values(array_unique(array_filter(array_map(
            static fn ($id): int => (int) $id,
            $userIds
        ))));
        if ($userIds === []) {
            return [];
        }

        $rows = WeixinMemberBind::query()
            ->whereIn('user_id', $userIds)
            ->get(['user_id', 'openid']);

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->user_id] = (string) $row->openid;
        }

        return $map;
    }

    /**
     * @return list<string>
     */
    public function openidsMatchingMemberName(string $keyword, int $limit = 200): array
    {
        if ($keyword === '' || ! $this->tableReady()) {
            return [];
        }

        $like = '%'.$keyword.'%';

        return WeixinMemberBind::query()
            ->where('member_name', 'like', $like)
            ->orderByDesc('id')
            ->limit($limit)
            ->pluck('openid')
            ->map(static fn ($id) => (string) $id)
            ->all();
    }

    /**
     * Look up a bound user by OA openid (for oa-login silent auth).
     *
     * @return array{user_id: int, iam_user_id: int, openid: string, unionid: string|null, member_name: string|null}|null
     */
    public function findByOpenid(string $openid): ?array
    {
        $openid = trim($openid);
        if ($openid === '' || ! $this->tableReady()) {
            return null;
        }

        /** @var WeixinMemberBind|null $row */
        $row = WeixinMemberBind::query()->where('openid', $openid)->first();
        if ($row === null) {
            return null;
        }

        return [
            'user_id' => (int) $row->user_id,
            'iam_user_id' => (int) $row->iam_user_id,
            'openid' => (string) $row->openid,
            'unionid' => $row->unionid,
            'member_name' => $row->member_name,
        ];
    }

    /**
     * Bind OA openid to a platform user (self-service from oa-bindlogin).
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function bindUserByOpenid(int $companyId, int $userId, string $openid, ?string $unionid): array
    {
        return $this->upsertBind(
            $companyId,
            $userId,
            $openid,
            $unionid,
            null,
            null,
            WeixinMemberBind::SOURCE_SELF,
            null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function statusForUser(int $userId): array
    {
        if ($userId <= 0 || ! $this->tableReady()) {
            return [
                'bound' => false,
                'user_id' => $userId,
                'openid' => null,
                'member_name' => null,
                'nickname' => null,
                'avatar_url' => null,
                'bound_at' => null,
            ];
        }

        /** @var WeixinMemberBind|null $row */
        $row = WeixinMemberBind::query()->where('user_id', $userId)->first();
        if ($row === null) {
            return [
                'bound' => false,
                'user_id' => $userId,
                'openid' => null,
                'member_name' => null,
                'nickname' => null,
                'avatar_url' => null,
                'bound_at' => null,
            ];
        }

        return $this->toPublic($row);
    }

    /**
     * @return array{authorize_url: string, state: string, expires_in: int, target_user_id: int, scope: string, appid: string}
     *
     * @throws ValidationException
     */
    public function createTicket(
        int $companyId,
        int $operatorUserId,
        string $redirectUri,
        ?int $targetUserId = null,
        ?string $scope = null,
    ): array {
        if (! $this->tableReady()) {
            throw ValidationException::withMessages([
                'weixin_member_bind' => ["\u{6210}\u{5458}\u{7ed1}\u{5b9a}\u{8868}\u{672a}\u{5c31}\u{7eea}\u{ff0c}\u{8bf7}\u{7a0d}\u{540e}\u{91cd}\u{8bd5}"],
            ]);
        }

        $targetUserId = $targetUserId !== null && $targetUserId > 0 ? $targetUserId : $operatorUserId;
        if ($targetUserId !== $operatorUserId) {
            $this->assertAdmin($companyId, $operatorUserId);
        }

        $iam = IamUser::query()
            ->where('company_id', $companyId)
            ->where('user_id', $targetUserId)
            ->first();
        if ($iam === null) {
            throw ValidationException::withMessages([
                'target_user_id' => ["\u{76ee}\u{6807}\u{6210}\u{5458}\u{4e0d}\u{5728}\u{5f53}\u{524d}\u{4f01}\u{4e1a}\u{7ec4}\u{7ec7}\u{4e2d}"],
            ]);
        }

        \App\Jdy2Weixin\MemberBindGuard::assertAdminMayBind($operatorUserId, $targetUserId); // jdy2-xg: ticket checks
        $redirectUri = trim($redirectUri);
        \App\Jdy2Weixin\MemberBindGuard::assertOwnRedirect($redirectUri);
        if ($redirectUri === '' || ! preg_match('#^https?://#i', $redirectUri)) {
            throw ValidationException::withMessages([
                'redirect_uri' => ["\u{8bf7}\u{63d0}\u{4f9b}\u{6709}\u{6548}\u{7684}\u{56de}\u{8c03}\u{5730}\u{5740} redirect_uri"],
            ]);
        }

        $state = Str::random(40);
        $built = $this->wechat->buildOAuthAuthorizeUrl($companyId, $redirectUri, $state, $scope);

        Cache::put(self::TICKET_CACHE_PREFIX.$state, [
            'company_id' => $companyId,
            'target_user_id' => $targetUserId,
            'operator_user_id' => $operatorUserId,
            'bind_source' => $targetUserId === $operatorUserId
                ? WeixinMemberBind::SOURCE_SELF
                : WeixinMemberBind::SOURCE_ADMIN,
            'redirect_uri' => $redirectUri,
            'created_at' => Carbon::now()->toIso8601String(),
        ], self::TICKET_TTL_SECONDS);

        return [
            'authorize_url' => $built['authorize_url'],
            'state' => $state,
            'expires_in' => self::TICKET_TTL_SECONDS,
            'target_user_id' => $targetUserId,
            'scope' => $built['scope'],
            'appid' => $built['appid'],
        ];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function confirmByState(string $state, string $code): array
    {
        $state = trim($state);
        $code = trim($code);
        if ($state === '' || $code === '') {
            throw ValidationException::withMessages([
                'code' => ["\u{7f3a}\u{5c11}\u{6388}\u{6743} code / state"],
            ]);
        }

        \App\Jdy2Weixin\MemberBindGuard::claimState($state); // jdy2-xg: state once
        $ticket = Cache::get(self::TICKET_CACHE_PREFIX.$state);
        Cache::forget(self::TICKET_CACHE_PREFIX.$state);
        if (! is_array($ticket)) {
            throw ValidationException::withMessages([
                'state' => ["\u{7ed1}\u{5b9a}\u{7968}\u{636e}\u{5df2}\u{5931}\u{6548}\u{ff0c}\u{8bf7}\u{91cd}\u{65b0}\u{53d1}\u{8d77}\u{7ed1}\u{5b9a}"],
            ]);
        }

        $companyId = (int) ($ticket['company_id'] ?? 0);
        $targetUserId = (int) ($ticket['target_user_id'] ?? 0);
        $operatorUserId = (int) ($ticket['operator_user_id'] ?? 0);
        $bindSource = (string) ($ticket['bind_source'] ?? WeixinMemberBind::SOURCE_SELF);
        if ($companyId <= 0 || $targetUserId <= 0) {
            throw ValidationException::withMessages([
                'state' => ["\u{7ed1}\u{5b9a}\u{7968}\u{636e}\u{65e0}\u{6548}"],
            ]);
        }

        $oauth = $this->wechat->exchangeOAuthCode($companyId, $code);
        $openid = trim((string) ($oauth['openid'] ?? ''));
        if ($openid === '') {
            throw ValidationException::withMessages([
                'code' => ["\u{672a}\u{80fd}\u{83b7}\u{53d6}\u{670d}\u{52a1}\u{53f7} openid"],
            ]);
        }

        $nickname = null;
        $avatar = null;
        $accessToken = trim((string) ($oauth['access_token'] ?? ''));
        $scope = (string) ($oauth['scope'] ?? '');
        if ($accessToken !== '' && str_contains($scope, 'snsapi_userinfo')) {
            $profile = $this->wechat->getSnsUserInfo($accessToken, $openid);
            if (is_array($profile)) {
                $nickname = trim((string) ($profile['nickname'] ?? '')) ?: null;
                $avatar = trim((string) ($profile['headimgurl'] ?? '')) ?: null;
            }
        }

        if ($nickname === null) {
            $cgi = $this->wechat->getUserInfo($companyId, $openid);
            if (is_array($cgi)) {
                $nickname = trim((string) ($cgi['nickname'] ?? '')) ?: null;
                $avatar = trim((string) ($cgi['headimgurl'] ?? '')) ?: $avatar;
            }
        }

        return $this->upsertBind(
            $companyId,
            $targetUserId,
            $openid,
            trim((string) ($oauth['unionid'] ?? '')) ?: null,
            $nickname,
            $avatar,
            $bindSource,
            $operatorUserId > 0 ? $operatorUserId : null,
        );
    }

    /**
     * @throws ValidationException
     */
    public function unbindUser(int $companyId, int $operatorUserId, ?int $targetUserId = null): void
    {
        if (! $this->tableReady()) {
            return;
        }

        $targetUserId = $targetUserId !== null && $targetUserId > 0 ? $targetUserId : $operatorUserId;
        if ($targetUserId !== $operatorUserId) {
            $this->assertAdmin($companyId, $operatorUserId);
        }

        \App\Jdy2Weixin\MemberBindGuard::beforeUnbind($companyId, $operatorUserId, $targetUserId); // jdy2-xg: before unbind
        WeixinMemberBind::query()->where('user_id', $targetUserId)->delete();
    }

    public function isAdmin(int $companyId, int $operatorUserId): bool
    {
        if ($companyId <= 0 || $operatorUserId <= 0) {
            return false;
        }

        /** @var IamUser|null $iam */
        $iam = IamUser::query()
            ->where('company_id', $companyId)
            ->where('user_id', $operatorUserId)
            ->first();

        $level = (string) ($iam?->permission_level ?? '');

        return in_array($level, [IamUser::PERMISSION_SUPER_ADMIN, IamUser::PERMISSION_ADMIN], true);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function upsertBind(
        int $companyId,
        int $userId,
        string $openid,
        ?string $unionid,
        ?string $nickname,
        ?string $avatar,
        string $bindSource,
        ?int $boundByUserId,
    ): array {
        /** @var IamUser|null $iam */
        $iam = IamUser::query()
            ->where('company_id', $companyId)
            ->where('user_id', $userId)
            ->first();
        if ($iam === null) {
            throw ValidationException::withMessages([
                'target_user_id' => ["\u{76ee}\u{6807}\u{6210}\u{5458}\u{4e0d}\u{5728}\u{5f53}\u{524d}\u{4f01}\u{4e1a}\u{7ec4}\u{7ec7}\u{4e2d}"],
            ]);
        }

        $memberName = trim((string) $iam->display_name);
        if ($memberName === '') {
            $memberName = "\u{6210}\u{5458}".$userId;
        }

        \App\Jdy2Weixin\MemberBindGuard::beforeBind($companyId, $userId, $openid, $bindSource, $boundByUserId); // jdy2-xg: before bind

        $conflictOpenid = WeixinMemberBind::query()
            ->where('openid', $openid)
            ->where('user_id', '!=', $userId)
            ->exists();
        if ($conflictOpenid) {
            throw ValidationException::withMessages([
                'openid' => ["\u{8be5}\u{5fae}\u{4fe1}\u{5df2}\u{7ed1}\u{5b9a}\u{5176}\u{4ed6}\u{4f01}\u{4e1a}\u{6210}\u{5458}\u{ff0c}\u{8bf7}\u{5148}\u{89e3}\u{7ed1}\u{540e}\u{518d}\u{8bd5}"],
            ]);
        }

        /** @var WeixinMemberBind $row */
        $row = WeixinMemberBind::query()->updateOrCreate(
            ['user_id' => $userId],
            [
                'iam_user_id' => (int) $iam->id,
                'openid' => $openid,
                'unionid' => $unionid,
                'nickname' => $nickname !== null ? mb_substr($nickname, 0, 64) : null,
                'avatar_url' => $avatar !== null ? mb_substr($avatar, 0, 512) : null,
                'member_name' => mb_substr($memberName, 0, 64),
                'bind_source' => $bindSource === WeixinMemberBind::SOURCE_ADMIN
                    ? WeixinMemberBind::SOURCE_ADMIN
                    : WeixinMemberBind::SOURCE_SELF,
                'bound_by_user_id' => $boundByUserId,
                'bound_at' => Carbon::now(),
            ]
        );

        $this->syncFollowerProfile($openid, $unionid, $nickname, $avatar, $memberName);

        WeixinOpsLogger::info('weixin.member_bind.confirmed', $companyId, [
            'user_id' => $userId,
            'openid' => $openid,
            'bind_source' => $bindSource,
        ]);

        return $this->toPublic($row->fresh() ?? $row);
    }

    private function syncFollowerProfile(
        string $openid,
        ?string $unionid,
        ?string $nickname,
        ?string $avatar,
        string $memberName,
    ): void {
        if (! $this->followers->tableReady()) {
            return;
        }

        /** @var WeixinFollower|null $follower */
        $follower = WeixinFollower::query()->where('openid', $openid)->first();
        $payload = [
            'openid' => $openid,
            'unionid' => $unionid,
            'remark_name' => mb_substr($memberName, 0, 64),
            'source' => WeixinFollower::SOURCE_OAUTH,
        ];
        if ($nickname !== null && $nickname !== '') {
            $payload['nickname'] = mb_substr($nickname, 0, 64);
        }
        if ($avatar !== null && $avatar !== '') {
            $payload['avatar_url'] = mb_substr($avatar, 0, 512);
        }

        if ($follower === null) {
            $payload['subscribe_status'] = WeixinFollower::STATUS_UNKNOWN;
            $payload['last_interact_at'] = Carbon::now();
            WeixinFollower::query()->create($payload);
        } else {
            $follower->fill($payload);
            $follower->save();
        }
    }

    /**
     * @throws ValidationException
     */
    private function assertAdmin(int $companyId, int $operatorUserId): void
    {
        if (! $this->isAdmin($companyId, $operatorUserId)) {
            throw ValidationException::withMessages([
                'target_user_id' => ["\u{4ec5}\u{7ba1}\u{7406}\u{5458}\u{53ef}\u{4e3a}\u{5176}\u{4ed6}\u{6210}\u{5458}\u{7ed1}\u{5b9a}\u{4f01}\u{4e1a}\u{670d}\u{52a1}\u{53f7}"],
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function toPublic(WeixinMemberBind $row): array
    {
        return [
            'bound' => true,
            'user_id' => (int) $row->user_id,
            'openid' => (string) $row->openid,
            'member_name' => $row->member_name,
            'nickname' => $row->nickname,
            'avatar_url' => $row->avatar_url,
            'bind_source' => (string) $row->bind_source,
            'bound_at' => optional($row->bound_at)?->format('Y-m-d H:i:s'),
        ];
    }
}
