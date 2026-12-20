<?php

namespace App\Billing\Cost\Sources;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 读 ai-service 的模型账本 ai_usage_ledger（只读）：每调一次模型一行，有模型、输入 / 命中缓存 / 输出词元。
 * prompt_tokens 里已经包含命中缓存的部分，所以「没命中」= prompt_tokens − cache_hit_tokens。
 */
final class AiLedgerSource
{
    private ?string $error = null;

    public function connection(): ?ConnectionInterface
    {
        try {
            $name = (string) config('cost.ai_connection', 'cost_ai');
            if (config('database.connections.'.$name) === null) {
                // 借默认连接的主机和账号，换库名
                $base = (array) config('database.connections.'.config('database.default'));
                $base['database'] = (string) config('cost.ai_database', 'jdy2_newcube_ai');
                config(['database.connections.'.$name => $base]);
            }

            return DB::connection($name);
        } catch (Throwable $e) {
            $this->error = $e->getMessage();

            return null;
        }
    }

    public function lastError(): ?string
    {
        return $this->error;
    }

    /** @return list<object>|null 读不到回 null（账号没授权、库不在这台机器） */
    public function after(int $lastId, int $limit): ?array
    {
        $db = $this->connection();
        if ($db === null) {
            return null;
        }
        try {
            return $db->table('ai_usage_ledger')->where('id', '>', $lastId)->orderBy('id')->limit($limit)
                ->get(['id', 'company_id', 'user_id', 'scene', 'ref_type', 'ref_id', 'model', 'prompt_tokens', 'completion_tokens', 'cache_hit_tokens', 'points', 'created_at'])
                ->all();
        } catch (Throwable $e) {
            $this->error = mb_substr($e->getMessage(), 0, 300);
            Log::warning('cost.ai_ledger_unreadable', ['error' => $this->error]);

            return null;
        }
    }

    /**
     * 生成会话最终有几张表单（取这个会话所有蓝图里表单最多的一版）。读不到回空数组，调用方按起步价算。
     *
     * @param  list<int>  $sessionIds
     * @return array<int, int>
     */
    public function formsBySession(array $sessionIds): array
    {
        $sessionIds = array_values(array_unique(array_filter(array_map('intval', $sessionIds))));
        if ($sessionIds === []) {
            return [];
        }
        $db = $this->connection();
        if ($db === null) {
            return [];
        }
        try {
            $len = $db->getDriverName() === 'sqlite'
                ? "json_array_length(json_extract(blueprint_json, '$.forms'))"
                : "JSON_LENGTH(JSON_EXTRACT(blueprint_json, '$.forms'))";
            $out = [];
            foreach (array_chunk($sessionIds, 200) as $chunk) {
                foreach ($db->table('ai_gen_blueprints')->whereIn('session_id', $chunk)->groupBy('session_id')
                    ->selectRaw("session_id, MAX($len) as forms")->get() as $r) {
                    $out[(int) $r->session_id] = (int) $r->forms;
                }
            }

            return $out;
        } catch (Throwable $e) {
            Log::info('cost.forms_unreadable', ['error' => mb_substr($e->getMessage(), 0, 200)]);

            return [];
        }
    }

    /**
     * 这些 id 里哪些还在账本里（用来发现被删掉的行）。读不到回 null（这一轮就不删）。
     *
     * @param  list<int>  $ids
     * @return list<int>|null
     */
    public function existingIds(array $ids): ?array
    {
        $db = $this->connection();
        if ($db === null || $ids === []) {
            return $db === null ? null : [];
        }
        try {
            return $db->table('ai_usage_ledger')->whereIn('id', $ids)->pluck('id')->map(fn ($v) => (int) $v)->all();
        } catch (Throwable $e) {
            $this->error = mb_substr($e->getMessage(), 0, 300);

            return null;
        }
    }
}
