<?php

namespace App\Market\Support;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * 系统关闭与删除（契约 product/60 §4）：企业已经把装出来的系统删了（有留底），卸载时系统里的表单、栏目、打印这些不用再逐个撤，
 * 不然每一条都会因为「找不到」或「留底里还有数据」进残留队列。系统以外的（数据流、消息、单据规则…）照常撤。
 * 查不到名单时原样返回，和以前一样逐条撤。
 */
final class GoneSystems
{
    /** @var array{0: int, 1: list<int>}|null 正在撤哪家企业的哪些系统 */
    private static ?array $undo = null;

    /**
     * 卸载、收回和放回填写权限期间，点名这次安装碰过的系统：它们关着也能看、改发布范围（企业服务 SystemLifecycle::designableState 认 X-Jdy2-Undo-Systems）。
     * 返回值要拿在手里，拿着它的函数一结束就失效。升级、安装这些不点名，关着的系统照旧不让改。
     *
     * @param  list<array<string, mixed>>  $entries  补偿记录，或收回填写权限的记录
     */
    public static function undoing(int $company, array $entries): object
    {
        $was = self::$undo;
        self::$undo = [$company, array_values(array_unique(array_filter(array_map(static fn ($e): int => (int) ($e['app'] ?? 0), $entries))))];

        return new class(static function () use ($was): void { self::$undo = $was; })
        {
            public function __construct(private readonly \Closure $end) {}

            public function __destruct()
            {
                ($this->end)();
            }
        };
    }

    /** 点名时一起带上安装服务专用的撤销口令（企业服务要核）；不点名就不带 */
    public static function undoToken(int $company): ?string
    {
        return self::undoHeader($company) !== null ? ((string) config('installer.services.undo_token', '') ?: null) : null;
    }

    public static function undoHeader(int $company): ?string
    {
        return self::$undo !== null && self::$undo[0] === $company && self::$undo[1] !== [] ? implode(',', self::$undo[1]) : null;
    }

    /**
     * @param  list<array<string, mixed>>  $journal
     * @return list<array<string, mixed>>
     */
    public static function trim(int $company, array $journal): array
    {
        $gone = self::of($company);

        return $gone === [] ? $journal : array_values(array_filter($journal, static fn ($e): bool => isset($e['adapter']) || ! in_array((int) ($e['app'] ?? 0), $gone, true)));
    }

    /** @return list<int> */
    private static function of(int $company): array
    {
        $token = (string) config('installer.services.internal_service_token', '');
        try {
            $r = Http::timeout(8)->connectTimeout(2)->acceptJson()->withHeaders(array_filter([
                'X-Company-Id' => (string) $company, 'X-Internal-Service-Token' => $token !== '' ? $token : null, 'X-Service-Name' => 'installer-service',
            ]))->get(config('installer.services.company').'/api/v1/internal/jdy2/system-apps/states');

            return $r->successful() ? array_values(array_map('intval', (array) $r->json('gone'))) : [];
        } catch (Throwable) {
            return [];
        }
    }
}
