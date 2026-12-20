<?php

namespace App\Modules\Promo\Http\Controllers;

use App\Modules\Promo\Renders\RenderService;
use App\Modules\Promo\Renders\SignedLinks;
use App\Modules\Promo\Storage\PromoStorage;
use App\Modules\Promo\Support\PromoGate;
use App\Modules\Promo\Zhenyin\WebhookVerifier;
use App\Support\Api;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * 不经网关登录的两个公开口（nginx 把 /api/v1/partner-public/promo/ 转到 partner-service，见 product/promo-handoff/PV.md）：
 *   POST /api/v1/partner-public/promo/zhenyin/webhook   帧印回调：验签（X-Zhenyin-Signature）+ 时间窗 + X-Zhenyin-Delivery 去重
 *   GET  /api/v1/partner-public/promo/files/{kind}/{id} 签名下载（签发时已校验归属）
 */
final class PublicPromoController extends Controller
{
    public function webhook(Request $r, RenderService $renders): JsonResponse
    {
        // 开关关着：回 503，帧印会按退避重试（最长约 10 小时），开关打开后还能收到
        if (! PromoGate::enabled()) {
            return Api::fail('FEATURE_DISABLED', '推广视频功能暂未开放', 503);
        }
        $raw = $r->getContent();
        $v = WebhookVerifier::verify((string) $r->headers->get('X-Zhenyin-Signature', ''), $raw);
        if (! $v['ok']) {
            Log::warning('promo.webhook_rejected', ['reason' => $v['reason'], 'ip' => $r->ip()]);

            return Api::fail('BAD_SIGNATURE', '回调签名不对', 401, ['reason' => $v['reason']]);
        }
        $delivery = (string) $r->headers->get('X-Zhenyin-Delivery', '');
        if (! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $delivery)) {
            return Api::fail('BAD_REQUEST', '缺少投递编号', 400);
        }
        $payload = json_decode($raw, true);
        $data = is_array($payload) && is_array($payload['data'] ?? null) ? $payload['data'] : null;
        if ($data === null) {
            return Api::fail('BAD_REQUEST', '回调内容不对', 400);
        }
        $zyId = (string) ($data['id'] ?? '');
        try {
            $fresh = DB::transaction(function () use ($delivery, $zyId, $payload, $data, $renders) {
                $n = DB::table('pv_webhook_events')->insertOrIgnore(['delivery_id' => $delivery, 'zy_render_id' => mb_substr($zyId, 0, 64),
                    'event' => mb_substr((string) ($payload['type'] ?? ''), 0, 32), 'received_at' => now()]);
                if (! $n) {
                    return false;   // 重放 / 重复投递：已处理过
                }
                $renders->onRender($data);

                return true;
            });
        } catch (QueryException $e) {
            report($e);

            return Api::fail('INTERNAL_ERROR', '处理失败，请重试', 500);
        }
        if ($fresh && ($data['status'] ?? '') === 'succeeded') {
            // 响应发出后立即拉回成片；失败由每分钟的 promo:run poll 兜底
            app()->terminating(function () use ($zyId, $renders) {
                $id = DB::table('pv_renders')->where('zy_render_id', $zyId)->where('status', 'fetching')->value('id');
                if ($id) {
                    try {
                        $renders->fetch((int) $id);
                    } catch (\Throwable $e) {
                        Log::info('promo.fetch_after_webhook_failed', ['render_id' => $id, 'error' => $e->getMessage()]);
                    }
                }
            });
        }

        return Api::ok(['duplicate' => ! $fresh]);
    }

    public function file(Request $r, PromoStorage $storage, string $kind, int $id): Response
    {
        PromoGate::assertEnabled();
        $owner = (int) $r->query('o', -1);
        if (! SignedLinks::verify($kind, $id, $owner, (string) $r->query('exp', ''), (string) $r->query('sig', ''))) {
            return Api::fail('LINK_INVALID', '下载链接无效或已过期，请回到页面重新下载', 403);
        }
        if ($kind === 'render') {
            $row = DB::table('pv_renders as r')->join('pv_templates as t', 't.id', '=', 'r.template_id')
                ->where('r.id', $id)->where('r.subject_id', $owner)->first(['r.status', 'r.storage_key', 'r.s', 't.title']);
            if (! $row || $row->status !== 'ready' || ! $row->storage_key || ! $storage->exists($row->storage_key)) {
                return Api::fail('NOT_FOUND', '视频不存在或已过期清理', 404);
            }

            return $storage->respond($row->storage_key, '推广视频-'.$this->safeName((string) $row->title).'-'.$row->s.'.mp4', 'video/mp4');
        }
        if ($owner !== 0) {
            return Api::fail('LINK_INVALID', '下载链接无效', 403);
        }
        $t = DB::table('pv_templates')->where('id', $id)->first();
        $key = $t ? ($kind === 'cover' ? ($t->cover_key ?: $t->preview_key) : $t->preview_key) : null;
        if (! $key || ! $storage->exists($key)) {
            return Api::fail('NOT_FOUND', '文件不存在', 404);
        }
        $ext = strtolower(pathinfo($key, PATHINFO_EXTENSION));
        $mime = ['mp4' => 'video/mp4', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'][$ext] ?? 'application/octet-stream';

        return $storage->respond($key, ($kind === 'cover' ? 'cover-' : 'preview-').$id.'.'.$ext, $mime, true);
    }

    private function safeName(string $s): string
    {
        $s = preg_replace('/[\\\\\/:*?"<>|\x00-\x1f]+/u', '', $s) ?? '';

        return mb_substr($s !== '' ? $s : 'video', 0, 40);
    }
}
