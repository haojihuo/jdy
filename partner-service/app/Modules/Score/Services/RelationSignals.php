<?php

namespace App\Modules\Score\Services;

use App\Modules\Score\Support\S;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 关联识别的「企业资料类」信号（K 包补齐，P4 §6.1）：夜间经只读库（central_ro = 企业中心库）读认证资料，算哈希后写 ps_fingerprints。
 *   CREDIT_CODE（强）：统一社会信用代码；
 *   LEGAL_PERSON（强）：法人姓名 + 法人手机号（只有姓名不算，同名太多会误判）；
 *   PHONE（中）：法人手机号、企业联系方式里的 11 位手机号。
 * IP / 设备（弱）由网关每日活跃打点带哈希过来（A 的 /internal/partner/activity 转 Relations::signal）。
 *
 * 只算「伙伴企业 + 它们的客户企业」：Relations::detect 只比较这些对，全量企业没必要。
 * 只存加盐 SHA-256（盐 = PARTNER_SIGNAL_SALT，空则 APP_KEY），不落原文；只读库没配置时什么都不做。
 */
class RelationSignals
{
    public function __construct(private readonly Relations $relations) {}

    /** @return array{companies:int, signals:int, skipped?:string} */
    public function collect(): array
    {
        if (! (bool) config('partner.ro_enabled')) {
            return ['companies' => 0, 'signals' => 0, 'skipped' => 'ro_not_configured'];
        }
        $ids = DB::table('pt_subjects')->whereNotNull('company_id')->pluck('company_id')
            ->merge(DB::table('ps_service_links')->pluck('client_company_id'))
            ->map(fn ($v) => (int) $v)->filter(fn ($v) => $v > 0)->unique()->values()->all();
        $n = 0;
        $day = S::now()->toDateString();
        try {
            $ro = DB::connection('central_ro');
            foreach (array_chunk($ids, 500) as $chunk) {
                $certs = $ro->table('company_cert_profiles')->whereIn('company_id', $chunk)->get(['company_id', 'credit_code', 'legal_representative', 'legal_phone'])->keyBy('company_id');
                $contacts = $ro->table('companies')->whereIn('id', $chunk)->pluck('contact', 'id');
                foreach ($chunk as $cid) {
                    foreach ($this->signalsOf($certs[$cid] ?? null, $contacts[$cid] ?? null) as [$kind, $raw]) {
                        $this->relations->signal($cid, $kind, $this->hash($kind, $raw), $day);
                        $n++;
                    }
                }
            }
        } catch (Throwable $e) {
            report($e);

            return ['companies' => count($ids), 'signals' => $n, 'skipped' => 'ro_error'];
        }

        return ['companies' => count($ids), 'signals' => $n];
    }

    /** @return list<array{0:string,1:string}> [kind, 规范化后的原文] */
    public function signalsOf(?object $cert, mixed $contact): array
    {
        $out = [];
        $phones = [];
        if ($cert !== null) {
            $code = strtoupper(preg_replace('/\s+/u', '', (string) ($cert->credit_code ?? '')));
            if (strlen($code) >= 15) {
                $out[] = ['CREDIT_CODE', $code];
            }
            $phone = self::mobile((string) ($cert->legal_phone ?? ''));
            $name = preg_replace('/\s+/u', '', (string) ($cert->legal_representative ?? ''));
            if ($phone !== null) {
                $phones[$phone] = true;
                if ($name !== '') {
                    $out[] = ['LEGAL_PERSON', $name.'|'.$phone];
                }
            }
        }
        if (is_string($contact) && ($m = self::mobile($contact)) !== null) {
            $phones[$m] = true;
        }
        foreach (array_keys($phones) as $p) {
            $out[] = ['PHONE', (string) $p];
        }

        return $out;
    }

    public function hash(string $kind, string $raw): string
    {
        $salt = (string) config('partner.signal_salt') ?: (string) config('app.key');

        return hash('sha256', $salt.'|'.$kind.'|'.$raw);
    }

    /** 从任意文本里取第一个中国大陆 11 位手机号（去掉 +86 / 空格 / 横线） */
    private static function mobile(string $s): ?string
    {
        $digits = preg_replace('/[\s\-()]/', '', $s);

        return preg_match('/(?:\+?86)?(1[3-9]\d{9})/', (string) $digits, $m) ? $m[1] : null;
    }
}
