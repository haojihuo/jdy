<?php

namespace App\Bridge;

use App\Models\BridgeTicket;
use Illuminate\Support\Facades\Crypt;

/**
 * 落地页一次性兑换票：Token 不进 URL / 访问日志，ticket 60 秒、只能兑换一次。
 */
final class TicketService
{
    public function __construct(private readonly int $ttl) {}

    public function issue(int $userId, int $companyId, string $plainToken, ?string $staffId, ?string $ip): string
    {
        $ticket = bin2hex(random_bytes(32));
        BridgeTicket::query()->create([
            'ticket' => $ticket,
            'user_id' => $userId,
            'company_id' => $companyId,
            'token_plain_enc' => Crypt::encryptString($plainToken),
            'yh_staff_id' => $staffId !== null ? mb_substr($staffId, 0, 64) : null,
            'client_ip' => $ip !== null ? substr($ip, 0, 45) : null,
            'expires_at' => now()->addSeconds(max(10, $this->ttl)),
        ]);

        return $ticket;
    }

    /**
     * 兑换：原子地把 used_at 置上，只有置成功的那一次拿得到 token；之后清掉密文。
     *
     * @return array{token: string, user_id: int, company_id: int}
     *
     * @throws BridgeException
     */
    public function redeem(string $ticket): array
    {
        $ticket = trim($ticket);
        if ($ticket === '' || strlen($ticket) > 96) {
            throw new BridgeException('TICKET_INVALID', '兑换票无效', 410);
        }
        $claimed = BridgeTicket::query()
            ->where('ticket', $ticket)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->update(['used_at' => now()]);
        if ($claimed !== 1) {
            throw new BridgeException('TICKET_INVALID', '兑换票已使用或已过期，请回到普惠智巡重新进入', 410);
        }
        /** @var BridgeTicket $row */
        $row = BridgeTicket::query()->where('ticket', $ticket)->firstOrFail();
        $token = $row->token_plain_enc !== null ? Crypt::decryptString($row->token_plain_enc) : '';
        $row->token_plain_enc = null;
        $row->save();
        if ($token === '') {
            throw new BridgeException('TICKET_INVALID', '兑换票已失效', 410);
        }

        return ['token' => $token, 'user_id' => (int) $row->user_id, 'company_id' => (int) $row->company_id];
    }
}
