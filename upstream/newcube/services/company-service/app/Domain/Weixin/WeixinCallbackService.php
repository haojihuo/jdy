<?php

namespace App\Domain\Weixin;

use App\Models\Company;
use App\Models\Tenant\WeixinInboundMessage;
use App\Services\Tenant\TenantConnectionManager;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * WeChat OA server callback: signature verify + inbound persist + keyword auto-reply.
 */
class WeixinCallbackService
{
    public function __construct(
        private readonly WeixinConfigService $weixinConfig,
        private readonly TenantConnectionManager $tenantConnections,
        private readonly TenantMysqlMigrationService $tenantMigrations,
        private readonly WeixinAutoReplyService $autoReplies,
        private readonly WeixinFollowerService $followers,
    ) {}

    /**
     * @throws ValidationException
     */
    public function verifySignature(int $companyId, string $signature, string $timestamp, string $nonce): void
    {
        $credentials = $this->weixinConfig->credentialsForCompany($companyId);
        if ($credentials === null) {
            throw ValidationException::withMessages([
                'cid' => ["\u{4f01}\u{4e1a}\u{4e0d}\u{5b58}\u{5728}"],
            ]);
        }

        $token = trim((string) ($credentials['token'] ?? ''));
        if ($token === '') {
            throw ValidationException::withMessages([
                'token' => ["\u{5fae}\u{4fe1} Token \u{672a}\u{914d}\u{7f6e}"],
            ]);
        }

        $parts = [$token, $timestamp, $nonce];
        sort($parts, SORT_STRING);
        $expected = sha1(implode('', $parts));

        if (! hash_equals($expected, $signature)) {
            throw ValidationException::withMessages([
                'signature' => ["\u{7b7e}\u{540d}\u{6821}\u{9a8c}\u{5931}\u{8d25}"],
            ]);
        }
    }

    /**
     * Persist inbound XML and optionally build passive reply XML.
     *
     * @return array{stored: bool, id: int|null, reply_xml: string|null}
     *
     * @throws ValidationException
     * @throws \Throwable
     */
    public function persistInboundXml(int $companyId, string $rawXml): array
    {
        $company = $this->weixinConfig->credentialsForCompany($companyId);
        if ($company === null) {
            throw ValidationException::withMessages([
                'cid' => ["\u{4f01}\u{4e1a}\u{4e0d}\u{5b58}\u{5728}"],
            ]);
        }

        $companyRow = Company::query()->find($companyId);
        if ($companyRow === null || ($companyRow->provision_status ?? '') !== 'ready') {
            WeixinOpsLogger::warning('weixin.callback.tenant_not_ready', $companyId, [
                'provision_status' => $companyRow?->provision_status,
            ]);

            return ['stored' => false, 'id' => null, 'reply_xml' => null];
        }

        if ($companyRow->isSuspended()) {
            WeixinOpsLogger::warning('weixin.callback.company_suspended', $companyId);

            return ['stored' => false, 'id' => null, 'reply_xml' => null];
        }

        $this->prepareTenant($companyId);

        $parsed = $this->parseXml($rawXml);
        if ($parsed === null) {
            WeixinOpsLogger::warning('weixin.callback.invalid_xml', $companyId);

            return ['stored' => false, 'id' => null, 'reply_xml' => null];
        }

        $msgId = $this->nullableString($parsed['MsgId'] ?? $parsed['MsgID'] ?? null);
        if ($msgId !== null) {
            $existing = WeixinInboundMessage::query()->where('wechat_msg_id', $msgId)->first();
            if ($existing !== null) {
                // Duplicate delivery: ack without replaying auto-reply.
                return ['stored' => false, 'id' => (int) $existing->id, 'reply_xml' => null];
            }
        }

        $msgType = strtolower($this->nullableString($parsed['MsgType'] ?? null) ?? 'unknown');
        $openid = $this->nullableString($parsed['FromUserName'] ?? null) ?? '';
        $oaAccount = $this->nullableString($parsed['ToUserName'] ?? null) ?? '';
        if ($openid === '') {
            WeixinOpsLogger::warning('weixin.callback.missing_openid', $companyId);

            return ['stored' => false, 'id' => null, 'reply_xml' => null];
        }

        $event = $this->nullableString($parsed['Event'] ?? null);
        $eventKey = $this->nullableString($parsed['EventKey'] ?? null);
        $textContent = $msgType === 'text'
            ? $this->nullableString($parsed['Content'] ?? null)
            : null;
        $content = $this->resolveContent($msgType, $parsed, $eventKey);
        $createTime = isset($parsed['CreateTime']) && is_numeric($parsed['CreateTime'])
            ? Carbon::createFromTimestamp((int) $parsed['CreateTime'])
            : Carbon::now();

        $follower = null;
        try {
            $follower = $this->followers->touchInteraction($companyId, $openid, $event, enrichProfile: true);
        } catch (\Throwable $e) {
            WeixinOpsLogger::warning('weixin.callback.follower_touch_failed', $companyId, [
                'openid' => $openid,
                'error' => $e->getMessage(),
            ]);
        }

        $nickname = $follower?->nickname;
        $avatarUrl = $follower?->avatar_url;

        try {
            $row = WeixinInboundMessage::query()->create([
                'openid' => $openid,
                'nickname' => $nickname,
                'avatar_url' => $avatarUrl,
                'msg_type' => mb_substr($msgType, 0, 32),
                'content' => $content,
                'event_key' => $eventKey !== null ? mb_substr($eventKey, 0, 128) : null,
                'wechat_msg_id' => $msgId !== null ? mb_substr($msgId, 0, 64) : null,
                'raw_payload' => $rawXml,
                'replied' => false,
                'received_at' => $createTime,
            ]);
        } catch (\Throwable $e) {
            // Race on unique wechat_msg_id: treat as already stored.
            if ($msgId !== null) {
                $existing = WeixinInboundMessage::query()->where('wechat_msg_id', $msgId)->first();
                if ($existing !== null) {
                    return ['stored' => false, 'id' => (int) $existing->id, 'reply_xml' => null];
                }
            }
            throw $e;
        }

        $replyXml = null;
        if ($oaAccount !== '') {
            try {
                $rule = $this->autoReplies->matchRule([
                    'msg_type' => $msgType,
                    'content' => $textContent,
                    'event' => $event,
                    'event_key' => $eventKey,
                ]);
                if ($rule !== null) {
                    $replyXml = $this->autoReplies->buildReplyXml($rule, $openid, $oaAccount);
                    if ($replyXml !== null) {
                        $row->replied = true;
                        $row->save();
                    }
                }
            } catch (\Throwable $e) {
                WeixinOpsLogger::warning('weixin.callback.auto_reply_failed', $companyId, [
                    'inbound_id' => $row->id,
                    'openid' => $openid,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return [
            'stored' => true,
            'id' => (int) $row->id,
            'reply_xml' => $replyXml,
        ];
    }

    /**
     * @throws \Throwable
     */
    private function prepareTenant(int $companyId): void
    {
        $this->tenantConnections->configureMysql($companyId);
        $this->tenantMigrations->ensureSchema($companyId);
    }

    /**
     * @return array<string, string>|null
     */
    private function parseXml(string $rawXml): ?array
    {
        $rawXml = trim($rawXml);
        if ($rawXml === '') {
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($rawXml, 'SimpleXMLElement', LIBXML_NOCDATA);
            if ($xml === false) {
                return null;
            }

            $json = json_encode($xml);
            if ($json === false) {
                return null;
            }

            $data = json_decode($json, true);
            if (! is_array($data)) {
                return null;
            }

            $flat = [];
            foreach ($data as $key => $value) {
                if (is_array($value)) {
                    $flat[(string) $key] = '';
                } else {
                    $flat[(string) $key] = (string) $value;
                }
            }

            return $flat;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * @param  array<string, string>  $parsed
     */
    private function resolveContent(string $msgType, array $parsed, ?string $eventKey): ?string
    {
        if ($msgType === 'text') {
            return $this->nullableString($parsed['Content'] ?? null);
        }

        if ($msgType === 'image') {
            $pic = $this->nullableString($parsed['PicUrl'] ?? null);
            $media = $this->nullableString($parsed['MediaId'] ?? null);

            return $pic ?? $media;
        }

        if ($msgType === 'event') {
            $event = $this->nullableString($parsed['Event'] ?? null) ?? 'event';
            if ($eventKey !== null && $eventKey !== '') {
                return $event.':'.$eventKey;
            }

            return $event;
        }

        if ($msgType === 'voice') {
            return $this->nullableString($parsed['Recognition'] ?? $parsed['MediaId'] ?? null);
        }

        if ($msgType === 'location') {
            $label = $this->nullableString($parsed['Label'] ?? null);
            $x = $this->nullableString($parsed['Location_X'] ?? null);
            $y = $this->nullableString($parsed['Location_Y'] ?? null);
            if ($label !== null) {
                return $label;
            }
            if ($x !== null && $y !== null) {
                return $x.','.$y;
            }
        }

        return $this->nullableString($parsed['Content'] ?? null);
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
