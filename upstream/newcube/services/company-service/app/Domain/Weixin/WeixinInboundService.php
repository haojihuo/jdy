<?php

namespace App\Domain\Weixin;

use App\Models\Tenant\WeixinInboundMessage;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

class WeixinInboundService
{
    private const SORTABLE = [
        'received_at' => 'received_at',
        'openid' => 'openid',
        'nickname' => 'nickname',
        'content' => 'content',
        'msg_type' => 'msg_type',
        'created_at' => 'created_at',
    ];

    public function __construct(
        private readonly WeixinFollowerService $followers,
    ) {}

    /**
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int}
     */
    public function list(string $keyword = '', int $page = 1, int $pageSize = 15, string $sortBy = 'received_at', string $sortOrder = 'desc'): array
    {
        $page = max(1, $page);
        $pageSize = min(100, max(1, $pageSize));
        $column = self::SORTABLE[$sortBy] ?? 'received_at';
        $direction = strtolower($sortOrder) === 'asc' ? 'asc' : 'desc';

        $query = WeixinInboundMessage::query();

        $kw = trim($keyword);
        if ($kw !== '') {
            $like = '%'.$kw.'%';
            $query->where(function ($q) use ($like): void {
                $q->where('openid', 'like', $like)
                    ->orWhere('nickname', 'like', $like)
                    ->orWhere('content', 'like', $like);
            });
        }

        /** @var LengthAwarePaginator<int, WeixinInboundMessage> $paginator */
        $paginator = $query
            ->orderBy($column, $direction)
            ->orderByDesc('id')
            ->paginate($pageSize, ['*'], 'page', $page);

        $openids = [];
        foreach ($paginator->items() as $row) {
            $openids[] = (string) $row->openid;
        }
        $followerMap = $this->followers->mapByOpenids($openids);
        $memberNames = app(WeixinMemberBindService::class)->mapMemberNamesByOpenids($openids);

        $items = [];
        foreach ($paginator->items() as $row) {
            $openid = (string) $row->openid;
            $items[] = $this->toPublic(
                $row,
                $followerMap[$openid] ?? null,
                $memberNames[$openid] ?? null
            );
        }

        return [
            'items' => $items,
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function getById(int $id): array
    {
        $row = WeixinInboundMessage::query()->find($id);
        if ($row === null) {
            throw ValidationException::withMessages([
                'id' => ["\u{5165}\u{7ad9}\u{6d88}\u{606f}\u{4e0d}\u{5b58}\u{5728}"],
            ]);
        }

        $map = $this->followers->mapByOpenids([(string) $row->openid]);

        $openid = (string) $row->openid;
        $memberNames = app(WeixinMemberBindService::class)->mapMemberNamesByOpenids([$openid]);

        return $this->toPublic($row, $map[$openid] ?? null, $memberNames[$openid] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    private function toPublic(
        WeixinInboundMessage $row,
        ?\App\Models\Tenant\WeixinFollower $follower = null,
        ?string $memberName = null,
    ): array {
        $openid = (string) $row->openid;
        $nickname = trim((string) ($row->nickname ?? ''));
        $avatar = trim((string) ($row->avatar_url ?? ''));
        $remark = null;

        if ($follower !== null) {
            if (trim((string) ($follower->nickname ?? '')) !== '') {
                $nickname = trim((string) $follower->nickname);
            }
            if (trim((string) ($follower->avatar_url ?? '')) !== '') {
                $avatar = trim((string) $follower->avatar_url);
            }
            $remark = $follower->remark_name;
        }

        $displayName = WeixinFollowerService::displayName(
            $nickname !== '' ? $nickname : null,
            $remark,
            $openid,
            $memberName
        );

        return [
            'id' => (int) $row->id,
            'openid' => $openid,
            'nickname' => $nickname !== '' ? $nickname : null,
            'display_name' => $displayName,
            'avatar_url' => $avatar !== '' ? $avatar : null,
            'msg_type' => (string) $row->msg_type,
            'content' => $row->content,
            'event_key' => $row->event_key,
            'wechat_msg_id' => $row->wechat_msg_id,
            'replied' => (bool) $row->replied,
            'received_at' => optional($row->received_at)?->format('Y-m-d H:i:s'),
            'created_at' => optional($row->created_at)?->toISOString(),
            'updated_at' => optional($row->updated_at)?->toISOString(),
        ];
    }
}
