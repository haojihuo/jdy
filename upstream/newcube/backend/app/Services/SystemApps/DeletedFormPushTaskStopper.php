<?php

namespace App\Services\SystemApps;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** 删除表单后委托 crontab 停用同租户、同系统、同栏目的企业推送任务。 */
class DeletedFormPushTaskStopper
{
    /** @param list<int> $deletedColumnIds
     * @return array{stopped: int, failed_task_ids: list<int>, failed_column_ids: list<int>, warning: string}
     */
    public function stop(int $companyId, int $systemId, array $deletedColumnIds, string $bearerToken): array
    {
        $result = ['stopped' => 0, 'failed_task_ids' => [], 'failed_column_ids' => [], 'warning' => ''];
        $columnIds = array_values(array_unique(array_filter(array_map('intval', $deletedColumnIds), static fn ($id) => $id > 0)));
        $baseUrl = rtrim((string) config('atomic.crontab_url'), '/');
        if ($companyId <= 0 || $systemId <= 0 || $columnIds === [] || trim($bearerToken) === '' || $baseUrl === '') {
            $result['warning'] = '表单已删除，但缺少任务停用所需的租户或授权信息，请检查关联推送任务';

            return $result;
        }

        // 级联删除可能涉及多个表单；每个栏目一次回调，由 crontab 自行筛选关联任务。
        foreach (array_chunk($columnIds, 20) as $chunk) {
            try {
                $responses = Http::pool(function (Pool $pool) use ($chunk, $baseUrl, $companyId, $systemId, $bearerToken): void {
                    foreach ($chunk as $columnId) {
                        $pool->as((string) $columnId)->connectTimeout(2)->timeout(5)
                            ->withToken($bearerToken)->acceptJson()->post(
                                $baseUrl.'/Api.disablecompanyformtasks',
                                [
                                    'cid' => $companyId,
                                    'systemId' => $systemId,
                                    'columnId' => $columnId,
                                    'formDeleted' => true,
                                ]
                            );
                    }
                });
            } catch (\Throwable $e) {
                // 并发池中可能有部分请求已执行，失败的栏目交由人工核验；不要猜任务 ID。
                $result['failed_column_ids'] = array_merge($result['failed_column_ids'], $chunk);
                Log::warning('system_column.delete_push_task_stop_batch_failed', [
                    'company_id' => $companyId, 'column_ids' => $chunk, 'error' => $e->getMessage(),
                ]);

                continue;
            }
            foreach ($chunk as $columnId) {
                $response = $responses[(string) $columnId] ?? null;
                $body = $response instanceof Response ? $response->json() : null;
                if ($response instanceof Response && $response->successful() && is_array($body)
                    && ($body['ok'] ?? null) === true && isset($body['disabled']) && is_numeric($body['disabled'])) {
                    $result['stopped'] += max(0, (int) $body['disabled']);

                    continue;
                }
                $result['failed_column_ids'][] = $columnId;
                Log::warning('system_column.delete_push_task_stop_failed', [
                    'company_id' => $companyId,
                    'system_id' => $systemId,
                    'column_id' => $columnId,
                    'http_status' => $response instanceof Response ? $response->status() : null,
                ]);
            }
        }

        if ($result['failed_column_ids'] !== []) {
            $result['warning'] = '表单已删除，但部分栏目的关联推送任务停用未确认，请检查任务状态';
        }

        return $result;
    }
}
