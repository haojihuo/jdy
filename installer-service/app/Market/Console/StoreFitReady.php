<?php

namespace App\Market\Console;

use App\Market\Support\ServiceHttp;
use Illuminate\Console\Command;

/**
 * 打开免费版「单据生成」之前的检查：docgen 的「自建规则」拦截必须已经上线，否则免费版能随便新建规则。
 * 拿一家免费版企业真问一次；通过才给出放行码，billing:store-fit apply 没有它就拒绝执行。只读，不改任何数据。
 * 多台机器时每台各跑一次（各台只问自己配置的 docgen）。
 */
final class StoreFitReady extends Command
{
    protected $signature = 'installer:store-fit-ready {--company= : 一家免费版企业的编号}';

    protected $description = '检查生成规则和数据流的数量限制已上线，给出打开免费版额度的放行码';

    public function handle(): int
    {
        $cid = (int) $this->option('company');
        $token = (string) config('installer_market.billing.token');
        if ($cid <= 0 || $token === '') {
            $this->error('要用 --company 指定一家免费版企业，并且已接上计费');

            return self::FAILURE;
        }
        try {
            $rule = $this->probe('docgen', '/api/v1/internal/market/docgen/usage', $cid);
            $flow = $this->probe('datafactory', '/api/v1/internal/market/datafactory/usage', $cid);
        } catch (\Throwable $e) {
            $this->error('拒绝：数量接口不在线，相关版本没发全（'.mb_substr($e->getMessage(), 0, 120).'）');

            return self::FAILURE;
        }
        if (! is_numeric($rule['used'] ?? null) || ! is_numeric($flow['used'] ?? null) || ($rule['reason'] ?? null) !== 'PLAN' || ($rule['can_create'] ?? null) !== false) {
            $this->error('拒绝：docgen 没有拦住这家企业自建规则。可能是 docgen 版本没发，或这家不是免费版');

            return self::FAILURE;
        }
        if (! array_key_exists('external_sources', $flow) || $flow['external_sources'] !== 0) {
            $this->error('拒绝：数据工厂没有拦外部数据源。可能是 datafactory 版本没发、计费迁移没跑，或这家不是免费版');

            return self::FAILURE;
        }
        $this->info('通过：免费版自建规则、外部数据源都按套餐关着，数量接口正常');
        $this->line('READY='.substr(hash_hmac('sha256', 'store-fit:'.intdiv(time(), 1800), $token), 0, 24));

        return self::SUCCESS;
    }

    /** @return array<string, mixed> */
    private function probe(string $svc, string $path, int $cid): array
    {
        return (array) ServiceHttp::send($svc, 'GET', ServiceHttp::url($svc, $path), ServiceHttp::marketHeaders($svc, $cid));
    }
}
