<?php

namespace App\Domain\Forms\MessagePush;

use Illuminate\Support\Facades\Http;

/** 表单字段删除后，委托 crontab 停用同表单中实际引用了这些字段的任务。 */
class InvalidFormPushTaskStopper
{
    /** @param array<int, array<string, mixed>> $oldFields
     * @param  array<int, array<string, mixed>>  $newFields
     * @return list<string>
     */
    public function removedFieldKeys(array $oldFields, array $newFields): array
    {
        $keys = static function (array $fields): array {
            $result = [];
            foreach ($fields as $field) {
                if (! is_array($field)) {
                    continue;
                }
                $identifiers = [];
                foreach (['id', 'code'] as $name) {
                    $key = trim((string) ($field[$name] ?? ''));
                    if ($key !== '') {
                        $identifiers[] = $key;
                    }
                }
                // 老表单可能只有 name；展示 label 变化不能算字段删除。
                if ($identifiers === []) {
                    $name = trim((string) ($field['name'] ?? ''));
                    if ($name !== '') {
                        $identifiers[] = $name;
                    }
                }
                foreach ($identifiers as $key) {
                    $result[$key] = true;
                }
            }

            return $result;
        };

        return array_keys(array_diff_key($keys($oldFields), $keys($newFields)));
    }

    /** @param array<int, array<string, mixed>> $oldFields
     * @param  array<int, array<string, mixed>>  $newFields
     */
    public function hasRemovedFields(array $oldFields, array $newFields): bool
    {
        return $this->removedFieldKeys($oldFields, $newFields) !== [];
    }

    /** @param list<string> $removedFieldKeys
     * @return array{stopped: int, failed_task_ids: list<int>, warning: string}
     */
    public function stop(int $companyId, int $systemId, int $columnId, array $removedFieldKeys, string $authorization): array
    {
        $result = ['stopped' => 0, 'failed_task_ids' => [], 'warning' => ''];
        $keys = array_values(array_unique(array_filter(array_map(
            static fn ($key) => trim((string) $key), $removedFieldKeys
        ))));
        if ($keys === []) {
            // 新接口以空字段列表表示整表删除；字段保存绝不能误传空列表。
            return $result;
        }

        $baseUrl = rtrim((string) config('services.crontab.url', ''), '/');
        if ($companyId <= 0 || $systemId <= 0 || $columnId <= 0 || $baseUrl === '' || trim($authorization) === '') {
            $result['warning'] = '字段已删除，但缺少关联任务停用所需的配置或授权，请检查推送任务';

            return $result;
        }

        try {
            $response = Http::connectTimeout(2)->timeout(5)->withToken($this->token($authorization))->acceptJson()
                ->post($baseUrl.'/Api.disablecompanyformtasks', [
                    'cid' => $companyId,
                    'systemId' => $systemId,
                    'columnId' => $columnId,
                    'deletedFieldKeys' => $keys,
                ]);
            $body = $response->json();
            if (! $response->successful() || ! is_array($body) || ($body['ok'] ?? null) !== true
                || ! isset($body['disabled']) || ! is_numeric($body['disabled'])) {
                throw new \RuntimeException('invalid stop response (HTTP '.$response->status().')');
            }
            $result['stopped'] = max(0, (int) $body['disabled']);
        } catch (\Throwable $e) {
            FormMessagePushLog::warning('form_message_push.invalid_field_task_stop_failed', [
                'company_id' => $companyId,
                'system_id' => $systemId,
                'column_id' => $columnId,
                'field_keys' => $keys,
                'error' => $e->getMessage(),
            ]);
            $result['warning'] = '字段已删除，但关联推送任务停用未确认，请检查任务状态';
        }

        return $result;
    }

    private function token(string $authorization): string
    {
        return preg_replace('/^Bearer\s+/i', '', trim($authorization)) ?? trim($authorization);
    }
}
