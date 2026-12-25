<?php

namespace App\Billing\TryRun;

use App\Billing\Partner\SandboxService;
use App\Billing\SubscriptionService;
use App\Billing\Support\BillingException;
use App\Billing\Upstream\UpstreamClient;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * AI 换角色试用的试用间：登记成沙箱版，拆掉后收回（契约 product/88 §10.1）。
 *
 * 企业号是普通自增号，和真客户连着排，不能靠号段认。所以每次都现问 company-service 的登记表：这家是不是沙箱、
 * 现在什么状态、是不是这个委托号的那一间。问不到就不做。套餐写死沙箱版，付款企业写死它自己，用量不会记到客户头上。
 *
 * 同一间按「企业号 + 委托号」认：建失败重建过的，委托号相同、企业号不同，旧的作废了新的才能登。
 */
class TryRunSandboxes
{
    public const VOID = 'VOID';

    public function __construct(private readonly SandboxService $sandbox, private readonly SubscriptionService $subscriptions, private readonly UpstreamClient $upstream) {}

    /** 这家是不是已经收回的试用间。查不到按「不是」：不能因为查询出错丢了真客户的数 */
    public static function isVoid(int $companyId): bool
    {
        try {
            return DB::table('subscriptions')->where('company_id', $companyId)->where('status', self::VOID)->exists();
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array{0: array<string, mixed>, 1: bool} 登记内容；这次是不是新登的 */
    public function register(int $sid, int $delegationId): array
    {
        $this->inRange($delegationId);

        return $this->locked($delegationId, function () use ($sid, $delegationId): array {
            $up = $this->ask($sid, $delegationId);
            if (($up['status'] ?? '') !== 'ready' || ! empty($up['destroyed_at'])) {
                throw BillingException::conflict('TRYRUN_SANDBOX_NOT_READY', '试用间不在可用状态，不能登记', ['status' => $up['status'] ?? null]);
            }
            $row = $this->row($sid);
            if ($row !== null) {
                $this->same($row, $delegationId);
                if ($row->status !== 'ACTIVE') {
                    throw BillingException::conflict('TRYRUN_SANDBOX_VOID', '这个试用间已经收回，不能再登记');
                }

                return [$this->present($sid), false];
            }
            if (DB::table('sandbox_companies')->where('delegation_id', (string) $delegationId)->where('status', 'ACTIVE')->exists()) {
                throw BillingException::conflict('TRYRUN_SANDBOX_CONFLICT', '这个委托号还有一间没收回，先收回再登记');
            }
            $this->write($sid, $delegationId, $up);

            // 刚才问的时候还好好的，写进去这会儿可能已经开始拆了：再问一次，不对就当场作废
            $still = false;
            try {
                $now = $this->ask($sid, $delegationId);
                $still = ($now['status'] ?? '') === 'ready' && empty($now['destroyed_at']);
            } finally {
                if (! $still) {
                    $this->mark($sid);
                }
            }
            if (! $still) {
                throw BillingException::conflict('TRYRUN_SANDBOX_NOT_READY', '登记时试用间已经开始拆除，登记已作废');
            }

            return [$this->present($sid), true];
        });
    }

    /**
     * 收回：登记作废、订阅标 VOID 并保留、清掉这一间的存量上报值。可以重复调。历史成本不动。
     * 订阅行要留着：删了以后再有人查，会按免费版重新开一份。
     *
     * @return array{0: array<string, mixed>, 1: bool} 登记内容；这次有没有改动
     */
    public function void(int $sid, int $delegationId): array
    {
        $this->inRange($delegationId);

        return $this->locked($delegationId, function () use ($sid, $delegationId): array {
            $row = $this->row($sid);
            if ($row === null) {
                // 没登上就要拆的：别的服务可能已经查过它的额度、自动开了免费版。确认是试用间，补一条再作废
                $this->write($sid, $delegationId, $this->ask($sid, $delegationId));
            } else {
                $this->same($row, $delegationId);
            }

            $changed = $this->mark($sid);

            return [$this->present($sid), $changed];
        });
    }

    private function mark(int $sid): bool
    {
        return DB::transaction(function () use ($sid): bool {
            $n = DB::table('stock_report_values')->where('company_id', $sid)->delete();
            $n += DB::table('sandbox_companies')->where('sandbox_company_id', $sid)->where('status', '<>', 'DELETED')
                ->update(['status' => 'DELETED', 'deleted_at' => now(), 'updated_at' => now()]);
            // 只改沙箱版的；版本代码保持 SANDBOX，到期释放、客户列表都是按它排除的
            $n += DB::table('subscriptions')->where('company_id', $sid)->where('edition_code', 'SANDBOX')->where('status', '<>', self::VOID)
                ->update(['status' => self::VOID, 'updated_at' => now()]);

            return $n > 0;
        });
    }

    /** @param array<string, mixed> $up company-service 的登记 */
    private function write(int $sid, int $delegationId, array $up): void
    {
        $this->sandbox->put(['sandbox_company_id' => $sid, 'origin_company_id' => (int) ($up['origin_company_id'] ?? 0), 'payer_company_id' => $sid, 'delegation_id' => (string) $delegationId], 0);
    }

    /** @return array<string, mixed> 确认过是「这个委托号的这一间」 */
    private function ask(int $sid, int $delegationId): array
    {
        try {
            $up = $this->upstream->sandboxByCompany($sid);
        } catch (Throwable $e) {
            throw new BillingException('TRYRUN_SANDBOX_UNKNOWN', '企业服务没有回答，现在不能确认是不是试用间', 503, ['error' => class_basename($e)]);
        }
        if ($up === null || (int) ($up['company_id'] ?? 0) !== $sid || (int) ($up['delegation_id'] ?? 0) !== $delegationId) {
            throw BillingException::conflict('TRYRUN_NOT_THIS_SANDBOX', '这家企业不是这次试用的试用间');
        }

        return $up;
    }

    private function same(object $row, int $delegationId): void
    {
        if ((string) $row->delegation_id !== (string) $delegationId) {
            throw BillingException::conflict('TRYRUN_NOT_THIS_SANDBOX', '这家企业登记的不是这个委托号');
        }
    }

    private function inRange(int $delegationId): void
    {
        if ($delegationId < (int) config('billing_tryrun.delegation_min') || $delegationId > (int) config('billing_tryrun.delegation_max')) {
            throw BillingException::invalid('TRYRUN_DELEGATION_OUT_OF_RANGE', '委托号不在试用专用段');
        }
    }

    private function row(int $sid): ?object
    {
        return DB::table('sandbox_companies')->where('sandbox_company_id', $sid)->first();
    }

    /** @return array<string, mixed> */
    private function present(int $sid): array
    {
        $sub = $this->subscriptions->find($sid);

        return $this->sandbox->present($this->row($sid)) + ['edition' => $sub?->edition_code, 'subscription_status' => $sub?->status];
    }

    private function locked(int $delegationId, callable $do): array
    {
        try {
            return Cache::lock('billing:tryrun-sandbox:'.$delegationId, 60)->block(20, $do);
        } catch (LockTimeoutException) {
            throw BillingException::conflict('TRYRUN_SANDBOX_BUSY', '这个试用间正在登记或收回，请稍后再试');
        }
    }
}
