<?php

namespace App\Docgen\Auto;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 自动生成的审计日志（审计 Z-164）。
 *
 * 自动生成没有正在操作的人：读来源单据用的是系统身份（不按某个人的数据范围），请求挂在规则最后修改人名下。
 * 事后要能回答「哪条规则、以谁的身份、读了哪张来源单据、往哪个目标栏目写了哪条记录、结果怎样」，
 * 所以单独记一个日志文件（storage/logs/docgen-audit-*.log，通道 docgen_audit），和普通运行日志分开、留得更久。
 *
 * 只记编号和结局，不记字段值、不记口令。写日志失败不能影响生成本身。
 */
final class AutoAudit
{
    /** @param  array<string, int|string|null>  $context */
    public static function write(string $event, array $context): void
    {
        try {
            Log::channel('docgen_audit')->info('docgen.audit.'.$event, $context);
        } catch (Throwable $e) {
            try {
                Log::warning('docgen.audit.write_failed', ['event' => $event, 'error' => $e->getMessage()]);
            } catch (Throwable) {
                // 连普通日志也写不了：放过，生成照常
            }
        }
    }
}
