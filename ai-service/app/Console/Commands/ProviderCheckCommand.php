<?php

namespace App\Console\Commands;

use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\DeepSeek\DeepSeekException;
use Illuminate\Console\Command;

/**
 * 切换模型供应商之后跑一下：看配置读对了没、Key 能不能用、模型多久吐第一个字。
 *
 *   php artisan ai:provider-check
 *   php artisan ai:provider-check --reasoner   # 顺带测推理档
 */
class ProviderCheckCommand extends Command
{
    protected $signature = 'ai:provider-check {--reasoner : 同时测一下推理档模型}';

    protected $description = '检查当前 AI 供应商（AI_PROVIDER）的配置与连通性';

    public function handle(DeepSeekClient $client): int
    {
        $config = config('deepseek');
        $key = (string) ($config['api_key'] ?? '');

        $this->line('供应商      : '.$client->providerLabel().' ('.$client->provider().')');
        $this->line('接口地址    : '.$config['base_url'].'/'.trim((string) ($config['api_prefix'] ?? ''), '/'));
        $this->line('日常模型    : '.$client->defaultModel());
        $this->line('推理模型    : '.$client->reasonerModel());
        $this->line('API Key     : '.($key === '' ? '（未配置）' : self::mask($key)));
        $this->line('超时        : 连接 '.$config['connect_timeout'].'s / 读取 '.$config['timeout'].'s / 首字 '.$config['first_token_timeout'].'s');

        if (! $client->isConfigured()) {
            $this->error('API Key 为空，请在 .env 里配置后执行 php artisan optimize:clear 再试。');

            return self::FAILURE;
        }

        $ok = $this->probe($client, false);

        if ($this->option('reasoner')) {
            $ok = $this->probe($client, true) && $ok;
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function probe(DeepSeekClient $client, bool $reasoner): bool
    {
        $label = $reasoner ? '推理档' : '日常档';
        $this->newLine();
        $this->line("— 测试{$label}（流式 + JSON 模式，要求回一个很短的 JSON）");

        $messages = [
            ['role' => 'system', 'content' => '你只输出 JSON。'],
            ['role' => 'user', 'content' => '请输出 {"ok":true,"hello":"你好"}，不要多余内容。'],
        ];

        $started = microtime(true);
        $firstAt = null;

        try {
            $result = $client->stream(
                $messages,
                function () use (&$firstAt, $started): void {
                    $firstAt ??= microtime(true) - $started;
                },
                // 推理档的思考 token 也算在 max_tokens 里，给小了正文会被挤成空
                ['json' => true, 'reasoner' => $reasoner, 'max_tokens' => $reasoner ? 2048 : 64, 'temperature' => 0],
            );
        } catch (DeepSeekException $e) {
            $this->error('失败：'.$e->getMessage());

            if ($e->responseBody) {
                $this->line('  响应：'.mb_substr($e->responseBody, 0, 300));
            }

            return false;
        }

        $total = microtime(true) - $started;
        $json = json_decode($result->content, true);

        $this->info(sprintf(
            '  通了：模型 %s，首字 %.1fs，总耗时 %.1fs，tokens %d',
            $result->model,
            $firstAt ?? $total,
            $total,
            $result->usage->totalTokens,
        ));
        $this->line('  内容：'.mb_substr(trim($result->content), 0, 120));

        if (! is_array($json)) {
            $this->warn('  注意：返回的不是合法 JSON，JSON 模式可能对这个模型不生效。');
        }

        return true;
    }

    private static function mask(string $key): string
    {
        if (mb_strlen($key) <= 8) {
            return str_repeat('*', mb_strlen($key));
        }

        return mb_substr($key, 0, 4).str_repeat('*', 8).mb_substr($key, -4);
    }
}
