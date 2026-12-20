<?php

namespace App\Modules\Coop\Services;

use App\Modules\Coop\Ports\NotifyPort;
use App\Modules\Coop\Ports\PartnerPort;
use App\Modules\Coop\Support\Bus;
use App\Modules\Coop\Support\Clock;
use App\Modules\Coop\Support\CoopException;
use App\Modules\Coop\Support\Sensitive;
use App\Support\RichHtmlSanitizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 伙伴主页（P3 §2）。
 *  - 免审字段（标签、行业、地区、价格、规模、承诺、联系人）直接存 pd_profiles，保存时过机审；
 *  - 要审字段（品牌名、Logo、slogan、简介、资质、案例）按版本存：draft → pending → approved / rejected；
 *    名录永远展示「最新 approved 版本」，审核中不影响线上展示；同时只能有一个 pending。
 */
final class ProfileService
{
    public const BUSINESS_LICENSE = 'business_license';

    /** 简介里能用的标签；属性按 RichHtmlSanitizer 的白名单 */
    private const INTRO_TAGS = ['p', 'br', 'img', 'strong', 'b', 'em', 'i', 'ul', 'ol', 'li', 'h3', 'h4', 'span'];

    public function __construct(private PartnerPort $partners, private DirectoryService $directory)
    {
    }

    public function ensureProfile(int $subjectId): object
    {
        $p = DB::table('pd_profiles')->where('subject_id', $subjectId)->first();
        if (! $p) {
            $s = $this->partners->subject($subjectId);
            DB::table('pd_profiles')->insertOrIgnore(['subject_id' => $subjectId, 'company_id' => $s['company_id'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
            $p = DB::table('pd_profiles')->where('subject_id', $subjectId)->first();
        }

        return $p;
    }

    public function view(int $subjectId): array
    {
        $p = $this->ensureProfile($subjectId);
        $versions = DB::table('pd_profile_versions')->where('subject_id', $subjectId)->orderByDesc('id')->limit(20)->get();
        $live = $p->live_version_id ? DB::table('pd_profile_versions')->find($p->live_version_id) : null;
        $draft = $versions->firstWhere('status', 'draft');
        $pending = $versions->firstWhere('status', 'pending');
        $lastRejected = $versions->firstWhere('status', 'rejected');

        return [
            'free' => $this->freeOut($p),
            'live' => $live ? $this->versionOut($live, true) : null,
            'draft' => $draft ? $this->versionOut($draft, true) : null,
            'pending' => $pending ? $this->versionOut($pending, true) : null,
            'last_rejected' => $lastRejected && (! $live || $lastRejected->id > $live->id) ? $this->versionOut($lastRejected, true) : null,
            'versions' => $versions->map(fn ($v) => ['id' => $v->id, 'status' => $v->status, 'submitted_at' => $v->submitted_at, 'reviewed_at' => $v->reviewed_at,
                'reject_reasons' => Bus::arr($v->reject_reasons_json)])->all(),
            'case_limit' => $this->caseLimit($subjectId),
        ];
    }

    /** @param array<string, mixed> $d */
    public function saveFree(int $subjectId, array $d): array
    {
        $p = $this->ensureProfile($subjectId);
        $errors = [];
        $tags = array_values(array_unique(array_map('strval', (array) ($d['tags'] ?? Bus::arr($p->tags_json)))));
        if (count($tags) < 1 || count($tags) > 10) {
            $errors['tags'][] = '服务能力标签选 1–10 个';
        }
        $this->assertDict('capability_tag', $tags, 'tags', $errors);
        $industries = array_values(array_map('strval', (array) ($d['industries'] ?? Bus::arr($p->industries_json))));
        $this->assertDict('industry', $industries, 'industries', $errors);
        $regions = array_values(array_map('strval', (array) ($d['regions'] ?? Bus::arr($p->regions_json))));
        $price = $d['price_band'] ?? $p->price_band;
        if ($price !== null) {
            $this->assertDict('price_band', [(string) $price], 'price_band', $errors);
        }
        $promise = (array) ($d['promise'] ?? Bus::arr($p->promise_json));
        $promiseHours = isset($promise['response_hours']) ? (int) $promise['response_hours'] : null;
        if ($promiseHours !== null && $promiseHours > (int) \App\Modules\Coop\Support\Cfg::get('sla_hours_default')) {
            $errors['promise.response_hours'][] = '答复承诺不能长于平台规定的答复时限';
        }
        $email = array_key_exists('contact_email', $d) ? trim((string) $d['contact_email']) : $p->contact_email;
        if ($email && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['contact_email'][] = '邮箱格式不对';
        }
        if ($errors) {
            throw CoopException::invalid($errors);
        }
        Sensitive::assertClean(['promise' => implode(' ', array_map('strval', $promise))]);
        $upd = [
            'tags_json' => Bus::json($tags), 'industries_json' => Bus::json($industries), 'regions_json' => Bus::json($regions),
            'remote_ok' => (bool) ($d['remote_ok'] ?? $p->remote_ok), 'price_band' => $price,
            'team_size_band' => $d['team_size_band'] ?? $p->team_size_band,
            'founded_year' => isset($d['founded_year']) ? (int) $d['founded_year'] : $p->founded_year,
            'promise_json' => Bus::json($promise),
            'contact_name' => array_key_exists('contact_name', $d) ? mb_substr((string) $d['contact_name'], 0, 64) : $p->contact_name,
            'contact_mobile' => array_key_exists('contact_mobile', $d) ? mb_substr((string) $d['contact_mobile'], 0, 32) : $p->contact_mobile,
            'contact_email' => $email ?: null,
            'updated_at' => now(),
        ];
        if ($email !== $p->contact_email) {
            // 换了邮箱就要重新验证，没验证不发合作邮件（P3 §4.2）
            $upd['contact_email_verified_at'] = null;
            $upd['email_verify_token'] = null;
        }
        DB::table('pd_profiles')->where('subject_id', $subjectId)->update($upd);
        $this->directory->recompute($subjectId);

        return $this->view($subjectId);
    }

    /** @param array<string, mixed> $d */
    public function saveDraft(int $subjectId, array $d, int $userId): array
    {
        $this->ensureProfile($subjectId);
        $errors = [];
        $slogan = (string) ($d['slogan'] ?? '');
        if (mb_strlen($slogan) > 30) {
            $errors['slogan'][] = 'slogan 不超过 30 字';
        }
        $intro = (string) ($d['intro'] ?? '');
        if (mb_strlen(strip_tags($intro)) > 3000) {
            $errors['intro'][] = '简介不超过 3000 字';
        }
        // 简介只许文字和图片：去掉脚本、链接等标签
        $intro = RichHtmlSanitizer::clean($intro, self::INTRO_TAGS);
        $quals = $this->normQuals((array) ($d['qualifications'] ?? []), $errors);
        $cases = $this->normCases((array) ($d['cases'] ?? []), $errors);
        if (count($cases) > $this->caseLimit($subjectId)) {
            $errors['cases'][] = '案例最多 '.$this->caseLimit($subjectId).' 个';
        }
        if ($errors) {
            throw CoopException::invalid($errors);
        }
        $texts = ['brand_name' => (string) ($d['brand_name'] ?? ''), 'slogan' => $slogan, 'intro' => strip_tags($intro)];
        foreach ($cases as $i => $c) {
            $texts["cases.$i.title"] = $c['title'];
            $texts["cases.$i.summary"] = $c['summary'];
            $texts["cases.$i.client_name"] = (string) $c['client_name'];
        }
        foreach ($quals as $i => $q) {
            $texts["qualifications.$i.name"] = $q['name'];
        }
        Sensitive::assertClean($texts);

        $row = [
            'brand_name' => $texts['brand_name'] !== '' ? mb_substr($texts['brand_name'], 0, 64) : null,
            'logo_file_id' => isset($d['logo_file_id']) ? (string) $d['logo_file_id'] : null,
            'slogan' => $slogan !== '' ? $slogan : null,
            'intro' => $intro,
            'quals_json' => Bus::json($quals),
            'cases_json' => Bus::json($cases),
            'updated_at' => now(),
        ];
        $draft = DB::table('pd_profile_versions')->where('subject_id', $subjectId)->where('status', 'draft')->orderByDesc('id')->first();
        if ($draft) {
            DB::table('pd_profile_versions')->where('id', $draft->id)->update($row);
        } else {
            DB::table('pd_profile_versions')->insert($row + ['subject_id' => $subjectId, 'status' => 'draft', 'submitted_by' => $userId, 'created_at' => now()]);
        }

        return $this->view($subjectId);
    }

    public function submit(int $subjectId, int $userId): array
    {
        return DB::transaction(function () use ($subjectId, $userId) {
            // 锁主页行，防并发提交出两个 pending
            DB::table('pd_profiles')->where('subject_id', $subjectId)->lockForUpdate()->first();
            if (DB::table('pd_profile_versions')->where('subject_id', $subjectId)->where('status', 'pending')->exists()) {
                throw CoopException::state('pending', ['draft'], '已有一个版本在审核中，审完后才能再提交');
            }
            $draft = DB::table('pd_profile_versions')->where('subject_id', $subjectId)->where('status', 'draft')->orderByDesc('id')->first();
            if (! $draft) {
                throw CoopException::state('none', ['draft'], '没有可提交的草稿');
            }
            $errors = [];
            if (! $draft->logo_file_id) {
                $errors['logo_file_id'][] = '请上传 Logo';
            }
            if (trim(strip_tags((string) $draft->intro)) === '') {
                $errors['intro'][] = '请填写简介';
            }
            $quals = Bus::arr($draft->quals_json);
            if (! collect($quals)->firstWhere('type_code', self::BUSINESS_LICENSE)) {
                $errors['qualifications'][] = '营业执照必填';
            }
            if ($errors) {
                throw CoopException::invalid($errors, '主页信息不完整');
            }
            DB::table('pd_profile_versions')->where('id', $draft->id)->update(['status' => 'pending', 'submitted_at' => now(), 'submitted_by' => $userId, 'updated_at' => now()]);
            app(NotifyPort::class)->resolveTodo(HomepageDraftService::todoKey($subjectId));
            foreach (config('coop.platform_company_ids') as $pc) {
                app(NotifyPort::class)->todo('coop.profile_review', (int) $pc, null, '伙伴主页待审核', config('coop.links.admin_directory').'?tab=reviews&id='.$draft->id,
                    Clock::now()->addDays(2)->format('Y-m-d H:i:s'), 'coop:profile-review:'.$draft->id);
            }

            return $this->view($subjectId);
        });
    }

    /** 平台审核。$fieldReasons = {field: 原因}，驳回必须至少一条 */
    public function review(int $versionId, bool $approve, array $fieldReasons, int $reviewerId): array
    {
        return DB::transaction(function () use ($versionId, $approve, $fieldReasons, $reviewerId) {
            $v = DB::table('pd_profile_versions')->where('id', $versionId)->lockForUpdate()->first();
            if (! $v) {
                throw CoopException::notFound();
            }
            if ($v->status !== 'pending') {
                throw CoopException::state($v->status, ['pending']);
            }
            if (! $approve && ! array_filter($fieldReasons)) {
                throw CoopException::invalid(['reasons' => ['驳回必须写原因']]);
            }
            DB::table('pd_profile_versions')->where('id', $versionId)->update([
                'status' => $approve ? 'approved' : 'rejected', 'reviewed_by' => $reviewerId, 'reviewed_at' => now(),
                'reject_reasons_json' => $approve ? null : Bus::json(array_filter($fieldReasons)), 'updated_at' => now(),
            ]);
            if ($approve) {
                DB::table('pd_profiles')->where('subject_id', $v->subject_id)->update(['live_version_id' => $versionId, 'updated_at' => now()]);
                // 审核通过才把主页文件登记为公开（PROFILE，名录访客看到带水印）；草稿期间只有本企业能看
                $files = array_filter([(string) $v->logo_file_id]);
                foreach (Bus::arr($v->quals_json) as $q) {
                    $files = array_merge($files, array_map('strval', (array) ($q['file_ids'] ?? [])));
                }
                foreach (Bus::arr($v->cases_json) as $cs) {
                    $files = array_merge($files, array_map('strval', (array) ($cs['image_file_ids'] ?? [])));
                }
                \App\Modules\Coop\Support\CoopFiles::publish($files, \App\Modules\Coop\Support\CoopFiles::partnerCompany((int) $v->subject_id), (int) $v->subject_id, 'profile_version', $versionId);
            } else {
                Bus::emit('profile.rejected', 'profile.rejected:'.$versionId, (int) $v->subject_id, null, null, 'profile_version', $versionId, ['reason' => array_filter($fieldReasons)]);
            }
            app(NotifyPort::class)->resolveTodo('coop:profile-review:'.$versionId);
            Bus::toPartner((int) $v->subject_id, null, 'coop.profile_review_result', ['result' => $approve ? 'approved' : 'rejected', 'reasons' => $fieldReasons],
                ['inbox', 'email'], config('coop.links.partner_profile'));
            $this->directory->recompute((int) $v->subject_id);

            return ['id' => $versionId, 'status' => $approve ? 'approved' : 'rejected'];
        });
    }

    public function caseLimit(int $subjectId): int
    {
        $v = $this->partners->entitlement($subjectId, 'p_homepage_cases');

        return ($v === null || (int) $v < 0) ? 20 : min(20, (int) $v);
    }

    public function freeOut(object $p): array
    {
        return [
            'tags' => Bus::arr($p->tags_json), 'industries' => Bus::arr($p->industries_json), 'regions' => Bus::arr($p->regions_json),
            'remote_ok' => (bool) $p->remote_ok, 'price_band' => $p->price_band, 'team_size_band' => $p->team_size_band,
            'founded_year' => $p->founded_year, 'promise' => Bus::arr($p->promise_json),
            'contact_name' => $p->contact_name, 'contact_mobile' => $p->contact_mobile, 'contact_email' => $p->contact_email,
            'contact_email_verified' => (bool) $p->contact_email_verified_at,
        ];
    }

    /** $owner=true：本伙伴 / 审核员看原值；false：名录展示（证书编号打码、图片走水印） */
    public function versionOut(object $v, bool $owner): array
    {
        $url = fn (?string $fid, bool $wm) => $fid ? config('coop.file_url').'/'.rawurlencode($fid).($wm ? '?wm=1' : '') : null;
        $quals = array_map(fn ($q) => [
            'type_code' => $q['type_code'], 'name' => $q['name'],
            'cert_no' => $owner ? ($q['cert_no'] ?? null) : \App\Modules\Coop\Support\Mask::certNo($q['cert_no'] ?? null),
            'valid_from' => $q['valid_from'] ?? null, 'valid_to' => $q['valid_to'] ?? null,
            'expired' => ! empty($q['valid_to']) && $q['valid_to'] < Clock::now()->toDateString(),
            'file_ids' => $owner ? ($q['file_ids'] ?? []) : [],
            'images' => array_map(fn ($f) => $url($f, ! $owner), $q['file_ids'] ?? []),
        ], Bus::arr($v->quals_json));
        $cases = array_map(fn ($c) => [
            'title' => $c['title'], 'client_industry' => $c['client_industry'] ?? null,
            'client_name' => $owner || ! empty($c['client_name_authorized']) ? ($c['client_name'] ?? null) : '某'.($c['client_industry_name'] ?? $c['client_industry'] ?? '').'企业',
            'client_name_authorized' => (bool) ($c['client_name_authorized'] ?? false),
            'period' => $c['period'] ?? null, 'summary' => $c['summary'] ?? '',
            'image_file_ids' => $owner ? ($c['image_file_ids'] ?? []) : [],
            'images' => array_map(fn ($f) => $url($f, ! $owner), $c['image_file_ids'] ?? []),
            'cooperation_id' => $owner ? ($c['cooperation_id'] ?? null) : null,
            'verified' => ! empty($c['cooperation_id']),
            'market_product_id' => $c['market_product_id'] ?? null,
        ], Bus::arr($v->cases_json));

        return [
            'id' => $v->id, 'status' => $v->status, 'brand_name' => $v->brand_name,
            'logo_file_id' => $owner ? $v->logo_file_id : null, 'logo_url' => $url($v->logo_file_id, false),
            'slogan' => $v->slogan, 'intro' => $v->intro, 'qualifications' => $quals, 'cases' => $cases,
            'submitted_at' => $v->submitted_at, 'reviewed_at' => $v->reviewed_at, 'reject_reasons' => Bus::arr($v->reject_reasons_json),
        ];
    }

    private function normQuals(array $in, array &$errors): array
    {
        $out = [];
        foreach (array_values($in) as $i => $q) {
            $q = (array) $q;
            $type = (string) ($q['type_code'] ?? '');
            $name = trim((string) ($q['name'] ?? ''));
            if ($type === '' || $name === '') {
                $errors["qualifications.$i"][] = '资质类型和名称必填';

                continue;
            }
            $files = array_slice(array_values(array_map('strval', (array) ($q['file_ids'] ?? []))), 0, 9);
            if (! $files) {
                $errors["qualifications.$i.file_ids"][] = '请上传资质照片';
            }
            $out[] = ['type_code' => $type, 'name' => mb_substr($name, 0, 100), 'cert_no' => isset($q['cert_no']) ? mb_substr((string) $q['cert_no'], 0, 64) : null,
                'valid_from' => $q['valid_from'] ?? null, 'valid_to' => $q['valid_to'] ?? null, 'file_ids' => $files];
        }

        return $out;
    }

    private function normCases(array $in, array &$errors): array
    {
        $out = [];
        foreach (array_values($in) as $i => $c) {
            $c = (array) $c;
            $title = trim((string) ($c['title'] ?? ''));
            if ($title === '') {
                $errors["cases.$i.title"][] = '案例标题必填';

                continue;
            }
            $out[] = [
                'title' => mb_substr($title, 0, 100), 'client_industry' => $c['client_industry'] ?? null,
                'client_name' => isset($c['client_name']) ? mb_substr((string) $c['client_name'], 0, 100) : null,
                'client_name_authorized' => (bool) ($c['client_name_authorized'] ?? false),
                'period' => isset($c['period']) ? mb_substr((string) $c['period'], 0, 40) : null,
                'summary' => mb_substr((string) ($c['summary'] ?? ''), 0, 1000),
                'image_file_ids' => array_slice(array_values(array_map('strval', (array) ($c['image_file_ids'] ?? []))), 0, 9),
                'cooperation_id' => isset($c['cooperation_id']) ? (int) $c['cooperation_id'] : null,
                'market_product_id' => $c['market_product_id'] ?? null,
            ];
        }

        return $out;
    }

    private function assertDict(string $kind, array $codes, string $field, array &$errors): void
    {
        if (! $codes) {
            return;
        }
        $known = DB::table('pd_dicts')->where('kind', $kind)->where('enabled', 1)->whereIn('code', $codes)->pluck('code')->all();
        $bad = array_diff($codes, $known);
        if ($bad) {
            $errors[$field][] = '不在平台字典里：'.implode('、', $bad);
        }
    }

    /** 发验证邮件（走 Notifier 邮件通道；未配置 SMTP 时 A 只记日志） */
    public function sendVerifyEmail(string $table, string $keyCol, int $keyVal, int $companyId, int $userId): void
    {
        $row = DB::table($table)->where($keyCol, $keyVal)->first();
        if (! $row || ! $row->contact_email) {
            throw CoopException::invalid(['contact_email' => ['请先填写并保存合作联系邮箱']]);
        }
        $token = Str::random(40);
        DB::table($table)->where($keyCol, $keyVal)->update(['email_verify_token' => $token, 'updated_at' => now()]);
        app(NotifyPort::class)->notify('coop.email_verify', [['company_id' => $companyId, 'user_id' => $userId, 'email' => $row->contact_email]],
            ['verify_token' => $token, 'link' => '/service-provider/cooperations?verify_email='.$token], ['email']);
    }

    public static function verifyEmailToken(string $token): bool
    {
        if (strlen($token) < 20) {
            return false;
        }
        foreach (['pd_profiles', 'pd_prefs'] as $t) {
            $n = DB::table($t)->where('email_verify_token', $token)->update(['contact_email_verified_at' => now(), 'email_verify_token' => null, 'updated_at' => now()]);
            if ($n) {
                return true;
            }
        }

        return false;
    }
}
