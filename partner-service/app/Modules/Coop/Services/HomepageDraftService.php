<?php

namespace App\Modules\Coop\Services;

use App\Modules\Coop\Ports\NotifyPort;
use App\Modules\Coop\Ports\PartnerPort;
use App\Modules\Coop\Support\Bus;
use App\Modules\Coop\Support\CoopException;
use Illuminate\Support\Facades\DB;

/**
 * 入驻流程「生成主页草稿」动作（flow.action.homepage_draft）：用申请表里填过的资料预填主页草稿与免审资料，
 * 并提醒伙伴补全后提交审核——主页没有审核通过的版本就进不了名录（DirectoryService L3）。
 *
 * 只生成草稿，不代替伙伴提交，也不自动过审；Logo、营业执照、能力标签仍由伙伴自己补。
 * 「推广计划」是给平台看的内部信息，不写进主页。幂等：已有任何版本就不再生成，免审资料只填空着的。
 */
final class HomepageDraftService
{
    /** 申请表（PARTNER_JOIN）的行业选项 → 名录字典 code；字典里同名的直接按名称匹配 */
    private const INDUSTRY_ALIAS = ['商贸零售' => 'retail', '政府与事业单位' => 'government', '服务业' => 'other'];

    public function __construct(private PartnerPort $partners, private ProfileService $profiles)
    {
    }

    public static function todoKey(int $subjectId): string
    {
        return 'coop:homepage-draft:'.$subjectId;
    }

    /** @return bool 是否新建了草稿 */
    public function generate(int $subjectId, string $instanceNo, int $userId): bool
    {
        $subject = $this->partners->subject($subjectId);
        if (! $subject) {
            return false;
        }
        $profile = $this->profiles->ensureProfile($subjectId);
        if (DB::table('pd_profile_versions')->where('subject_id', $subjectId)->exists()) {
            return false;
        }
        $values = $this->applicationValues($instanceNo, $subjectId);
        $this->fillFree($profile, $values);

        $name = (string) ($subject['name'] ?? '');
        $draft = ['brand_name' => $name, 'intro' => $this->intro($name, $values)];
        try {
            $this->profiles->saveDraft($subjectId, $draft, $userId);
        } catch (CoopException) {
            // 申请资料里带了联系方式等不能上主页的内容：只留名称，让伙伴自己写简介
            DB::table('pd_profile_versions')->insert(['subject_id' => $subjectId, 'status' => 'draft', 'brand_name' => mb_substr($name, 0, 64), 'intro' => '',
                'quals_json' => '[]', 'cases_json' => '[]', 'submitted_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
        }

        $link = config('coop.links.partner_profile');
        $companyId = isset($subject['company_id']) ? (int) $subject['company_id'] : null;
        if ($companyId) {
            app(NotifyPort::class)->todo('coop.homepage_draft', $companyId, null, '完善伙伴主页并提交审核，通过后进入服务商名录', $link, null, self::todoKey($subjectId));
        }
        Bus::toPartner($subjectId, $companyId, 'coop.homepage_draft_ready', [
            'title' => '主页草稿已生成，完善后即可进入服务商名录',
            'content' => '请到「资料与主页」补充 Logo、公司简介、营业执照和服务能力标签，然后提交审核。审核通过后，你的企业会自动显示在服务商名录中。',
        ], ['inbox'], $link);

        return true;
    }

    /** @return array<string, mixed> */
    private function applicationValues(string $instanceNo, int $subjectId): array
    {
        $instanceId = DB::table('pf_instances')->where('instance_no', $instanceNo)->where('subject_id', $subjectId)->value('id');
        if (! $instanceId) {
            return [];
        }
        $out = [];
        foreach (DB::table('pf_node_runs')->where('instance_id', $instanceId)->where('node_type', 'form')->where('status', 'completed')->orderBy('id')->pluck('data') as $data) {
            $out = array_merge($out, (array) (Bus::arr($data)['values'] ?? []));
        }

        return $out;
    }

    /** @param array<string, mixed> $values */
    private function fillFree(object $profile, array $values): void
    {
        $upd = [];
        if (! Bus::arr($profile->industries_json) && ($codes = $this->industryCodes($values['industries'] ?? []))) {
            $upd['industries_json'] = Bus::json($codes);
        }
        if (! Bus::arr($profile->regions_json) && ($codes = $this->regionCodes($values['regions'] ?? ''))) {
            $upd['regions_json'] = Bus::json($codes);
        }
        if ($upd) {
            DB::table('pd_profiles')->where('subject_id', $profile->subject_id)->update($upd + ['updated_at' => now()]);
        }
    }

    /** @return list<string> */
    private function industryCodes(mixed $names): array
    {
        $dict = $this->dict('industry');
        $codes = [];
        foreach (array_map('strval', array_filter((array) $names, 'is_scalar')) as $n) {
            $code = array_search($n, $dict, true);
            $code = $code !== false ? (string) $code : (self::INDUSTRY_ALIAS[$n] ?? null);
            if ($code !== null && isset($dict[$code])) {
                $codes[] = $code;
            }
        }

        return array_values(array_unique($codes));
    }

    /** 申请表的服务地区是自由文本（「天津市、北京市」），按省级名称逐个找 @return list<string> */
    private function regionCodes(mixed $text): array
    {
        $text = is_array($text) ? implode('、', array_filter($text, 'is_scalar')) : (is_scalar($text) ? (string) $text : '');
        $codes = [];
        foreach ($this->dict('region') as $code => $name) {
            if ($name !== '' && str_contains($text, $name)) {
                $codes[] = (string) $code;
            }
        }

        return $codes;
    }

    /** @return array<array-key, string> code => name */
    private function dict(string $kind): array
    {
        return DB::table('pd_dicts')->where('kind', $kind)->where('enabled', 1)->pluck('name', 'code')->all();
    }

    /** @param array<string, mixed> $values */
    private function intro(string $name, array $values): string
    {
        $industries = implode('、', array_filter((array) ($values['industries'] ?? []), 'is_scalar'));
        $regions = is_scalar($values['regions'] ?? null) ? trim((string) $values['regions']) : '';
        $cases = is_scalar($values['cases'] ?? null) ? trim((string) $values['cases']) : '';
        $lines = array_filter([
            $industries !== '' ? "{$name}，主营行业：{$industries}。" : '',
            $regions !== '' ? "服务地区：{$regions}。" : '',
            $cases !== '' ? "代表案例：{$cases}。" : '',
        ]);

        // 伙伴端用纯文本框编辑简介：不带标签
        return trim(strip_tags(implode("\n", $lines)));
    }
}
