<?php

namespace App\Domain\Weixin;

use App\Models\Tenant\WeixinArticle;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * WeChat OA article drafts: biz_type = message | publish.
 * Message articles can broadcast to all OA followers (mass/sendall).
 */
class WeixinArticleService
{
    private const SORTABLE = [
        'title' => 'title',
        'description' => 'description',
        'link_url' => 'link_url',
        'updated_at' => 'updated_at',
        'created_at' => 'created_at',
        'sort_no' => 'sort_no',
        'broadcast_at' => 'broadcast_at',
    ];

    public function __construct(
        private readonly WeixinOfficialAccountClient $wechat,
        private readonly WeixinBroadcastCapabilityService $capability,
    ) {}

    /**
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int}
     *
     * @throws ValidationException
     */
    public function list(
        string $bizType,
        string $keyword = '',
        int $page = 1,
        int $pageSize = 15,
        string $sortBy = 'updated_at',
        string $sortOrder = 'desc',
    ): array {
        $bizType = $this->normalizeBizType($bizType);
        $page = max(1, $page);
        $pageSize = min(100, max(1, $pageSize));
        $column = self::SORTABLE[$sortBy] ?? 'updated_at';
        $direction = strtolower($sortOrder) === 'asc' ? 'asc' : 'desc';

        $query = WeixinArticle::query()->where('biz_type', $bizType);
        $kw = trim($keyword);
        if ($kw !== '') {
            $like = '%'.$kw.'%';
            $query->where('title', 'like', $like);
        }

        /** @var LengthAwarePaginator<int, WeixinArticle> $paginator */
        $paginator = $query
            ->orderBy($column, $direction)
            ->orderByDesc('id')
            ->paginate($pageSize, ['*'], 'page', $page);

        $items = [];
        foreach ($paginator->items() as $row) {
            $items[] = $this->toPublic($row);
        }

        return [
            'items' => $items,
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function create(array $input): array
    {
        $data = $this->normalizeInput($input);
        if (($data['biz_type'] ?? '') === WeixinArticle::BIZ_MESSAGE) {
            $data['broadcast_status'] = WeixinArticle::BROADCAST_DRAFT;
        }
        $row = WeixinArticle::query()->create($data);

        return $this->toPublic($row->refresh());
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function update(int $id, array $input): array
    {
        $row = WeixinArticle::query()->find($id);
        if ($row === null) {
            throw ValidationException::withMessages([
                'id' => ["\u{6587}\u{7ae0}\u{4e0d}\u{5b58}\u{5728}"],
            ]);
        }

        $bizType = (string) $row->biz_type;
        if (array_key_exists('biz_type', $input) || array_key_exists('bizType', $input)) {
            $incoming = $this->normalizeBizType((string) ($input['biz_type'] ?? $input['bizType'] ?? ''));
            if ($incoming !== $bizType) {
                throw ValidationException::withMessages([
                    'biz_type' => ["\u{4e0d}\u{5141}\u{8bb8}\u{4fee}\u{6539}\u{4e1a}\u{52a1}\u{7c7b}\u{578b}"],
                ]);
            }
        }

        $row->fill($this->normalizeInput($input + ['biz_type' => $bizType], partial: true));
        if ($bizType === WeixinArticle::BIZ_MESSAGE
            && (string) ($row->broadcast_status ?? '') === WeixinArticle::BROADCAST_FAILED) {
            $row->broadcast_status = WeixinArticle::BROADCAST_DRAFT;
            $row->broadcast_error = null;
        }
        $row->save();

        return $this->toPublic($row->refresh());
    }

    /**
     * @throws ValidationException
     */
    public function delete(int $id, ?string $expectedBizType = null): void
    {
        $row = WeixinArticle::query()->find($id);
        if ($row === null) {
            throw ValidationException::withMessages([
                'id' => ["\u{6587}\u{7ae0}\u{4e0d}\u{5b58}\u{5728}"],
            ]);
        }

        if ($expectedBizType !== null && (string) $row->biz_type !== $this->normalizeBizType($expectedBizType)) {
            throw ValidationException::withMessages([
                'id' => ["\u{6587}\u{7ae0}\u{4e0d}\u{5b58}\u{5728}"],
            ]);
        }

        $row->delete();
    }

    /**
     * Broadcast a message article to all Official Account followers.
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException
     * @throws RuntimeException
     */
    public function broadcastToAll(int $companyId, int $id): array
    {
        $row = WeixinArticle::query()->find($id);
        if ($row === null || (string) $row->biz_type !== WeixinArticle::BIZ_MESSAGE) {
            throw ValidationException::withMessages([
                'id' => ["\u{6d88}\u{606f}\u{4e0d}\u{5b58}\u{5728}"],
            ]);
        }

        $status = (string) ($row->broadcast_status ?? WeixinArticle::BROADCAST_DRAFT);
        if ($status === WeixinArticle::BROADCAST_PROCESSING) {
            throw ValidationException::withMessages([
                'broadcast' => ["\u{7fa4}\u{53d1}\u{8fdb}\u{884c}\u{4e2d}\u{ff0c}\u{8bf7}\u{52ff}\u{91cd}\u{590d}\u{63d0}\u{4ea4}"],
            ]);
        }
        if ($status === WeixinArticle::BROADCAST_SUCCESS) {
            throw ValidationException::withMessages([
                'broadcast' => ["\u{8be5}\u{6d88}\u{606f}\u{5df2}\u{7fa4}\u{53d1}\u{6210}\u{529f}\u{ff0c}\u{8bf7}\u{52ff}\u{91cd}\u{590d}\u{53d1}\u{9001}"],
            ]);
        }

        $capability = $this->capability->get($companyId, false);
        if ($capability['can_broadcast'] === false) {
            throw ValidationException::withMessages([
                'broadcast' => [(string) $capability['tip']],
            ]);
        }

        $imageUrl = trim((string) ($row->image_url ?? ''));
        if ($imageUrl === '' || ! preg_match('#^https?://#i', $imageUrl)) {
            throw ValidationException::withMessages([
                'image_url' => ["\u{8bf7}\u{5148}\u{4e0a}\u{4f20}\u{5c01}\u{9762}\u{56fe}\uff08\u{516c}\u{7f51} http(s) URL\uff09"],
            ]);
        }

        $title = trim((string) $row->title);
        $description = trim((string) ($row->description ?? ''));
        $linkUrl = trim((string) ($row->link_url ?? ''));
        $contentHtml = trim((string) ($row->content ?? ''));
        if ($contentHtml === '') {
            $contentHtml = '<p>'.e($description !== '' ? $description : $title).'</p>';
            if ($linkUrl !== '') {
                $contentHtml .= '<p><a href="'.e($linkUrl).'">'.e($linkUrl).'</a></p>';
            }
        }

        $row->broadcast_status = WeixinArticle::BROADCAST_PROCESSING;
        $row->broadcast_error = null;
        $row->save();

        $tempFile = null;
        try {
            $tempFile = $this->downloadCoverToTemp($imageUrl);
            $mediaId = $this->buildMpNewsMediaId(
                $companyId,
                $tempFile['path'],
                $tempFile['filename'],
                $title,
                $description,
                $linkUrl,
                $contentHtml,
            );

            $result = $this->wechat->massSendAll($companyId, [
                'filter' => ['is_to_all' => true],
                'mpnews' => ['media_id' => $mediaId],
                'msgtype' => 'mpnews',
                'send_ignore_reprint' => 0,
            ]);

            $this->capability->rememberFlags($companyId, ['mass_send_allowed' => true]);

            $row->broadcast_status = WeixinArticle::BROADCAST_SUCCESS;
            $row->broadcast_msg_id = isset($result['msg_id']) ? (string) $result['msg_id'] : null;
            $row->broadcast_error = null;
            $row->broadcast_at = Carbon::now();
            $row->save();

            WeixinOpsLogger::info('weixin.broadcast.success', $companyId, [
                'article_id' => $id,
                'msg_id' => $row->broadcast_msg_id,
            ]);

            return $this->toPublic($row->refresh());
        } catch (ValidationException $e) {
            $raw = (string) (collect($e->errors())->flatten()->first() ?? 'broadcast failed');
            $this->capability->rememberFromError($companyId, $raw);
            $friendly = $this->capability->humanize($raw);
            $row->broadcast_status = WeixinArticle::BROADCAST_FAILED;
            $row->broadcast_error = mb_substr($friendly, 0, 512);
            $row->save();
            WeixinOpsLogger::warning('weixin.broadcast.failed', $companyId, [
                'article_id' => $id,
                'error' => $raw,
            ]);
            throw ValidationException::withMessages([
                'wechat' => [$friendly],
            ]);
        } catch (\Throwable $e) {
            $this->capability->rememberFromError($companyId, $e->getMessage());
            $friendly = $this->capability->humanize($e->getMessage());
            $row->broadcast_status = WeixinArticle::BROADCAST_FAILED;
            $row->broadcast_error = mb_substr($friendly, 0, 512);
            $row->save();
            WeixinOpsLogger::error('weixin.broadcast.failed', $companyId, [
                'article_id' => $id,
                'error' => $e->getMessage(),
            ]);
            throw ValidationException::withMessages([
                'wechat' => [$friendly],
            ]);
        } finally {
            if (is_array($tempFile) && isset($tempFile['path']) && is_file($tempFile['path'])) {
                @unlink($tempFile['path']);
            }
        }
    }

    /**
     * Prefer uploadnews; fall back to draft/add when uploadnews is unauthorized (48001).
     *
     * @throws ValidationException
     */
    private function buildMpNewsMediaId(
        int $companyId,
        string $absolutePath,
        string $filename,
        string $title,
        string $description,
        string $linkUrl,
        string $contentHtml,
    ): string {
        $digest = mb_substr($description !== '' ? $description : $title, 0, 120);
        $articleTitle = mb_substr($title, 0, 64);

        try {
            $thumbMediaId = $this->wechat->uploadTemporaryMedia($companyId, 'image', $absolutePath, $filename);
            $news = $this->wechat->uploadNews($companyId, [[
                'thumb_media_id' => $thumbMediaId,
                'author' => '',
                'title' => $articleTitle,
                'content_source_url' => $linkUrl,
                'content' => $contentHtml,
                'digest' => $digest,
                'show_cover_pic' => 1,
            ]]);
            $this->capability->rememberFlags($companyId, ['uploadnews_allowed' => true]);
            $mediaId = trim((string) ($news['media_id'] ?? ''));
            if ($mediaId === '') {
                throw ValidationException::withMessages([
                    'wechat' => ["\u{4e0a}\u{4f20}\u{56fe}\u{6587}\u{7d20}\u{6750}\u{5931}\u{8d25}\u{ff1a}\u{672a}\u{8fd4}\u{56de} media_id"],
                ]);
            }

            return $mediaId;
        } catch (ValidationException $e) {
            $msg = (string) (collect($e->errors())->flatten()->first() ?? '');
            if (! $this->capability->isUnauthorizedError($msg)) {
                throw $e;
            }
            $this->capability->rememberFlags($companyId, ['uploadnews_allowed' => false]);
        }

        $thumbMediaId = $this->wechat->uploadPermanentImage($companyId, $absolutePath, $filename);
        $draft = $this->wechat->draftAdd($companyId, [[
            'title' => $articleTitle,
            'author' => '',
            'digest' => $digest,
            'content' => $contentHtml,
            'content_source_url' => $linkUrl,
            'thumb_media_id' => $thumbMediaId,
            'need_open_comment' => 0,
            'only_fans_can_comment' => 0,
        ]]);
        $this->capability->rememberFlags($companyId, ['draft_api_allowed' => true]);
        $mediaId = trim((string) ($draft['media_id'] ?? ''));
        if ($mediaId === '') {
            throw ValidationException::withMessages([
                'wechat' => ["\u{521b}\u{5efa}\u{8349}\u{7a3f}\u{7bb1}\u{56fe}\u{6587}\u{5931}\u{8d25}\u{ff1a}\u{672a}\u{8fd4}\u{56de} media_id"],
            ]);
        }

        return $mediaId;
    }

    /**
     * @return array{path: string, filename: string}
     *
     * @throws ValidationException
     */
    private function downloadCoverToTemp(string $imageUrl): array
    {
        $timeout = max(30, (int) config('weixin.http_timeout', 10));
        $response = Http::timeout($timeout)->withHeaders([
            'User-Agent' => 'WeixinArticleBroadcast/1.0',
        ])->get($imageUrl);

        if (! $response->successful()) {
            throw ValidationException::withMessages([
                'image_url' => ["\u{4e0b}\u{8f7d}\u{5c01}\u{9762}\u{56fe}\u{5931}\u{8d25}\u{ff08}HTTP ".$response->status()."\uff09"],
            ]);
        }

        $bytes = $response->body();
        if ($bytes === '' || strlen($bytes) < 32) {
            throw ValidationException::withMessages([
                'image_url' => ["\u{5c01}\u{9762}\u{56fe}\u{5185}\u{5bb9}\u{65e0}\u{6548}"],
            ]);
        }

        // Temporary image media typically allows up to ~1MB; keep a soft guard.
        if (strlen($bytes) > 1024 * 1024) {
            throw ValidationException::withMessages([
                'image_url' => ["\u{5c01}\u{9762}\u{56fe}\u{9700}\u{5c0f}\u{4e8e} 1MB\uff0c\u{8bf7}\u{538b}\u{7f29}\u{540e}\u{91cd}\u{65b0}\u{4e0a}\u{4f20}"],
            ]);
        }

        $ext = 'jpg';
        $contentType = strtolower((string) $response->header('Content-Type'));
        if (str_contains($contentType, 'png')) {
            $ext = 'png';
        } elseif (str_contains($contentType, 'gif')) {
            $ext = 'gif';
        } elseif (str_contains($contentType, 'webp')) {
            $ext = 'jpg';
        } elseif (preg_match('/\.(png|gif|jpe?g)(\?|$)/i', $imageUrl, $m)) {
            $ext = strtolower($m[1]) === 'jpeg' ? 'jpg' : strtolower($m[1]);
        }

        $filename = 'cover_'.uniqid('', true).'.'.$ext;
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.$filename;
        if (file_put_contents($path, $bytes) === false) {
            throw ValidationException::withMessages([
                'image_url' => ["\u{4fdd}\u{5b58}\u{5c01}\u{9762}\u{56fe}\u{4e34}\u{65f6}\u{6587}\u{4ef6}\u{5931}\u{8d25}"],
            ]);
        }

        return ['path' => $path, 'filename' => $filename];
    }

    /**
     * @throws ValidationException
     */
    private function normalizeBizType(string $bizType): string
    {
        $bizType = strtolower(trim($bizType));
        if (! in_array($bizType, [WeixinArticle::BIZ_MESSAGE, WeixinArticle::BIZ_PUBLISH], true)) {
            throw ValidationException::withMessages([
                'biz_type' => ["\u{4e1a}\u{52a1}\u{7c7b}\u{578b}\u{987b}\u{4e3a} message \u{6216} publish"],
            ]);
        }

        return $bizType;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function normalizeInput(array $input, bool $partial = false): array
    {
        $out = [];

        if (! $partial || array_key_exists('biz_type', $input) || array_key_exists('bizType', $input)) {
            $out['biz_type'] = $this->normalizeBizType((string) ($input['biz_type'] ?? $input['bizType'] ?? ''));
        }

        $bizType = $out['biz_type'] ?? $this->normalizeBizType((string) ($input['biz_type'] ?? $input['bizType'] ?? ''));

        if (! $partial || array_key_exists('title', $input)) {
            $title = trim((string) ($input['title'] ?? ''));
            if ($title === '') {
                throw ValidationException::withMessages([
                    'title' => ["\u{8bf7}\u{8f93}\u{5165}\u{6807}\u{9898}"],
                ]);
            }
            $out['title'] = mb_substr($title, 0, 64);
        }

        if ($bizType === WeixinArticle::BIZ_MESSAGE) {
            if (! $partial || array_key_exists('description', $input)) {
                $description = trim((string) ($input['description'] ?? ''));
                if ($description === '') {
                    throw ValidationException::withMessages([
                        'description' => ["\u{8bf7}\u{8f93}\u{5165}\u{63cf}\u{8ff0}"],
                    ]);
                }
                $out['description'] = mb_substr($description, 0, 255);
            }

            if (! $partial || array_key_exists('link_url', $input) || array_key_exists('linkUrl', $input)) {
                $link = trim((string) ($input['link_url'] ?? $input['linkUrl'] ?? ''));
                if ($link === '') {
                    throw ValidationException::withMessages([
                        'link_url' => ["\u{8bf7}\u{8f93}\u{5165}\u{94fe}\u{63a5}\u{5730}\u{5740}"],
                    ]);
                }
                $out['link_url'] = mb_substr($link, 0, 512);
            }

            if (! $partial || array_key_exists('image_url', $input) || array_key_exists('imageUrl', $input)) {
                $image = trim((string) ($input['image_url'] ?? $input['imageUrl'] ?? ''));
                if (str_starts_with($image, 'blob:')) {
                    $image = '';
                }
                if ($image === '') {
                    throw ValidationException::withMessages([
                        'image_url' => ["\u{8bf7}\u{4e0a}\u{4f20}\u{5c01}\u{9762}\u{56fe}"],
                    ]);
                }
                if (! preg_match('#^https?://#i', $image)) {
                    throw ValidationException::withMessages([
                        'image_url' => ["\u{5c01}\u{9762}\u{56fe}\u{987b}\u{4e3a} http(s) \u{5730}\u{5740}"],
                    ]);
                }
                $out['image_url'] = mb_substr($image, 0, 512);
            } elseif (! $partial) {
                throw ValidationException::withMessages([
                    'image_url' => ["\u{8bf7}\u{4e0a}\u{4f20}\u{5c01}\u{9762}\u{56fe}"],
                ]);
            }
        } else {
            if (array_key_exists('description', $input)) {
                $description = trim((string) ($input['description'] ?? ''));
                $out['description'] = $description === '' ? null : mb_substr($description, 0, 255);
            } elseif (! $partial) {
                $out['description'] = null;
            }

            if (array_key_exists('link_url', $input) || array_key_exists('linkUrl', $input)) {
                $link = trim((string) ($input['link_url'] ?? $input['linkUrl'] ?? ''));
                $out['link_url'] = $link === '' ? null : mb_substr($link, 0, 512);
            } elseif (! $partial) {
                $out['link_url'] = null;
            }

            if (! $partial || array_key_exists('content', $input)) {
                $content = \App\Support\RichHtmlSanitizer::clean((string) ($input['content'] ?? '')); // jdy2-xa: article content
                if (trim(strip_tags($content)) === '') {
                    throw ValidationException::withMessages([
                        'content' => ["\u{8bf7}\u{8f93}\u{5165}\u{5185}\u{5bb9}"],
                    ]);
                }
                $out['content'] = $content;
            }

            if (array_key_exists('image_url', $input) || array_key_exists('imageUrl', $input)) {
                $image = trim((string) ($input['image_url'] ?? $input['imageUrl'] ?? ''));
                if (str_starts_with($image, 'blob:')) {
                    $image = '';
                }
                $out['image_url'] = $image === '' ? null : mb_substr($image, 0, 512);
            } elseif (! $partial) {
                $out['image_url'] = null;
            }
        }

        if ($bizType === WeixinArticle::BIZ_MESSAGE) {
            if (array_key_exists('content', $input)) {
                $content = \App\Support\RichHtmlSanitizer::clean((string) ($input['content'] ?? '')); // jdy2-xa: article content
                $out['content'] = trim($content) === '' ? null : $content;
            } elseif (! $partial) {
                $out['content'] = null;
            }
        }

        if (array_key_exists('enabled', $input)) {
            $out['enabled'] = filter_var($input['enabled'], FILTER_VALIDATE_BOOLEAN);
        } elseif (! $partial) {
            $out['enabled'] = true;
        }

        if (array_key_exists('sort_no', $input) || array_key_exists('sortNo', $input)) {
            $out['sort_no'] = (int) ($input['sort_no'] ?? $input['sortNo'] ?? 0);
        } elseif (! $partial) {
            $out['sort_no'] = 0;
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function toPublic(WeixinArticle $row): array
    {
        return [
            'id' => (int) $row->id,
            'biz_type' => (string) $row->biz_type,
            'title' => (string) $row->title,
            'description' => $row->description,
            'link_url' => $row->link_url,
            'image_url' => $row->image_url,
            'content' => $row->content,
            'enabled' => (bool) $row->enabled,
            'sort_no' => (int) $row->sort_no,
            'broadcast_status' => $row->broadcast_status ?? (
                (string) $row->biz_type === WeixinArticle::BIZ_MESSAGE ? WeixinArticle::BROADCAST_DRAFT : null
            ),
            'broadcast_msg_id' => $row->broadcast_msg_id,
            'broadcast_error' => $row->broadcast_error,
            'broadcast_at' => optional($row->broadcast_at)?->format('Y-m-d H:i:s'),
            'created_at' => optional($row->created_at)?->format('Y-m-d H:i:s'),
            'updated_at' => optional($row->updated_at)?->format('Y-m-d H:i:s'),
        ];
    }
}
