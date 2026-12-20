<?php

namespace App\Modules\Promo\Renders;

use App\Modules\Coop\Support\Sensitive;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;

/**
 * 推广设置 pv_partner_settings：对外电话、联系人、服务地区（契约 D6：格式校验 + 敏感词）。
 * 这三项进视频画面，所以比主页资料更严：电话只认手机号 / 座机 / 400、800；联系人和地区只许中文、字母和间隔点。
 */
final class PartnerSettings
{
    public const PHONE_RE = '/^(1[3-9]\d{9}|0\d{2,3}-?\d{7,8}|[48]00-?\d{3}-?\d{4})$/';

    public const NAME_RE = '/^[\p{Han}A-Za-z·\s]{1,10}$/u';

    public function get(int $subjectId): array
    {
        $r = DB::table('pv_partner_settings')->where('subject_id', $subjectId)->first();

        return ['phone' => $r?->phone, 'contact' => $r?->contact, 'city' => $r?->city, 'updated_at' => $r?->updated_at];
    }

    /** @param array<string, mixed> $d */
    public function save(int $subjectId, array $d, int $userId): array
    {
        $phone = trim((string) ($d['phone'] ?? ''));
        $contact = trim(preg_replace('/\s+/u', ' ', (string) ($d['contact'] ?? '')));
        $city = trim(preg_replace('/\s+/u', ' ', (string) ($d['city'] ?? '')));
        $errors = [];
        if ($phone !== '' && ! preg_match(self::PHONE_RE, $phone)) {
            $errors['phone'][] = '电话格式不对：手机号 11 位，座机如 0571-88888888，或 400-xxx-xxxx';
        }
        if ($contact !== '' && ! preg_match(self::NAME_RE, $contact)) {
            $errors['contact'][] = '联系人只能写中文或字母，最多 10 个字';
        }
        if ($city !== '' && ! preg_match(self::NAME_RE, $city)) {
            $errors['city'][] = '服务地区只能写中文或字母，最多 10 个字';
        }
        if ($errors) {
            throw PartnerException::validation($errors, '推广设置格式不对');
        }
        // 敏感词（平台维护的 pd_sensitive_words，与主页资料同一套）；命中抛 422
        Sensitive::assertClean(array_filter(['contact' => $contact, 'city' => $city], static fn ($v) => $v !== ''));

        $now = now();
        $row = ['phone' => $phone !== '' ? $phone : null, 'contact' => $contact !== '' ? $contact : null, 'city' => $city !== '' ? $city : null,
            'updated_by' => $userId, 'updated_at' => $now];
        if (DB::table('pv_partner_settings')->where('subject_id', $subjectId)->exists()) {
            DB::table('pv_partner_settings')->where('subject_id', $subjectId)->update($row);
        } else {
            DB::table('pv_partner_settings')->insert($row + ['subject_id' => $subjectId, 'created_at' => $now]);
        }

        return $this->get($subjectId);
    }
}
