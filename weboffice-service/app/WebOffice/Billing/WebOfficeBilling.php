<?php

namespace App\WebOffice\Billing;

use App\Models\WebOfficeFile;
use App\Models\WebOfficeToken;
use App\Support\Billing\BillingClient;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * weboffice-service 和 billing-service 之间的那层（契约 §3 / §7 B 包）。
 *
 *  - 功能开关 f_weboffice：登记文档、签打开用的 token 过中间件；列表、下载、删除不拦。
 *  - 在线文档打开（wps_sessions，FLOW）：每签一次 token 算一次打开——先预留，token 签成提交，没签成释放。
 *  - 同时编辑（wps_concurrency，RATE）：签「可编辑」的 token 时占一个槽位（同一人同一文档只占一个），满了回 billing 原文 409
 *    CONCURRENCY_LIMIT。只读打开不占。槽位 ttl 很短（billing.wps_slot_ttl，默认 10 分钟），靠续期保活：编辑器开着时 WPS
 *    会不断回调本服务（拉权限 / 水印 / 用户、自动保存、事件通知），每次回调（最多每分钟一次）按同一个槽位键再占一次就是续期。
 *    关掉编辑器后不再有回调，槽位最多 10 分钟自己过期，不会像以前那样按 token 有效期（2 小时）一直占着。
 *  - 存储（storage_mb，STOCK）：上传登记前按文件大小查；编辑器保存回来的新版本不拦（拦了会丢用户刚写的内容），
 *    每晚 billing:stock-report 上报全部版本的占用。
 *  - billing 不可用：都是小操作，放行，用量进待补账。
 */
final class WebOfficeBilling
{
    public const FEATURE = 'f_weboffice';

    public function __construct(private readonly BillingClient $billing) {}

    public function client(): BillingClient
    {
        return $this->billing;
    }

    /** 上传登记前查存储。不够抛 BillingDenied（402，原样透传）。 */
    public function assertStorage(int $companyId, int $bytes, int $userId): void
    {
        $this->billing->check($companyId, 'storage_mb', BillingClient::mb($bytes), null, $userId);
    }

    /**
     * 打开一次文档：（可编辑时）占同时编辑槽位 → 预留一次打开 → 签 token → 提交。
     *
     * @param  Closure(): WebOfficeToken  $issue
     */
    public function open(WebOfficeFile $file, int $userId, bool $canEdit, Closure $issue): WebOfficeToken
    {
        $companyId = (int) $file->company_id;
        $slot = self::slotKey((string) $file->file_id, $userId);
        $taken = $canEdit && $this->billing->acquire($companyId, 'wps_concurrency', $slot, self::slotTtl(), $userId);
        try {
            return $this->billing->metered($companyId, 'wps_sessions', 1.0, 'open:'.$file->file_id.':'.$userId.':'.bin2hex(random_bytes(6)), $issue, false, $userId, [
                'ref_type' => 'weboffice_file', 'ref_id' => $file->file_id, 'detail' => ['can_edit' => $canEdit],
            ]);
        } catch (\Throwable $e) {
            if ($taken) {
                $this->billing->releaseSlot($companyId, 'wps_concurrency', $slot, $userId);
            }

            throw $e;
        }
    }

    /**
     * WPS 回调带着可编辑 token 进来：给这个人在这份文档上的编辑槽位续期（同一个槽位键再占一次，billing 只刷新过期时间）。
     * 每个 token 最多每分钟续一次。任何失败（billing 不可用、槽位已过期且被别人占满）只记日志：不能因此打断编辑器的保存。
     */
    public function renewEdit(WebOfficeToken $token): void
    {
        if (! $token->can_edit || ! $this->billing->enabled()) {
            return;
        }
        try {
            if (! Cache::add('wo:slot-renew:'.$token->token, 1, 60)) {
                return;
            }
            $this->billing->acquire((int) $token->company_id, 'wps_concurrency', self::slotKey((string) $token->file_id, (int) $token->user_id), self::slotTtl(), (int) $token->user_id);
        } catch (\Throwable $e) {
            Log::info('weboffice.billing.slot_renew_failed', ['file_id' => $token->file_id, 'user_id' => $token->user_id, 'error' => $e->getMessage()]);
        }
    }

    public static function slotKey(string $fileId, int $userId): string
    {
        return 'wps:'.$fileId.':'.$userId;
    }

    /** 编辑槽位的 ttl（秒）：短，靠回调续期；最长 10 分钟 */
    public static function slotTtl(): int
    {
        return max(60, min(600, (int) config('billing.wps_slot_ttl', 600)));
    }

    /** 每晚上报存量：全部版本的占用（MB）。回报了几家企业。 */
    public function reportStock(): int
    {
        $rows = DB::table('weboffice_versions as v')
            ->join('weboffice_files as f', 'f.file_id', '=', 'v.file_id')
            ->selectRaw('f.company_id AS company_id, SUM(v.size) AS b')->groupBy('f.company_id')->get();
        foreach ($rows as $row) {
            $this->billing->stockReport((int) $row->company_id, 'storage_mb', (int) $row->b / 1048576);
        }

        return count($rows);
    }
}
