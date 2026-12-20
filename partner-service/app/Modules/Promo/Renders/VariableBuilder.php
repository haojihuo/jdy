<?php

namespace App\Modules\Promo\Renders;

use App\Modules\Promo\Ports\PartnerSource;
use App\Modules\Promo\Ports\ReferralPort;
use App\Modules\Promo\Support\Vars;
use App\Modules\Promo\Zhenyin\AssetCache;

/**
 * 按模板映射拼变量（契约 D6：只用已审核资料 + 推广设置）。
 *
 * 两种模式：
 *   hash   —— 只算「输入指纹」用的值，不上传任何东西：Logo 用 file:<oss 文件号>，promo_url 用不带短号的链接。
 *             列表页判断「资料已更新，可重新生成」也走这个模式，所以要便宜。
 *   submit —— 真正提交给帧印的值：Logo 先传到帧印（按哈希缓存）换成 asset:<id>，promo_url 带上本条的素材短号 s。
 * $subjectId = null 表示「样例服务商」（模板预览），值来自 config('promo.sample')。
 */
final class VariableBuilder
{
    public function __construct(
        private readonly PartnerSource $partners,
        private readonly ReferralPort $referral,
        private readonly PartnerSettings $settings,
        private readonly AssetCache $assets,
    ) {}

    /**
     * @param list<array{key:string,label:string,type:string,required:bool,max_len:?int,default:?string}> $schema
     * @param array<string, array{source:string, value?:string}> $map
     * @return array{values: array<string,string>, hash_values: array<string,string>, missing: list<array{key:string,label:string,reason:string}>, profile_version_id: ?int}
     */
    public function build(array $schema, array $map, ?int $subjectId, string $mode, ?string $s = null): array
    {
        $submit = $mode === 'submit';
        $subject = $subjectId ? $this->partners->subject($subjectId) : null;
        $profile = $subjectId ? $this->partners->approvedProfile($subjectId) : null;
        $settings = $subjectId ? $this->settings->get($subjectId) : null;
        $sample = (array) config('promo.sample');

        $values = [];
        $hashValues = [];
        $missing = [];
        foreach ($schema as $v) {
            $m = $map[$v['key']] ?? ['source' => Vars::NONE];
            $src = (string) ($m['source'] ?? Vars::NONE);
            $hashVal = '';
            $val = '';
            $reason = null;
            switch ($src) {
                case 'partner_name':
                    $val = $subjectId ? (trim((string) ($profile['brand_name'] ?? '')) ?: trim((string) ($subject['name'] ?? ''))) : (string) $sample['partner_name'];
                    $reason = '服务商名称为空';
                    break;
                case 'partner_slogan':
                    $val = $subjectId ? trim((string) ($profile['slogan'] ?? '')) : (string) $sample['partner_slogan'];
                    $reason = '主页还没有审核通过的 slogan';
                    break;
                case 'partner_phone':
                case 'partner_contact':
                case 'partner_city':
                    $field = substr($src, 8);
                    $val = $subjectId ? trim((string) ($settings[$field] ?? '')) : (string) $sample[$src];
                    $reason = '请先在「推广设置」里填写'.['phone' => '对外电话', 'contact' => '对外联系人', 'city' => '服务地区'][$field];
                    break;
                case 'promo_url':
                    if ($subjectId) {
                        $hashVal = (string) ($this->referral->url($subjectId, null) ?? '');
                        $val = $submit ? (string) ($this->referral->url($subjectId, $s) ?? '') : $hashVal;
                    } else {
                        $hashVal = config('promo.sample_url_base').'/r/'.$sample['promo_code'];
                        $val = $submit && $s ? $hashVal.'?s='.$s : $hashVal;
                    }
                    $reason = '邀请码还没开通，暂时不能生成带二维码的视频';
                    break;
                case 'partner_logo':
                    $fileId = $subjectId ? ($profile['logo_file_id'] ?? null) : 'sample';
                    $hashVal = $fileId ? 'file:'.$fileId : '';
                    if ($fileId && $submit) {
                        [$bytes, $mime] = $subjectId ? $this->partners->fileBytes($subjectId, (string) $fileId) : self::sampleLogo();
                        $val = $this->assets->imageRef($bytes, $mime);
                    } else {
                        $val = $hashVal;
                    }
                    $reason = '主页还没有审核通过的 Logo';
                    break;
                case Vars::FIXED:
                    $val = trim((string) ($m['value'] ?? ''));
                    $reason = '固定值为空';
                    break;
                default:
                    $val = '';
                    $reason = '没有数据来源';
            }
            if ($src !== 'promo_url' && $src !== 'partner_logo') {
                $hashVal = $val;
            }
            if ($val === '' && $v['required'] && $v['default'] === null) {
                $missing[] = ['key' => $v['key'], 'label' => $v['label'], 'reason' => (string) $reason];

                continue;
            }
            if ($v['type'] === 'text' && $v['max_len'] && mb_strlen($val) > $v['max_len']) {
                $missing[] = ['key' => $v['key'], 'label' => $v['label'], 'reason' => '内容超过模板允许的 '.$v['max_len'].' 字'];

                continue;
            }
            if ($val !== '') {
                $values[$v['key']] = $val;
                $hashValues[$v['key']] = $hashVal;
            }
        }

        return ['values' => $values, 'hash_values' => $hashValues, 'missing' => $missing, 'profile_version_id' => $profile['version_id'] ?? null];
    }

    /** 样例 Logo：有 GD 画一个 256×256 的色块，没有就用内置 1×1 PNG */
    public static function sampleLogo(): array
    {
        if (function_exists('imagecreatetruecolor')) {
            $im = imagecreatetruecolor(256, 256);
            imagefill($im, 0, 0, imagecolorallocate($im, 37, 99, 235));
            imagefilledellipse($im, 128, 128, 160, 160, imagecolorallocate($im, 255, 255, 255));
            ob_start();
            imagepng($im);
            $png = (string) ob_get_clean();
            imagedestroy($im);

            return [$png, 'image/png'];
        }

        return [(string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='), 'image/png'];
    }
}
