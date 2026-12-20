<?php

namespace App\Domain\Guide\Config;

use App\Domain\Guide\Models\GuideCard;
use App\Domain\Guide\Models\GuideCardEvent;
use App\Domain\PlatformContent\ContentAudit;
use App\Domain\PlatformContent\ContentException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** 卡的状态只从这里改：条件更新，谁先改到算谁的；每次变化留一条审计。 */
final class CardStore
{
    private const AUDIT_LEVEL = [1 => 1, 2 => 2, 3 => 3];

    /**
     * 状态和版本都没被别人动过才改得成。改不成返回 false，调用方以库里的最新状态为准。
     *
     * @param  list<string>  $from
     * @param  array<string, mixed>  $set
     * @param  array<string, mixed>  $detail
     */
    public function move(GuideCard $card, array $from, string $to, array $set = [], ?Caller $by = null, array $detail = []): bool
    {
        if (in_array($to, GuideCard::FINAL, true)) {
            $set += ['open_key' => null];
        }
        foreach (['result'] as $json) {
            if (isset($set[$json])) {
                $set[$json] = json_encode($set[$json], JSON_UNESCAPED_UNICODE);
            }
        }
        try {
            $ok = DB::transaction(function () use ($card, $from, $to, $set, $by, $detail): bool {
                $n = GuideCard::query()->whereKey($card->id)->where('version', $card->version)->whereIn('status', $from)->toBase()
                    ->update($set + ['status' => $to, 'version' => $card->version + 1, 'updated_at' => now()]);
                if ($n !== 1) {
                    return false;
                }
                $this->log($card, $to, $by, $detail + array_intersect_key($set, ['error' => 1, 'review_note' => 1, 'review_ref' => 1]));
                if ($to === 'done') {
                    // 下一步从现在开始计有效期，不会因为等审核而过期
                    GuideCard::query()->where('turn_id', $card->turn_id)->where('step', $card->step + 1)->where('status', 'pending')->toBase()
                        ->update(['expires_at' => now()->addMinutes(self::ttl()), 'updated_at' => now()]);
                }

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            throw new ContentException(409, 'CARD_BUSY', '这一项还有另一个改动正在执行或等审核，等它结束再操作');
        }
        $card->refresh();
        if ($ok && $by !== null) {
            ContentAudit::record($by->request, 'ai.guide.config.'.$to, ['target_type' => 'ai_guide_card', 'target_id' => (string) $card->id, 'target_name' => mb_substr((string) $card->view['title'], 0, 100),
                'reason' => mb_substr($card->reason, 0, 200), 'level' => self::AUDIT_LEVEL[$card->level] ?? 3, 'diff' => ['before' => $card->before, 'after' => $card->after]]);
        }

        return $ok;
    }

    /** @param array<string, mixed> $detail */
    public function log(GuideCard $card, string $event, ?Caller $by, array $detail = []): void
    {
        GuideCardEvent::query()->create(['card_id' => $card->id, 'session_id' => $card->session_id, 'user_id' => $by?->userId, 'staff_id' => $by?->verifiedStaffId, 'user_name' => $by?->name, 'event' => $event, 'detail' => $detail ?: null]);
    }

    public static function ttl(): int
    {
        return max(5, (int) config('guide.config.card_ttl_minutes', 30));
    }
}
