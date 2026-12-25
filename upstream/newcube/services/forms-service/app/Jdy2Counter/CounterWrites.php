<?php

namespace App\Jdy2Counter;

use App\Jdy2\FieldBase;
use App\Jdy2\GuardedInstanceWrite;
use App\Services\Tenant\TenantConnectionManager;

/** jdy2 overlay 新增文件：不走表单服务主入口、直接改单子的几处（单据回写、恢复已删、商店批量改值），改之前先来这里，加减一样不能漏。 */
final class CounterWrites
{
    /**
     * @param  array<string, mixed>  $main  刚读到的正文
     * @param  string  $after  改完的状态
     * @param  array<string, mixed>  $root  改完的主表
     * @param  \Closure  $subs  改完的全部明细（没有规则时不会调）
     * @param  array<string, mixed>  $set  正文上要改的键
     * @param  array{table: string, id: int, version?: bool, status?: ?string}  $index
     * @param  \Closure  $settle  更新索引行
     * @param  \Closure|null  $lines  单独改几行明细（不是整张换）
     * @param  \Closure|null  $bump  写内容之前先把版本号加一。占到数以后才加：没占到，单子一点没变，不能让开着这张单的人被误判成「已被修改」
     * @return bool false = 这张单和加减没关系，什么都没写，调用方照原来的做
     */
    public static function run(int $companyId, string $conn, string $db, string $collection, string $id, int $actorId, array $main, string $after, array $root, \Closure $subs,
        array $set, array $index, \Closure $settle, ?\Closure $lines = null, string $reason = 'edit', ?\Closure $bump = null): bool
    {
        $op = CounterOp::forChange($companyId, $conn, $main, $id, $actorId, $after, $root, $subs, $reason);
        if (! $op->active()) {
            return false;
        }
        $dsn = app(TenantConnectionManager::class)->buildMongoDsn();
        $token = $lines === null ? '' : bin2hex(random_bytes(8));
        $op->hold($index + ['version' => false, 'status' => null, 'event' => false]);
        try {
            $bump === null || $bump();
        } catch (\Throwable $e) {
            $op->cancel();
            throw $e;
        }
        if (! GuardedInstanceWrite::write($dsn, $db, $collection, $id, $main, $set + ($lines === null ? [] : FieldBase::rowMark($token)) + $op->marks(), ($lines === null ? [] : FieldBase::rowWhere($main)) + $op->where())) {
            $op->cancel();
            throw CounterRejected::busy();
        }
        if ($lines !== null) {
            $lines();
            FieldBase::linesDone($dsn, $db, $collection, $id, $token);
        }
        $op->settle($settle);

        return true;
    }

    /** 直接写进来的值里去掉由系统加减的数 @param array<string, mixed> $set */
    public static function without(int $companyId, string $conn, int $systemId, int $columnId, array $set): array
    {
        return CounterGuard::of($companyId, $conn, $systemId, $columnId)->update($set, []) ?? [];
    }
}
