<?php

namespace App\Domain\Weixin;

use App\Models\Tenant\WeixinFollower;
use App\Models\Tenant\WeixinInboundMessage;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Company OA follower directory (tenant DB): openid + display profile for push/receive.
 */
class WeixinFollowerService
{
    public function __construct(
        private readonly WeixinOfficialAccountClient $wechat,
    ) {}

    public static function displayName(
        ?string $nickname,
        ?string $remarkName,
        string $openid,
        ?string $memberName = null,
    ): string {
        $member = trim((string) $memberName);
        if ($member !== '') {
            return mb_substr($member, 0, 64);
        }

        $remark = trim((string) $remarkName);
        if ($remark !== '') {
            return mb_substr($remark, 0, 64);
        }

        $nick = trim((string) $nickname);
        if ($nick !== '') {
            return mb_substr($nick, 0, 64);
        }

        $openid = trim($openid);
        if ($openid === '') {
            return "\u{5fae}\u{4fe1}\u{7528}\u{6237}";
        }

        $suffix = mb_strlen($openid) > 4 ? mb_substr($openid, -4) : $openid;

        return "\u{5fae}\u{4fe1}\u{7528}\u{6237}\u{00b7}".$suffix;
    }

    public function tableReady(): bool
    {
        try {
            return Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)->hasTable('weixin_follower');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Upsert follower on inbound interaction; optionally refresh profile via user/info.
     */
    public function touchInteraction(int $companyId, string $openid, ?string $event = null, bool $enrichProfile = true): ?WeixinFollower
    {
        $openid = trim($openid);
        if ($openid === '' || ! $this->tableReady()) {
            return null;
        }

        $event = strtolower(trim((string) $event));
        $now = Carbon::now();

        /** @var WeixinFollower $follower */
        $follower = WeixinFollower::query()->firstOrNew(['openid' => $openid]);
        if (! $follower->exists) {
            $follower->source = WeixinFollower::SOURCE_INBOUND;
            $follower->subscribe_status = WeixinFollower::STATUS_UNKNOWN;
        }

        if ($event === 'subscribe') {
            $follower->subscribe_status = WeixinFollower::STATUS_SUBSCRIBED;
        } elseif ($event === 'unsubscribe') {
            $follower->subscribe_status = WeixinFollower::STATUS_UNSUBSCRIBED;
        } elseif ($follower->subscribe_status === null || $follower->subscribe_status === '') {
            $follower->subscribe_status = WeixinFollower::STATUS_SUBSCRIBED;
        }

        if ($event !== 'unsubscribe') {
            $follower->last_interact_at = $now;
        }

        $follower->save();

        if ($enrichProfile && $event !== 'unsubscribe') {
            $this->enrichFromWechat($companyId, $follower);
        }

        return $follower->refresh();
    }

    /**
     * Best-effort user/info sync; never throws to callers.
     */
    public function enrichFromWechat(int $companyId, WeixinFollower $follower): void
    {
        try {
            $info = $this->wechat->getUserInfo($companyId, (string) $follower->openid);
        } catch (\Throwable $e) {
            WeixinOpsLogger::info('weixin.follower.user_info_failed', $companyId, [
                'openid' => (string) $follower->openid,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        if ($info === null) {
            return;
        }

        $nickname = trim((string) ($info['nickname'] ?? ''));
        $avatar = trim((string) ($info['headimgurl'] ?? ''));
        $unionid = trim((string) ($info['unionid'] ?? ''));
        $subscribe = (int) ($info['subscribe'] ?? 1);

        if ($nickname !== '') {
            $follower->nickname = mb_substr($nickname, 0, 64);
        }
        if ($avatar !== '') {
            $follower->avatar_url = mb_substr($avatar, 0, 512);
        }
        if ($unionid !== '') {
            $follower->unionid = mb_substr($unionid, 0, 128);
        }
        $follower->subscribe_status = $subscribe === 0
            ? WeixinFollower::STATUS_UNSUBSCRIBED
            : WeixinFollower::STATUS_SUBSCRIBED;
        $follower->profile_synced_at = Carbon::now();
        $follower->save();

        // Keep recent inbound rows readable without join (best effort).
        if ($nickname !== '' || $avatar !== '') {
            $recent = WeixinInboundMessage::query()
                ->where('openid', $follower->openid)
                ->orderByDesc('id')
                ->limit(20)
                ->get();

            foreach ($recent as $row) {
                $dirty = false;
                if ($nickname !== '' && trim((string) ($row->nickname ?? '')) === '') {
                    $row->nickname = mb_substr($nickname, 0, 64);
                    $dirty = true;
                }
                if ($avatar !== '' && trim((string) ($row->avatar_url ?? '')) === '') {
                    $row->avatar_url = mb_substr($avatar, 0, 512);
                    $dirty = true;
                }
                if ($dirty) {
                    $row->save();
                }
            }
        }
    }

    /**
     * @return list<array{
     *   id: string,
     *   openid: string,
     *   nickname: string,
     *   avatar: string,
     *   display_name: string,
     *   last_interact_at: string|null,
     *   within_48h: bool
     * }>
     */
    public function listForPush(int $limit = 200, string $keyword = ''): array
    {
        $limit = min(500, max(1, $limit));
        $keyword = trim($keyword);
        $cutoff = Carbon::now()->subHours(48);

        if ($this->tableReady()) {
            $query = WeixinFollower::query()
                ->where('openid', '!=', '')
                ->where(function ($q): void {
                    $q->whereNull('subscribe_status')
                        ->orWhere('subscribe_status', '!=', WeixinFollower::STATUS_UNSUBSCRIBED);
                });

            if ($keyword !== '') {
                $like = '%'.$keyword.'%';
                $query->where(function ($q) use ($like): void {
                    $q->where('nickname', 'like', $like)
                        ->orWhere('remark_name', 'like', $like)
                        ->orWhere('openid', 'like', $like);
                });
            }

            $followers = $query
                ->orderByDesc('last_interact_at')
                ->orderByDesc('id')
                ->limit($limit)
                ->get();

            if ($followers->isNotEmpty()) {
                $out = [];
                foreach ($followers as $follower) {
                    $openid = (string) $follower->openid;
                    $out[] = $this->formatPushRecipient(
                        $openid,
                        $follower->nickname,
                        $follower->remark_name,
                        trim((string) ($follower->avatar_url ?? '')),
                        $follower->last_interact_at,
                        $cutoff,
                    );
                }

                return $this->overlayMemberNamesAndKeyword($out, $keyword, $limit);
            }
        }

        // Fallback: distinct inbound openids (legacy / empty follower table).
        $query = WeixinInboundMessage::query()
            ->select(['openid', 'nickname', 'avatar_url', 'received_at'])
            ->whereNotNull('openid')
            ->where('openid', '!=', '');

        if ($keyword !== '') {
            $like = '%'.$keyword.'%';
            $query->where(function ($q) use ($like): void {
                $q->where('nickname', 'like', $like)
                    ->orWhere('openid', 'like', $like);
            });
        }

        $rows = $query
            ->orderByDesc('received_at')
            ->limit($limit * 5)
            ->get();

        $seen = [];
        $out = [];
        foreach ($rows as $row) {
            $openid = trim((string) $row->openid);
            if ($openid === '' || isset($seen[$openid])) {
                continue;
            }
            $seen[$openid] = true;
            $out[] = $this->formatPushRecipient(
                $openid,
                $row->nickname,
                null,
                trim((string) ($row->avatar_url ?? '')),
                $row->received_at,
                $cutoff,
            );
            if (count($out) >= $limit) {
                break;
            }
        }

        return $this->overlayMemberNamesAndKeyword($out, $keyword, $limit);
    }

    /**
     * @return array{
     *   id: string,
     *   openid: string,
     *   nickname: string,
     *   avatar: string,
     *   display_name: string,
     *   last_interact_at: string|null,
     *   within_48h: bool
     * }
     */
    private function formatPushRecipient(
        string $openid,
        ?string $nickname,
        ?string $remarkName,
        string $avatar,
        mixed $interactAt,
        Carbon $cutoff,
    ): array {
        $display = self::displayName($nickname, $remarkName, $openid);
        $at = $interactAt instanceof Carbon ? $interactAt : null;

        return [
            'id' => $openid,
            'openid' => $openid,
            'nickname' => $display,
            'avatar' => $avatar,
            'display_name' => $display,
            'last_interact_at' => optional($at)?->format('Y-m-d H:i:s'),
            'within_48h' => $at instanceof Carbon && $at->greaterThanOrEqualTo($cutoff),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function overlayMemberNamesAndKeyword(array $items, string $keyword, int $limit): array
    {
        $binds = app(WeixinMemberBindService::class);
        $openids = array_map(static fn (array $row): string => (string) $row['openid'], $items);
        $memberNames = $binds->mapMemberNamesByOpenids($openids);

        foreach ($items as &$item) {
            $openid = (string) $item['openid'];
            $member = $memberNames[$openid] ?? null;
            if ($member === null) {
                continue;
            }
            $display = self::displayName(
                null,
                null,
                $openid,
                $member
            );
            $item['nickname'] = $display;
            $item['display_name'] = $display;
            $item['bound_member'] = true;
        }
        unset($item);

        if ($keyword === '') {
            return $items;
        }

        $kw = mb_strtolower($keyword);
        $filtered = array_values(array_filter($items, static function (array $row) use ($kw): bool {
            $name = mb_strtolower((string) ($row['display_name'] ?? ''));
            $openid = mb_strtolower((string) ($row['openid'] ?? ''));

            return str_contains($name, $kw) || str_contains($openid, $kw);
        }));

        // Also pull binds matched by member_name that were missing from follower page.
        $extraOpenids = $binds->openidsMatchingMemberName($keyword, $limit);
        $have = [];
        foreach ($filtered as $row) {
            $have[(string) $row['openid']] = true;
        }
        $extraNames = $binds->mapMemberNamesByOpenids($extraOpenids);
        foreach ($extraOpenids as $openid) {
            if (isset($have[$openid])) {
                continue;
            }
            $member = $extraNames[$openid] ?? null;
            if ($member === null) {
                continue;
            }
            $filtered[] = [
                'id' => $openid,
                'openid' => $openid,
                'nickname' => $member,
                'avatar' => '',
                'display_name' => $member,
                'last_interact_at' => null,
                'within_48h' => false,
                'bound_member' => true,
            ];
            $have[$openid] = true;
            if (count($filtered) >= $limit) {
                break;
            }
        }

        return array_slice($filtered, 0, $limit);
    }

    /**
     * @param  list<string>  $openids
     * @return array<string, WeixinFollower>
     */
    public function mapByOpenids(array $openids): array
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

        $map = [];
        foreach (WeixinFollower::query()->whereIn('openid', $openids)->get() as $follower) {
            $map[(string) $follower->openid] = $follower;
        }

        return $map;
    }
}
