<?php

namespace App\Http\Controllers\Weixin;

use App\Domain\Weixin\WeixinCallbackService;
use App\Domain\Weixin\WeixinOpsLogger;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * WeChat Official Account server URL callback (public, verified by Token signature).
 */
class WeixinCallbackController extends Controller
{
    public function __construct(
        private readonly WeixinCallbackService $callback,
    ) {}

    /**
     * GET/POST /api/v1/weixin/callback?cid={company_id}
     */
    public function handle(Request $request): JsonResponse|Response
    {
        $cid = (int) $request->query('cid', 0);
        if ($cid <= 0) {
            return response()->json(['message' => "\u{7f3a}\u{5c11}\u{4f01}\u{4e1a} ID"], 422);
        }

        $signature = (string) $request->query('signature', '');
        $timestamp = (string) $request->query('timestamp', '');
        $nonce = (string) $request->query('nonce', '');

        try {
            $this->callback->verifySignature($cid, $signature, $timestamp, $nonce);
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first() ?? 'Invalid signature';
            $status = array_key_exists('cid', $e->errors()) ? 404 : 403;

            return response()->json(['message' => $message, 'errors' => $e->errors()], $status);
        }

        if ($request->isMethod('get') && $request->filled('echostr')) {
            return response((string) $request->query('echostr'), 200)
                ->header('Content-Type', 'text/plain; charset=utf-8');
        }

        if ($request->isMethod('get')) {
            return response('success', 200)
                ->header('Content-Type', 'text/plain; charset=utf-8');
        }

        // Encrypted callbacks are out of scope; acknowledge to stop retries.
        if (strtolower((string) $request->query('encrypt_type', '')) === 'aes') {
            WeixinOpsLogger::info('weixin.callback.encrypted_skipped', $cid);

            return response('success', 200)
                ->header('Content-Type', 'text/plain; charset=utf-8');
        }

        $raw = $request->getContent();
        try {
            $result = $this->callback->persistInboundXml($cid, is_string($raw) ? $raw : '');
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first() ?? 'Invalid request';

            return response()->json(['message' => $message, 'errors' => $e->errors()], 422);
        } catch (\Throwable $e) {
            WeixinOpsLogger::error('weixin.callback.persist_failed', $cid, [
                'error' => $e->getMessage(),
            ]);

            // Still ack WeChat to avoid endless retries on infra glitches.
            return response('success', 200)
                ->header('Content-Type', 'text/plain; charset=utf-8');
        }

        $replyXml = $result['reply_xml'] ?? null;
        if (is_string($replyXml) && $replyXml !== '') {
            return response($replyXml, 200)
                ->header('Content-Type', 'application/xml; charset=utf-8');
        }

        return response('success', 200)
            ->header('Content-Type', 'text/plain; charset=utf-8');
    }
}
