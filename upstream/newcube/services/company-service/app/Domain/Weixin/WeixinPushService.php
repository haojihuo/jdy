<?php

namespace App\Domain\Weixin;

use App\Jobs\SendWeixinPushJob;
use App\Models\Tenant\WeixinInboundMessage;
use App\Models\Tenant\WeixinPush;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * WeChat OA outbound push tasks + recipient directory from inbound openids.
 */
class WeixinPushService
{
    private const SORTABLE = [
        'title' => 'title',
        'push_mode' => 'push_mode',
        'status' => 'status',
        'updated_at' => 'updated_at',
        'created_at' => 'created_at',
        'sent_at' => 'sent_at',
    ];

    public function __construct(
        private readonly WeixinOfficialAccountClient $wechat,
        private readonly WeixinConfigService $weixinConfig,
    ) {}

    /**
     * Distinct OA followers for push recipient picker.
     *
     * @return list<array<string, mixed>>
     */
    public function listRecipients(int $limit = 200, string $keyword = ''): array
    {
        return app(WeixinFollowerService::class)->listForPush($limit, $keyword);
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int}
     */
    public function list(string $keyword = '', int $page = 1, int $pageSize = 15, string $sortBy = 'updated_at', string $sortOrder = 'desc'): array
    {
        $page = max(1, $page);
        $pageSize = min(100, max(1, $pageSize));
        $column = self::SORTABLE[$sortBy] ?? 'updated_at';
        $direction = strtolower($sortOrder) === 'asc' ? 'asc' : 'desc';

        $query = WeixinPush::query();
        $kw = trim($keyword);
        if ($kw !== '') {
            $query->where('title', 'like', '%'.$kw.'%');
        }

        /** @var LengthAwarePaginator<int, WeixinPush> $paginator */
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
     * Create push record and dispatch delivery job.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function createAndDispatch(int $companyId, array $input): array
    {
        $data = $this->normalizeInput($input);
        $data['status'] = WeixinPush::STATUS_PENDING;
        $data['success_count'] = 0;
        $data['fail_count'] = 0;
        $data['result_detail'] = null;
        $data['error_message'] = null;
        $data['sent_at'] = null;

        $row = WeixinPush::query()->create($data);
        SendWeixinPushJob::dispatch($companyId, (int) $row->id);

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
        $row = WeixinPush::query()->find($id);
        if ($row === null) {
            throw ValidationException::withMessages([
                'id' => ["\u{63a8}\u{9001}\u{8bb0}\u{5f55}\u{4e0d}\u{5b58}\u{5728}"],
            ]);
        }

        $row->fill($this->normalizeInput($input, partial: true));
        $row->save();

        return $this->toPublic($row->refresh());
    }

    /**
     * @throws ValidationException
     */
    public function delete(int $id): void
    {
        $row = WeixinPush::query()->find($id);
        if ($row === null) {
            throw ValidationException::withMessages([
                'id' => ["\u{63a8}\u{9001}\u{8bb0}\u{5f55}\u{4e0d}\u{5b58}\u{5728}"],
            ]);
        }
        $row->delete();
    }

    /**
     * Re-queue a push (e.g. after failure).
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function dispatchAgain(int $companyId, int $id): array
    {
        $row = WeixinPush::query()->find($id);
        if ($row === null) {
            throw ValidationException::withMessages([
                'id' => ["\u{63a8}\u{9001}\u{8bb0}\u{5f55}\u{4e0d}\u{5b58}\u{5728}"],
            ]);
        }

        if ((string) $row->status === WeixinPush::STATUS_PROCESSING) {
            throw ValidationException::withMessages([
                'status' => ["\u{63a8}\u{9001}\u{6b63}\u{5728}\u{8fdb}\u{884c}\u{4e2d}"],
            ]);
        }

        $row->status = WeixinPush::STATUS_PENDING;
        $row->success_count = 0;
        $row->fail_count = 0;
        $row->result_detail = null;
        $row->error_message = null;
        $row->sent_at = null;
        $row->save();

        SendWeixinPushJob::dispatch($companyId, (int) $row->id);

        return $this->toPublic($row->refresh());
    }

    /**
     * Actually call WeChat APIs for each target openid.
     */
    public function executePush(int $companyId, int $pushId): void
    {
        $row = WeixinPush::query()->find($pushId);
        if ($row === null) {
            return;
        }

        $row->status = WeixinPush::STATUS_PROCESSING;
        $row->save();

        /** @var list<string> $openids */
        $openids = array_values(array_filter(array_map(
            static fn ($v) => trim((string) $v),
            is_array($row->target_openids) ? $row->target_openids : [],
        )));

        if ($openids === []) {
            $row->status = WeixinPush::STATUS_FAILED;
            $row->error_message = "\u{65e0}\u{63a8}\u{9001}\u{7528}\u{6237}";
            $row->sent_at = Carbon::now();
            $row->save();

            return;
        }

        $success = 0;
        $fail = 0;
        $details = [];
        $followerMap = app(WeixinFollowerService::class)->mapByOpenids($openids);
        $memberNames = app(WeixinMemberBindService::class)->mapMemberNamesByOpenids($openids);

        foreach ($openids as $openid) {
            $follower = $followerMap[$openid] ?? null;
            $display = WeixinFollowerService::displayName(
                $follower?->nickname,
                $follower?->remark_name,
                $openid,
                $memberNames[$openid] ?? null
            );

            try {
                $this->sendOne($companyId, $row, $openid);
                $success++;
                $details[] = [
                    'openid' => $openid,
                    'display_name' => $display,
                    'ok' => true,
                ];
            } catch (ValidationException $e) {
                $fail++;
                $msg = collect($e->errors())->flatten()->first() ?? 'failed';
                $details[] = [
                    'openid' => $openid,
                    'display_name' => $display,
                    'ok' => false,
                    'error' => $this->humanizeSendError((string) $msg),
                ];
                WeixinOpsLogger::warning('weixin.push.send_one_failed', $companyId, [
                    'push_id' => $pushId,
                    'openid' => $openid,
                    'error' => (string) $msg,
                ]);
            } catch (RuntimeException $e) {
                $fail++;
                $details[] = [
                    'openid' => $openid,
                    'display_name' => $display,
                    'ok' => false,
                    'error' => $this->humanizeSendError($e->getMessage()),
                ];
                WeixinOpsLogger::warning('weixin.push.send_one_failed', $companyId, [
                    'push_id' => $pushId,
                    'openid' => $openid,
                    'error' => $e->getMessage(),
                ]);
            } catch (\Throwable $e) {
                $fail++;
                $details[] = [
                    'openid' => $openid,
                    'display_name' => $display,
                    'ok' => false,
                    'error' => $this->humanizeSendError($e->getMessage()),
                ];
                WeixinOpsLogger::warning('weixin.push.send_one_failed', $companyId, [
                    'push_id' => $pushId,
                    'openid' => $openid,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $row->success_count = $success;
        $row->fail_count = $fail;
        $row->result_detail = $details;
        $row->sent_at = Carbon::now();

        if ($fail === 0) {
            $row->status = WeixinPush::STATUS_SUCCESS;
            $row->error_message = null;
        } elseif ($success === 0) {
            $row->status = WeixinPush::STATUS_FAILED;
            $row->error_message = "\u{5168}\u{90e8}\u{63a8}\u{9001}\u{5931}\u{8d25}";
        } else {
            $row->status = WeixinPush::STATUS_PARTIAL;
            $row->error_message = "\u{90e8}\u{5206}\u{63a8}\u{9001}\u{5931}\u{8d25}";
        }

        $row->save();
    }

    public function markJobFailed(int $pushId, string $message): void
    {
        $row = WeixinPush::query()->find($pushId);
        if ($row === null) {
            return;
        }
        if ((string) $row->status === WeixinPush::STATUS_SUCCESS) {
            return;
        }
        $row->status = WeixinPush::STATUS_FAILED;
        $row->error_message = mb_substr($message, 0, 500);
        $row->sent_at = Carbon::now();
        $row->save();
    }

    /**
     * @throws ValidationException
     * @throws RuntimeException
     */
    private function sendOne(int $companyId, WeixinPush $row, string $openid): void
    {
        $mode = (string) $row->push_mode;
        $title = trim((string) $row->title);
        $content = trim((string) $row->content);
        $linkUrl = trim((string) ($row->link_url ?? ''));
        $imageUrl = trim((string) ($row->image_url ?? ''));

        if ($mode === WeixinPush::MODE_TEMPLATE) {
            $credentials = $this->weixinConfig->credentialsForCompany($companyId);
            $templateId = trim((string) ($credentials['msg_template_id'] ?? ''));
            if ($templateId === '') {
                throw ValidationException::withMessages([
                    'msg_template_id' => [
                        '未配置消息模板 ID：请先在「微信配置」中填写模板消息 ID（如订单完成通知），再使用模板推送。',
                    ],
                ]);
            }

            $body = [
                'touser' => $openid,
                'template_id' => $templateId,
                'data' => [
                    'first' => ['value' => $title],
                    'keyword1' => ['value' => mb_substr($content, 0, 40)],
                    'keyword2' => ['value' => Carbon::now()->format('Y-m-d H:i')],
                    'remark' => ['value' => mb_substr($content, 0, 100)],
                ],
            ];
            if ($linkUrl !== '') {
                $body['url'] = $linkUrl;
            }
            $this->wechat->sendTemplateMessage($companyId, $body);

            return;
        }

        // customer_service
        if ($title !== '' && ($linkUrl !== '' || $imageUrl !== '')) {
            $body = [
                'touser' => $openid,
                'msgtype' => 'news',
                'news' => [
                    'articles' => [[
                        'title' => $title,
                        'description' => $content !== '' ? $content : $title,
                        'url' => $linkUrl !== '' ? $linkUrl : 'https://mp.weixin.qq.com/',
                        'picurl' => $imageUrl,
                    ]],
                ],
            ];
            $this->wechat->sendCustomMessage($companyId, $body);

            return;
        }

        $text = $content;
        if ($title !== '') {
            $text = $title.($content !== '' ? "\n".$content : '');
        }
        if ($linkUrl !== '') {
            $text = ($text !== '' ? $text."\n" : '').$linkUrl;
        }
        if ($text === '') {
            throw ValidationException::withMessages([
                'content' => ["\u{6d88}\u{606f}\u{5185}\u{5bb9}\u{4e3a}\u{7a7a}"],
            ]);
        }

        $this->wechat->sendCustomMessage($companyId, [
            'touser' => $openid,
            'msgtype' => 'text',
            'text' => ['content' => $text],
        ]);
    }

    private function humanizeSendError(string $message): string
    {
        $message = trim($message);
        if ($message === '') {
            return '推送失败';
        }

        if (str_contains($message, '消息模板 ID') || str_contains($message, 'msg_template_id')) {
            return '未配置消息模板 ID：请先在「微信配置」中填写模板消息 ID（如订单完成通知），再使用模板推送。';
        }

        if (preg_match('/errcode\s*=\s*(\d+)/i', $message, $matches) === 1) {
            $code = (int) $matches[1];

            return match ($code) {
                40037 => '模板 ID 无效：请核对微信公众平台的模板消息 ID 是否与「微信配置」一致。',
                43004 => '用户未关注公众号，无法接收消息。',
                40003, 40013 => 'openid 无效或不属于当前公众号。',
                45015 => '超出客服消息 48 小时互动窗口，请改用模板消息，或等用户再次互动后再推。',
                45047 => '客服接口下行条数超过上限，请稍后再试。',
                40125, 40001 => '公众号凭证异常：请检查 AppID / AppSecret，或稍后重试。',
                48001 => '公众号未获得该接口权限，请在微信公众平台开通对应能力。',
                default => mb_substr($message, 0, 500),
            };
        }

        return mb_substr($message, 0, 500);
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

        if (! $partial || array_key_exists('push_mode', $input) || array_key_exists('pushMode', $input)) {
            $mode = strtolower(trim((string) ($input['push_mode'] ?? $input['pushMode'] ?? '')));
            if (! in_array($mode, [WeixinPush::MODE_CUSTOMER_SERVICE, WeixinPush::MODE_TEMPLATE], true)) {
                throw ValidationException::withMessages([
                    'push_mode' => ["\u{8bf7}\u{9009}\u{62e9}\u{63a8}\u{9001}\u{6a21}\u{5f0f}"],
                ]);
            }
            $out['push_mode'] = $mode;
        }

        if (! $partial || array_key_exists('title', $input)) {
            $title = trim((string) ($input['title'] ?? ''));
            if ($title === '') {
                throw ValidationException::withMessages([
                    'title' => ["\u{8bf7}\u{8f93}\u{5165}\u{6807}\u{9898}"],
                ]);
            }
            $out['title'] = mb_substr($title, 0, 64);
        }

        if (! $partial || array_key_exists('content', $input)) {
            $content = trim((string) ($input['content'] ?? ''));
            if ($content === '') {
                throw ValidationException::withMessages([
                    'content' => ["\u{8bf7}\u{8f93}\u{5165}\u{6d88}\u{606f}\u{5185}\u{5bb9}"],
                ]);
            }
            $out['content'] = mb_substr($content, 0, 2000);
        }

        if (! $partial
            || array_key_exists('target_openids', $input)
            || array_key_exists('targetOpenids', $input)
            || array_key_exists('target_user_ids', $input)
            || array_key_exists('targetUserIds', $input)
        ) {
            $raw = $input['target_openids']
                ?? $input['targetOpenids']
                ?? $input['target_user_ids']
                ?? $input['targetUserIds']
                ?? [];
            if (! is_array($raw)) {
                $raw = [];
            }
            $openids = [];
            foreach ($raw as $item) {
                $oid = trim((string) $item);
                if ($oid !== '') {
                    $openids[$oid] = $oid;
                }
            }
            $openids = array_values($openids);
            if ($openids === []) {
                throw ValidationException::withMessages([
                    'target_openids' => ["\u{8bf7}\u{9009}\u{62e9}\u{63a8}\u{9001}\u{7528}\u{6237}"],
                ]);
            }
            $out['target_openids'] = $openids;
        }

        if (array_key_exists('link_url', $input) || array_key_exists('linkUrl', $input)) {
            $link = trim((string) ($input['link_url'] ?? $input['linkUrl'] ?? ''));
            $out['link_url'] = $link === '' ? null : mb_substr($link, 0, 512);
        } elseif (! $partial) {
            $out['link_url'] = null;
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

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function toPublic(WeixinPush $row): array
    {
        $openids = is_array($row->target_openids) ? array_values($row->target_openids) : [];

        return [
            'id' => (int) $row->id,
            'push_mode' => (string) $row->push_mode,
            'title' => (string) $row->title,
            'link_url' => $row->link_url,
            'image_url' => $row->image_url,
            'content' => (string) $row->content,
            'target_openids' => $openids,
            'status' => (string) $row->status,
            'success_count' => (int) $row->success_count,
            'fail_count' => (int) $row->fail_count,
            'result_detail' => $row->result_detail,
            'error_message' => $row->error_message,
            'sent_at' => optional($row->sent_at)?->format('Y-m-d H:i:s'),
            'created_at' => optional($row->created_at)?->format('Y-m-d H:i:s'),
            'updated_at' => optional($row->updated_at)?->format('Y-m-d H:i:s'),
        ];
    }
}
