<?php

namespace App\Domain\Forms\MessagePush;

use Illuminate\Support\Facades\Http;

/**
 * forms-service → 消息推送引擎：列表 / 表单日期拆作业 / 新数据即时推送。
 * 不改引擎代码，只调现有 Api.* 接口。
 */
class CrontabMessageClient
{
    /**
     * @return list<array<string, mixed>>
     */
    public function listCompanyMessages(int $companyId, string $authorization): array
    {
        $body = $this->post('Api.companymessagelist', [
            'cid' => (string) $companyId,
        ], $authorization);
        if ($body === null) {
            return [];
        }
        if (isset($body[0]) && is_array($body[0])) {
            return array_values(array_filter($body, static fn ($row) => is_array($row)));
        }
        if (isset($body['data']) && is_array($body['data'])) {
            return array_values(array_filter($body['data'], static fn ($row) => is_array($row)));
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    public function acceptFieldEditor(int $companyId, int $taskId, array $record, string $authorization): array
    {
        $payload = array_merge($record, [
            'cid' => (string) $companyId,
            'id' => (string) $taskId,
            'taskid' => (string) $taskId,
        ]);
        $result = $this->request('Api.acceptfieldeditor', $payload, $authorization);
        $body = is_array($result['body'] ?? null) ? $result['body'] : null;
        $httpOk = (bool) ($result['http_ok'] ?? false);
        $engineOk = is_array($body) && (($body['ok'] ?? null) !== false);
        $log = [
            'url' => (string) ($result['url'] ?? ''),
            'http_status' => (int) ($result['status'] ?? 0),
            'http_ok' => $httpOk,
            'company_id' => $companyId,
            'task_id' => $taskId,
            'instance_id' => (string) ($record['instanceid'] ?? ''),
            'datevalue' => (string) ($record['datevalue'] ?? ''),
            'response' => $body ?? $this->clipLogText((string) ($result['raw'] ?? '')),
            'error' => (string) ($result['error'] ?? ''),
        ];
        if ($httpOk && $engineOk) {
            FormMessagePushLog::info('form_message_push.acceptfieldeditor_ok', $log);
        } else {
            FormMessagePushLog::warning('form_message_push.acceptfieldeditor_failed', $log);
        }

        return is_array($body) ? $body : ['ok' => false, 'error' => ($result['error'] ?? '') !== '' ? $result['error'] : 'empty_response'];
    }

    /**
     * @return array<string, mixed>
     */
    public function pushMessage(int $companyId, int $taskId, string $adminId, string $message, string $authorization): array
    {
        return $this->pushSubmission($companyId, $taskId, [$adminId], $message, $authorization);
    }

    /**
     * 同一次提交的接收人共用 event_id，引擎因此落在同一个 batch。
     *
     * @param  list<string>  $adminIds
     * @param  array{event_id?: string, instance_id?: string, trigger?: string, recipient_total?: int}  $context
     * @return array<string, mixed>
     */
    public function pushSubmission(int $companyId, int $taskId, array $adminIds, string $message, string $authorization, array $context = []): array
    {
        $adminIds = array_values(array_unique(array_filter(array_map(
            static fn ($id) => trim((string) $id),
            $adminIds
        ), static fn ($id) => $id !== '')));
        if ($adminIds === []) {
            return ['ok' => false, 'error' => 'recipients_empty', 'recipients' => []];
        }

        // message / content 双写：现网部分版本只认其一；不传则引擎回落任务库原模板（占位符原样入库）
        $payload = [
            'cid' => (string) $companyId,
            'tid' => (string) $taskId,
            'adminid' => implode(',', $adminIds),
            'message' => $message,
            'content' => $message,
        ];
        $eventId = trim((string) ($context['event_id'] ?? ''));
        if ($eventId !== '') {
            $payload['event_id'] = $eventId;
        }
        $instanceId = trim((string) ($context['instance_id'] ?? ''));
        if ($instanceId !== '') {
            $payload['instance_id'] = $instanceId;
        }
        $trigger = trim((string) ($context['trigger'] ?? ''));
        if ($trigger !== '') {
            $payload['trigger'] = $trigger;
        }
        $recipientTotal = (int) ($context['recipient_total'] ?? 0);
        if ($recipientTotal > count($adminIds)) {
            $payload['recipient_total'] = $recipientTotal;
        }

        $result = $this->request('Api.pushmessage', $payload, $authorization);
        $body = is_array($result['body'] ?? null) ? $result['body'] : null;
        $httpOk = (bool) ($result['http_ok'] ?? false);
        $engineOk = is_array($body) && (($body['ok'] ?? null) !== false);
        $out = [
            'ok' => $httpOk && $engineOk,
            'error' => $httpOk && $engineOk ? '' : (string) (($body['error'] ?? '') !== '' ? $body['error'] : ($result['error'] ?? 'empty_response')),
            'http_status' => (int) ($result['status'] ?? 0),
            'batch_id' => is_array($body) ? (string) ($body['batch_id'] ?? '') : '',
            'event_key' => is_array($body) ? (string) ($body['event_key'] ?? '') : '',
            'channel_state' => is_array($body) ? (string) ($body['channel_state'] ?? '') : '',
            'recipients' => (is_array($body) && is_array($body['recipients'] ?? null)) ? $body['recipients'] : [],
        ];
        $log = [
            'company_id' => $companyId,
            'task_id' => $taskId,
            'instance_id' => $instanceId,
            'event_id' => $eventId,
            'admin_ids' => $adminIds,
            'recipient_total' => $recipientTotal > 0 ? $recipientTotal : count($adminIds),
            'ok' => $out['ok'],
            'error' => $out['error'],
            'http_status' => $out['http_status'],
            'batch_id' => $out['batch_id'],
            'event_key' => $out['event_key'],
            'channel_state' => $out['channel_state'],
            'recipients' => $this->recipientLogRows($out['recipients']),
        ];
        if ($out['ok']) {
            FormMessagePushLog::info('form_message_push.pushmessage_ok', $log);
        } else {
            FormMessagePushLog::warning('form_message_push.pushmessage_failed', $log);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function post(string $action, array $payload, string $authorization): ?array
    {
        $result = $this->request($action, $payload, $authorization);

        return is_array($result['body'] ?? null) ? $result['body'] : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{url: string, status: int, http_ok: bool, body: array<string, mixed>|null, raw: string, error: string}
     */
    private function request(string $action, array $payload, string $authorization): array
    {
        $empty = [
            'url' => '',
            'status' => 0,
            'http_ok' => false,
            'body' => null,
            'raw' => '',
            'error' => '',
        ];
        $baseUrl = rtrim((string) config('services.crontab.url', ''), '/');
        if ($baseUrl === '') {
            FormMessagePushLog::warning('form_message_push.crontab_url_empty', [
                'action' => $action,
            ]);

            return array_merge($empty, ['error' => 'crontab_url_empty']);
        }
        $url = $baseUrl.'/'.$action;
        $headers = [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ];
        $auth = trim($authorization);
        if ($auth !== '') {
            $headers['Authorization'] = str_starts_with($auth, 'Bearer ') ? $auth : ('Bearer '.$auth);
        }

        try {
            $response = Http::timeout((int) config('services.crontab.timeout', 20))
                ->acceptJson()
                ->withHeaders($headers)
                ->post($url, $payload);
            $json = $response->json();
            $raw = is_string($response->body()) ? $response->body() : '';
            if (! $response->successful()) {
                FormMessagePushLog::warning('form_message_push.crontab_http_failed', [
                    'action' => $action,
                    'url' => $url,
                    'status' => $response->status(),
                    'body' => $json ?? $this->clipLogText($raw),
                ]);

                return [
                    'url' => $url,
                    'status' => $response->status(),
                    'http_ok' => false,
                    'body' => is_array($json) ? $json : null,
                    'raw' => $this->clipLogText($raw),
                    'error' => 'http_'.$response->status(),
                ];
            }

            return [
                'url' => $url,
                'status' => $response->status(),
                'http_ok' => true,
                'body' => is_array($json) ? $json : null,
                'raw' => is_array($json) ? '' : $this->clipLogText($raw),
                'error' => is_array($json) ? '' : 'non_json_response',
            ];
        } catch (\Throwable $e) {
            FormMessagePushLog::warning('form_message_push.crontab_http_exception', [
                'action' => $action,
                'url' => $url,
                'error' => $e->getMessage(),
            ]);

            return array_merge($empty, [
                'url' => $url,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param  list<mixed>  $recipients
     * @return list<array<string, string>>
     */
    private function recipientLogRows(array $recipients): array
    {
        $rows = [];
        foreach ($recipients as $row) {
            if (! is_array($row)) {
                continue;
            }
            $inbox = is_array($row['inbox'] ?? null) ? $row['inbox'] : [];
            $weixin = is_array($row['weixin'] ?? null) ? $row['weixin'] : [];
            $rows[] = [
                'adminid' => (string) ($row['adminid'] ?? ''),
                'inbox' => (string) ($inbox['status'] ?? ''),
                'inbox_error' => (string) ($inbox['error'] ?? ''),
                'weixin' => (string) ($weixin['status'] ?? ''),
                'weixin_error' => (string) ($weixin['error'] ?? ''),
            ];
        }

        return $rows;
    }

    private function clipLogText(string $text): string
    {
        if (strlen($text) <= 2000) {
            return $text;
        }

        return substr($text, 0, 2000).'...';
    }
}
