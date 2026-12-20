<?php

namespace App\Jdy2Weixin;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * jdy2 overlay 新增文件（契约 product/31 第 6 节）：第 5 步测试二维码的一次性票据。都在缓存（多机时是共用 Redis），不落本地文件。
 *
 * 两个值，别弄混：
 *  - secret：只出现在二维码的网址里，手机拿着它换企业号、确认结果。缓存里只存它的哈希。
 *  - id（= secret 的哈希）：电脑端轮询用，也就是接口返回的 ticket。它会出现在网址路径和访问日志里，但拿它什么都确认不了。
 */
final class BindTickets
{
    private const PREFIX = 'jdy2:wxbind:ticket:';

    /** 结束后再留一会儿，电脑端来得及读到最后的结果 */
    private const LINGER = 600;

    /** @return array{secret: string, id: string, expires_in: int} */
    public function issue(int $companyId, string $fingerprint): array
    {
        $ttl = (int) config('jdy2_weixin.ticket_ttl', 600);
        $secret = Str::random(48); // 62^48，强随机，够 32 字节
        $id = hash('sha256', $secret);
        Cache::put(self::PREFIX.$id, [
            'company_id' => $companyId, 'fp' => $fingerprint, 'status' => 'waiting', 'until' => time() + $ttl,
        ], $ttl + self::LINGER);

        return ['secret' => $secret, 'id' => $id, 'expires_in' => $ttl];
    }

    /** 手机手里的票据还能不能用。用过、过期、不存在都是 null */
    public function open(string $secret): ?array
    {
        if (preg_match('/^[A-Za-z0-9]{32,128}$/', $secret) !== 1) {
            return null;
        }
        $id = hash('sha256', $secret);
        $row = Cache::get(self::PREFIX.$id);
        if (! is_array($row) || time() >= (int) $row['until'] || ! in_array($row['status'], ['waiting', 'scanned'], true) || Cache::has(self::PREFIX.$id.':used')) {
            return null;
        }

        return $row + ['id' => $id];
    }

    /** 电脑端按 id 查。只给本企业的；别家的、没有的、过期的，回答都一样（expired），不透露存在与否 */
    public function status(string $id, int $companyId): array
    {
        $row = preg_match('/^[0-9a-f]{64}$/', $id) === 1 ? Cache::get(self::PREFIX.$id) : null;
        if (! is_array($row) || (int) $row['company_id'] !== $companyId) {
            return ['status' => 'expired'];
        }
        if (in_array($row['status'], ['waiting', 'scanned'], true) && time() >= (int) $row['until']) {
            return ['status' => 'expired'];
        }

        return $row;
    }

    /** 只有第一个来确认的人拿到 true（add 是原子的，多台机器同时来也只有一个成） */
    public function claim(string $id): bool
    {
        return Cache::add(self::PREFIX.$id.':used', 1, (int) config('jdy2_weixin.ticket_ttl', 600) + self::LINGER);
    }

    /** @param array<string, mixed> $extra */
    public function mark(string $id, string $status, array $extra = []): void
    {
        try {
            Cache::lock(self::PREFIX.$id.':lock', 10)->block(3, function () use ($id, $status, $extra): void {
                $row = Cache::get(self::PREFIX.$id);
                // 已经有最终结果的不再改：手机上重复打开页面，不能把「成功」改回「已扫码」
                if (is_array($row) && in_array($row['status'], ['waiting', 'scanned'], true)) {
                    Cache::put(self::PREFIX.$id, ['status' => $status] + $extra + $row, max(1, (int) $row['until'] - time()) + self::LINGER);
                }
            });
        } catch (LockTimeoutException) {
            // 只影响电脑端的提示，不影响绑定结果
        }
    }
}
