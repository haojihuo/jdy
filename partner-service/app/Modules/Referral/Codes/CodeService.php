<?php

namespace App\Modules\Referral\Codes;

use App\Modules\Referral\Contracts\ReferralLinks;
use App\Modules\Referral\Support\Ref;
use App\Support\PartnerException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * 邀请码（pr_codes）：
 *   - 每个有效主体一个「当前码」，第一次用到时惰性生成（(subject_id, current_key) 唯一，并发只会成功一个）；
 *   - 换码：旧码 RETIRED（不再签发新票据；已签发的票据在有效期内照常有效），立即生成新码；
 *   - 主体退出 / 拉黑 / 冻结 / 不在有效期 → 当前码 SUSPENDED（不签发）；恢复有效后再次用到时自动启用（拉黑永不恢复）。
 */
class CodeService implements ReferralLinks
{
    public function current(int $subjectId): ?object
    {
        return DB::table('pr_codes')->where('subject_id', $subjectId)->where('current_key', 1)->first();
    }

    public function byCode(string $code): ?object
    {
        $c = Ref::normCode($code);

        return $c === null ? null : DB::table('pr_codes')->where('code', $c)->first();
    }

    public function activeCode(int $subjectId): ?string
    {
        if ($subjectId <= 0) {
            return null;
        }
        if (! SubjectGate::valid($subjectId)) {
            $this->suspend($subjectId, SubjectGate::blacklisted($subjectId) ? 'blacklisted' : 'subject_invalid');

            return null;
        }
        $cur = $this->current($subjectId);
        if ($cur !== null) {
            if ($cur->status !== 'ACTIVE') {
                DB::table('pr_codes')->where('id', $cur->id)->where('status', 'SUSPENDED')
                    ->update(['status' => 'ACTIVE', 'disabled_reason' => null, 'disabled_at' => null, 'updated_at' => now()]);
            }

            return (string) $cur->code;
        }

        return $this->create($subjectId, null);
    }

    public function url(int $subjectId, ?string $s = null): ?string
    {
        $base = $this->publicBase();
        $code = $this->activeCode($subjectId);
        if ($base === null || $code === null) {
            return null;
        }
        $s = Ref::normS($s);

        return $base.'/r/'.$code.($s !== null ? '?s='.$s : '');
    }

    /** https://<REFERRAL_PUBLIC_BASE>，没配返回 null */
    public function publicBase(): ?string
    {
        $b = rtrim(trim((string) config('referral.public_base', '')), '/');
        if ($b === '') {
            return null;
        }

        return preg_match('#^https?://#i', $b) ? $b : 'https://'.$b;
    }

    /** 换码：旧码 RETIRED，生成新码。主体无效时不能换（PARTNER_INACTIVE） */
    public function rotate(int $subjectId, int $by): string
    {
        if (! SubjectGate::valid($subjectId)) {
            throw new PartnerException('REFERRAL_PARTNER_INACTIVE', '当前不是有效会员（已退出 / 冻结 / 不在有效期），不能换码', 409);
        }

        return DB::transaction(function () use ($subjectId, $by) {
            DB::table('pr_codes')->where('subject_id', $subjectId)->where('current_key', 1)->lockForUpdate()->first();
            DB::table('pr_codes')->where('subject_id', $subjectId)->where('current_key', 1)
                ->update(['status' => 'RETIRED', 'current_key' => null, 'disabled_reason' => 'rotated', 'disabled_at' => now(), 'updated_at' => now()]);

            return $this->create($subjectId, $by);
        });
    }

    /** 主体失效：当前码停用（只改 ACTIVE 的，幂等） */
    public function suspend(int $subjectId, string $reason): int
    {
        return DB::table('pr_codes')->where('subject_id', $subjectId)->where('current_key', 1)->where('status', 'ACTIVE')
            ->update(['status' => 'SUSPENDED', 'disabled_reason' => mb_substr($reason, 0, 32), 'disabled_at' => now(), 'updated_at' => now()]);
    }

    /** 能不能用这个码签发新票据：码是当前码且 ACTIVE、主体仍有效 */
    public function issuable(object $code): bool
    {
        if ($code->status !== 'ACTIVE' || (int) ($code->current_key ?? 0) !== 1) {
            return false;
        }
        if (! SubjectGate::valid((int) $code->subject_id)) {
            $this->suspend((int) $code->subject_id, SubjectGate::blacklisted((int) $code->subject_id) ? 'blacklisted' : 'subject_invalid');

            return false;
        }

        return true;
    }

    private function create(int $subjectId, ?int $by): string
    {
        for ($i = 0; $i < 8; $i++) {
            $code = self::randomCode();
            try {
                DB::table('pr_codes')->insert([
                    'subject_id' => $subjectId, 'code' => $code, 'status' => 'ACTIVE', 'current_key' => 1,
                    'created_by' => $by, 'created_at' => now(), 'updated_at' => now(),
                ]);

                return $code;
            } catch (QueryException $e) {
                // 两种冲突：码撞了（重抽）；别的请求已经给这个主体生成了当前码（直接用它）
                $cur = $this->current($subjectId);
                if ($cur !== null) {
                    return (string) $cur->code;
                }
            }
        }
        throw new PartnerException('REFERRAL_CODE_FAILED', '邀请码生成失败，请稍后再试', 503);
    }

    public static function randomCode(): string
    {
        $out = '';
        $max = strlen(Ref::ALPHABET) - 1;
        for ($i = 0; $i < Ref::CODE_LEN; $i++) {
            $out .= Ref::ALPHABET[random_int(0, $max)];
        }

        return $out;
    }
}
